<?php

namespace App\Services;

use App\Models\Order;
use App\Models\SelfDriveBooking;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StaffBookingActivity
{
    public static function entries(Order|SelfDriveBooking $booking): Collection
    {
        $column = $booking instanceof SelfDriveBooking ? 'self_drive_booking_id' : 'order_id';
        $creation = $booking->staffCreation;
        $links = DB::table('staff_booking_payment_links')->where($column, $booking->id)->get();
        $refunds = DB::table('staff_booking_refunds')->whereIn('link_id', $links->pluck('id'))->get();
        $staffNames = User::query()->whereIn('id', $links->pluck('staff_id')
            ->merge($links->pluck('confirmed_by_staff_id'))->merge($refunds->pluck('staff_id'))->filter()->unique())
            ->pluck('name', 'id');
        $entries = collect();
        if ($creation) {
            $entries->push([
                'action' => 'Booking created', 'date' => $creation->created_at,
                'staff' => self::staffLabel($creation->staff_id, $creation->staff_name),
                'remarks' => $booking instanceof Order ? data_get($booking->extraOptions, 'fare_override_reason') : $booking->staff_fare_override_reason,
            ]);
        }

        foreach ($links as $link) {
            $creator = self::staffLabel($link->staff_id, $link->staff_name ?? $staffNames->get($link->staff_id));
            $entries->push([
                'action' => 'Payment link requested', 'date' => $link->created_at, 'staff' => $creator,
                'amount' => $link->amount, 'status' => Str::headline($link->status), 'reference' => $link->link_id,
            ]);
            if ($link->status === 'paid' && $link->payment_id) {
                $verifiedBy = $link->confirmed_by_staff_id
                    ? ' · Status checked by '.self::staffLabel($link->confirmed_by_staff_id,
                        $link->confirmed_by_staff_name ?? $staffNames->get($link->confirmed_by_staff_id))
                    : '';
                $entries->push([
                    'action' => 'Payment received', 'date' => $link->payment_confirmed_at ?? $link->updated_at,
                    'staff' => $creator, 'amount' => $link->amount, 'status' => 'Captured',
                    'reference' => $link->payment_id, 'remarks' => 'Razorpay confirmed the payment'.$verifiedBy,
                ]);
            }
        }

        foreach ($refunds as $refund) {
            $entries->push([
                'action' => 'Refund requested', 'date' => $refund->created_at,
                'staff' => self::staffLabel($refund->staff_id, $refund->staff_name ?? $staffNames->get($refund->staff_id)),
                'amount' => $refund->amount, 'status' => Str::headline($refund->status),
                'reference' => $refund->refund_id, 'remarks' => $refund->reason,
            ]);
            if (in_array($refund->status, ['processed', 'failed'], true)) {
                $entries->push([
                    'action' => $refund->status === 'processed' ? 'Refund processed' : 'Refund failed',
                    'date' => $refund->updated_at,
                    'staff' => self::staffLabel($refund->staff_id, $refund->staff_name ?? $staffNames->get($refund->staff_id)),
                    'amount' => $refund->amount, 'reference' => $refund->refund_id,
                    'remarks' => 'Razorpay update · '.$refund->reason,
                ]);
            }
        }
        foreach (DB::table('staff_booking_edits')->where('booking_source', StaffBookingEdits::source($booking))
            ->where('booking_id', $booking->id)->get() as $edit) {
            $entries->push([
                'action' => str_starts_with($edit->remarks, 'Booking status:') ? 'Booking status changed' : 'Booking edited',
                'date' => $edit->created_at,
                'staff' => self::staffLabel($edit->staff_id, $edit->staff_name), 'remarks' => $edit->remarks,
            ]);
        }

        foreach (StaffBookingWhatsApp::forBooking($booking)->get() as $message) {
            $entries->push([
                'action' => $message->link_id ? 'WhatsApp payment request' : 'WhatsApp booking message',
                'date' => $message->updated_at,
                'staff' => self::staffLabel($message->staff_id, $message->staff_name),
                'status' => $message->status === 'accepted' ? 'Accepted by WhatsApp' : Str::headline($message->status),
                'remarks' => match ($message->error) {
                    'template_not_ready' => 'The approved template is unavailable.',
                    'credentials_missing' => 'WhatsApp credentials are missing.',
                    'missing_customer_mobile' => 'The customer mobile number is missing or invalid.',
                    default => null,
                },
            ]);
        }

        return $entries->sortByDesc('date')->values();
    }

    public static function staffLabel(int $staffId, ?string $name): string
    {
        return filled($name) ? $name.' (#'.$staffId.')' : 'Staff #'.$staffId;
    }
}
