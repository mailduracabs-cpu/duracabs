<?php

namespace App\Services;

use App\Models\Order;
use App\Models\SelfDriveBooking;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class StaffBookingWhatsApp
{
    private const TABLE = 'staff_booking_whatsapp';

    public static function forBooking(Order|SelfDriveBooking $booking, string $event = 'request'): Builder
    {
        return DB::table(self::TABLE)->where([
            'booking_source' => StaffBookingEdits::source($booking), 'booking_id' => $booking->id, 'event' => $event,
        ]);
    }

    public function send(Order|SelfDriveBooking $booking, User $actor, ?object $link = null, bool $retry = false): string
    {
        return $this->sendEvent($booking, $actor->id, $actor->name, 'request', $link, $retry);
    }

    public function sendFinancialNotice(Order|SelfDriveBooking $booking, object $record, string $event): void
    {
        $this->sendEvent($booking, $record->staff_id, $record->staff_name ?? 'Staff', $event, $record);
    }

    /** Sends approved templates to the booking customer and reuses delivery webhooks. */
    public function sendCompletionNotices(SelfDriveBooking $booking, bool $retry = false): array
    {
        if ($booking->status !== 'completed' || !$booking->final_bill_generated_at
            || $booking->payment_status !== 'paid' || (float) $booking->remaining_amount > 0.009) {
            return [];
        }
        $actorId = (int) (data_get($booking->return_completion_audit, 'completion.actor_id')
            ?: $booking->return_admin_confirmed_by ?: 0);
        $result = [];
        $events = ['invoice_ready', 'review_request'];
        if ((float) data_get($booking->return_completion_audit, 'completion.security_refund.amount', 0) > 0) {
            $events[] = 'security_refunded';
        }
        foreach ($events as $event) {
            $result[$event] = $this->sendEvent($booking, $actorId, 'Booking completion', $event, null, $retry);
        }
        return $result;
    }

    public static function recordDelivery(string $messageId, string $status, int $timestamp, ?string $error): void
    {
        $previous = match ($status) {
            'sent' => ['accepted', 'unconfirmed', 'sent'],
            'failed' => ['accepted', 'unconfirmed', 'sent', 'failed'],
            'delivered' => ['accepted', 'unconfirmed', 'sent', 'failed', 'delivered'],
            'read' => ['accepted', 'unconfirmed', 'sent', 'failed', 'delivered', 'read'],
            default => [],
        };
        if (!$previous || $timestamp <= 0 || $messageId === '') {
            return;
        }

        DB::table(self::TABLE)->where('message_id', $messageId)->whereIn('status', $previous)
            ->where(fn ($query) => $query->whereNull('gateway_status_at')->orWhere('gateway_status_at', '<=', $timestamp))
            ->update([
                'status' => $status, 'gateway_status_at' => $timestamp,
                'error' => $status === 'failed' ? ($error ?: 'delivery_failed') : null, 'updated_at' => now(),
            ]);
    }

    private function sendEvent(
        Order|SelfDriveBooking $booking,
        int $staffId,
        string $staffName,
        string $event,
        ?object $link,
        bool $retry = false,
    ): string {
        $key = [
            'booking_source' => StaffBookingEdits::source($booking), 'booking_id' => $booking->id, 'event' => $event,
            'link_id' => $link?->id ?? 0,
        ];
        $claimed = false;
        try {
            $actorData = ['staff_id' => $staffId, 'staff_name' => $staffName, 'updated_at' => now()];
            $claimed = DB::table(self::TABLE)->insertOrIgnore($key + $actorData + ['status' => 'sending', 'created_at' => now()]);
            if (!$claimed && $retry) {
                $claimed = DB::table(self::TABLE)->where($key)->where('status', 'failed')->update(
                    $actorData + ['status' => 'sending', 'error' => null, 'message_id' => null, 'gateway_status_at' => null]
                );
            }
            if (!$claimed) {
                return DB::table(self::TABLE)->where($key)->value('status') ?? 'unconfirmed';
            }

            $details = StaffBookingEdits::details($booking->fresh());
            $customer = $details['customer'];
            $mobile = WhatsAppService::cleanNumber((string) ($customer['mobile'] ?? ''));
            if (!preg_match('/^[1-9]\d{7,14}$/', $mobile)) {
                DB::table(self::TABLE)->where($key)->update(['status' => 'failed', 'error' => 'missing_customer_mobile', 'updated_at' => now()]);
                return 'failed';
            }

            [$template, $parameters] = $this->message($booking, $details, $link, $event);
            $result = WhatsAppService::sendByKey($template, $mobile, $parameters);
            $messageId = $result['message_id'] ?? null;
            $status = !empty($result['status']) && filled($messageId) ? 'accepted' : 'unconfirmed';
            $code = (string) ($result['error'] ?? '');
            $http = (int) ($result['status_code'] ?? 0);
            if ($status !== 'accepted' && (($http >= 400 && $http < 500) || in_array($code, ['template_not_ready', 'credentials_missing'], true))) {
                $status = 'failed';
            }
            DB::table(self::TABLE)->where($key)->update([
                'status' => $status, 'message_id' => $messageId,
                'error' => $status === 'accepted' ? null : (ctype_digit($code) || in_array($code, ['template_not_ready', 'credentials_missing'], true)
                    ? $code : 'delivery_unconfirmed'),
                'updated_at' => now(),
            ]);

            return $status;
        } catch (Throwable $exception) {
            if ($claimed) {
                try {
                    DB::table(self::TABLE)->where($key)->where('status', 'sending')->update([
                        'status' => 'unconfirmed', 'error' => 'delivery_unconfirmed', 'updated_at' => now(),
                    ]);
                } catch (Throwable) {
                    // Keep the existing claim when the database is temporarily unavailable.
                }
            }
            Log::warning('Staff booking WhatsApp status could not be confirmed.', $key + ['exception' => $exception::class]);
            return 'unconfirmed';
        }
    }

    private function message(Order|SelfDriveBooking $booking, array $details, ?object $link, string $event): array
    {
        $name = (string) ($details['customer']['name'] ?: 'Customer');
        $amount = fn ($value) => number_format((float) $value, 2, '.', '');
        $date = fn ($value) => $value ? $value.' IST' : 'Not specified';
        $number = $details['number'];
        if ($booking instanceof SelfDriveBooking && $event === 'security_refunded') {
            return ['security_refunded', [$name, $number,
                $amount(data_get($booking->return_completion_audit, 'completion.security_refund.amount', 0)), 'Refunded']];
        }
        if ($booking instanceof SelfDriveBooking && in_array($event, ['invoice_ready', 'review_request'], true)) {
            $url = $event === 'invoice_ready'
                ? app(InvoiceService::class)->createTemporaryShareUrl($number, 168)
                : (string) config('services.whatsapp.customer_review_url', 'https://g.page/r/CTGafymLAOMYEBM/review');
            if (blank($url)) throw new \RuntimeException('Completion link is unavailable.');
            return [$event, [$name, $number, $url]];
        }
        if ($event === 'payment_received') {
            return ['payment_received', [$name, $number, $amount($link->amount / 100),
                $amount($booking->remaining_amount), Str::headline($booking->payment_status)]];
        }
        if ($event === 'refund_processed') {
            return ['refund_processed', [$name, $number, $amount($link->amount / 100), 'Processed']];
        }
        if ($link) {
            return ['payment_reminder', [$name, $number, $amount($link->amount / 100), $link->url]];
        }
        if ($booking instanceof SelfDriveBooking) {
            return ['selfdrive_booking_received', [
                $name, $number, $details['vehicle'] ?: 'Self Drive vehicle',
                $date($details['pickup_at']), $date($details['return_at']),
                $amount($booking->effectiveRentalAmount()), $amount($booking->security_deposit),
            ]];
        }

        $service = $details['ride_type'] === 'return' ? 'Round Trip' : Str::headline($details['ride_type']);
        return ['booking_received', [
            $name, $number, $service, implode(' → ', (array) $details['route']) ?: 'Not specified',
            $date($details['pickup_at']).($details['return_at'] ? ' to '.$date($details['return_at']) : ''),
            $amount($details['total']),
        ]];
    }
}
