<?php

namespace App\Services;

use App\Models\CustomerSearchActivity as Lead;
use App\Models\Order;
use App\Models\SelfDriveBooking;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class StaffBookingPayments
{
    public static function manages(int $id, string $source = 'order'): bool
    {
        if (! in_array($source, ['order', 'self_drive'], true)) {
            return false;
        }
        $column = $source === 'self_drive' ? 'self_drive_booking_id' : 'order_id';

        return Schema::hasColumn('staff_booking_creations', $column)
            && DB::table('staff_booking_creations')->where($column, $id)->exists();
    }

    private function bookingColumn(Order|SelfDriveBooking $booking): string
    {
        return $booking instanceof SelfDriveBooking ? 'self_drive_booking_id' : 'order_id';
    }

    private function links(Order|SelfDriveBooking $booking): Builder
    {
        return DB::table('staff_booking_payment_links')->where($this->bookingColumn($booking), $booking->id);
    }

    private function lockKey(Order|SelfDriveBooking $booking): string
    {
        return 'staff-payment:'.($booking instanceof SelfDriveBooking ? 'self-drive:' : '').$booking->id;
    }

    public function withPaymentLock(Order|SelfDriveBooking $booking, callable $callback): mixed
    {
        return Cache::lock($this->lockKey($booking), 180)->block(5, $callback);
    }

    public function closeActiveLinks(Order|SelfDriveBooking $booking, User $actor): void
    {
        foreach ($this->links($booking)->whereIn('status', ['creating', 'created'])->get() as $link) {
            $this->refreshLink($link, $actor);
            $link = $this->links($booking)->find($link->id);
            if (!in_array($link->status, ['creating', 'created'], true)) {
                continue;
            }

            abort_unless($link->link_id, 409, 'Payment link creation is still being verified. Try again after refreshing payments.');
            $result = RazorpayService::cancelPaymentLink($link->link_id);
            if (($result['data']['status'] ?? null) === 'cancelled') {
                $this->saveLink($link, $result['data']);
            } else {
                // A payment may have been captured between the initial fetch and cancellation.
                $this->refreshLink($link, $actor);
            }
            abort_if($this->links($booking)->where('id', $link->id)->whereIn('status', ['creating', 'created'])->exists(),
                502, 'Could not close the Razorpay payment link. Try again.');
        }
    }

    private function bookingNumber(Order|SelfDriveBooking $booking): string
    {
        return $booking instanceof SelfDriveBooking ? $booking->booking_no : $booking->booking_number;
    }

    private function collectable(Order|SelfDriveBooking $booking): bool
    {
        if ($booking->payment_status === 'refunded') {
            return false;
        }

        if ($booking instanceof SelfDriveBooking) {
            return ! $booking->isTerminal();
        }

        return ! in_array($booking->status, ['cancelled', 'closed', 'refund'], true);
    }

    private function lockBookingForLink(object $link): Order|SelfDriveBooking
    {
        if ($link->self_drive_booking_id ?? null) {
            return SelfDriveBooking::query()->lockForUpdate()->findOrFail($link->self_drive_booking_id);
        }

        return Order::query()->lockForUpdate()->findOrFail($link->order_id);
    }

    public function activeWhatsAppLink(Order|SelfDriveBooking $order, ?int $linkId = null): ?object
    {
        if (!$this->collectable($order)) {
            return null;
        }

        return $this->links($order)->where('status', 'created')->whereNotNull('url')
            ->when($linkId, fn ($query) => $query->where('id', $linkId))->latest('id')->first();
    }

    public function verifiedWhatsAppLink(Order|SelfDriveBooking $order, int $linkId, User $actor): ?object
    {
        return Cache::lock($this->lockKey($order), 180)->block(5, function () use ($order, $linkId, $actor): ?object {
            $link = $this->activeWhatsAppLink($order, $linkId);
            if (!$link) {
                return null;
            }
            $this->refreshLink($link, $actor);

            return $this->activeWhatsAppLink($order->refresh(), $linkId);
        });
    }

    public function details(Order|SelfDriveBooking $order): array
    {
        $links = $this->links($order)->latest('id')->get();
        $refunds = DB::table('staff_booking_refunds')->whereIn('link_id', $links->pluck('id'))->latest('id')->get();
        $collectable = $this->collectable($order);
        $whatsAppStatuses = StaffBookingWhatsApp::forBooking($order)->pluck('status', 'link_id');
        $receiptStatuses = StaffBookingWhatsApp::forBooking($order, 'payment_received')->pluck('status', 'link_id');
        $refundStatuses = StaffBookingWhatsApp::forBooking($order, 'refund_processed')->pluck('status', 'link_id');

        return [
            'id' => $order->id,
            'number' => $this->bookingNumber($order),
            'total' => $order instanceof SelfDriveBooking ? $order->payableAmount() : $order->grand_total,
            'payment_status' => $order->payment_status,
            'balance' => $order->remaining_amount,
            'collectable' => $collectable,
            'links' => $links->map(function ($link) use ($refunds, $collectable, $whatsAppStatuses, $receiptStatuses, $refundStatuses) {
                $history = $refunds->where('link_id', $link->id);
                return [
                    'id' => $link->id, 'amount' => $link->amount / 100,
                    'whatsapp_status' => $whatsAppStatuses->get($link->id),
                    'receipt_whatsapp_status' => $receiptStatuses->get($link->id),
                    'status' => $link->status, 'url' => $collectable && $link->status === 'created' ? $link->url : null,
                    'available_to_refund' => $link->status === 'paid'
                        ? max(0, ($link->amount - $history->where('status', '!=', 'failed')->sum('amount')) / 100)
                        : 0,
                    'refunds' => $history->values()->map(fn ($row) => [
                        'amount' => $row->amount / 100, 'reason' => $row->reason, 'status' => $row->status,
                        'reference' => $row->refund_id, 'whatsapp_status' => $refundStatuses->get($row->id),
                    ]),
                ];
            }),
        ];
    }

    public function createLink(Order|SelfDriveBooking $order, User $actor, int $paise): array
    {
        return Cache::lock($this->lockKey($order), 180)->block(5, function () use ($order, $actor, $paise) {
            $active = $this->links($order)
                ->whereIn('status', ['creating', 'created'])->first();
            if ($active) {
                $this->refreshLink($active, $actor);
                $active = DB::table('staff_booking_payment_links')->find($active->id);
                if (in_array($active->status, ['creating', 'created'], true)) {
                    if ($active->status === 'creating') {
                        $order->refresh();
                        abort_if(! $this->collectable($order)
                            || $active->amount > (int) round($order->remaining_amount * 100), 422, 'This booking is unavailable for collection.');
                        $this->submitLink($order, $active, $actor);
                    }
                    return $this->details($order->refresh());
                }
            }

            $active = DB::transaction(function () use ($order, $actor, $paise) {
                $locked = $order->newQuery()->lockForUpdate()->findOrFail($order->id);
                abort_if(! $this->collectable($locked), 422, 'This booking is closed for collection.');
                $balance = (int) round($locked->remaining_amount * 100);
                abort_if($paise > $balance, 422, 'The amount exceeds the booking balance.');
                abort_if($locked instanceof SelfDriveBooking && $locked->booking_status === 'pending_payment'
                    && $paise < min(50000, $balance), 422, 'The first Self Drive payment must be ₹500 or the full balance if lower.');
                $id = DB::table('staff_booking_payment_links')->insertGetId([
                    $this->bookingColumn($order) => $order->id, 'staff_id' => $actor->id, 'staff_name' => $actor->name,
                    'reference' => 'st-'.(string) Str::uuid(), 'amount' => $paise,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                return DB::table('staff_booking_payment_links')->find($id);
            });
            $this->submitLink($order, $active, $actor);
            return $this->details($order->refresh());
        });
    }

    private function submitLink(Order|SelfDriveBooking $order, object $link, User $actor): void
    {
        $result = RazorpayService::createPaymentLink($link->amount / 100, $link->reference,
            'Dura Cabs booking '.$this->bookingNumber($order), [], ['staff_payment_reference' => $link->reference],
            expiresAt: now()->addDay()->timestamp);
        if (! ($result['status'] ?? false)) {
            $this->refreshLink($link, $actor);
            abort_unless(DB::table('staff_booking_payment_links')->where('id', $link->id)->value('link_id'), 502,
                'Payment link is awaiting confirmation. Retry to recover the same link.');
            return;
        }
        $this->saveLink($link, $result['data']);
    }

    private function saveLink(object $link, array $gateway): void
    {
        $url = $gateway['short_url'] ?? $link->url;
        abort_unless(! $url || (parse_url($url, PHP_URL_SCHEME) === 'https'
            && in_array(strtolower(parse_url($url, PHP_URL_HOST) ?? ''), ['rzp.io', 'razorpay.com', 'rzp.link'], true)),
            502, 'Payment link URL could not be verified.');
        abort_unless(($gateway['reference_id'] ?? null) === $link->reference
            && ($gateway['currency'] ?? null) === 'INR' && (int) ($gateway['amount'] ?? 0) === (int) $link->amount
            && preg_match('/^plink_[A-Za-z0-9]+$/', $gateway['id'] ?? ''), 502, 'Payment link details could not be verified.');
        DB::table('staff_booking_payment_links')->where('id', $link->id)->whereIn('status', ['creating', 'created'])->update([
            'link_id' => $gateway['id'], 'url' => $gateway['short_url'] ?? $link->url,
            'gateway_order_id' => $gateway['order_id'] ?? $link->gateway_order_id,
            'status' => in_array($gateway['status'] ?? '', ['expired', 'cancelled'], true) ? $gateway['status'] : 'created',
            'updated_at' => now(),
        ]);
    }

    private function refreshLink(object $link, ?User $actor = null): void
    {
        $response = $link->link_id
            ? RazorpayService::fetchPaymentLink($link->link_id)
            : RazorpayService::findPaymentLink($link->reference);
        abort_unless($response['status'] ?? false, 502, 'Razorpay payment status is temporarily unavailable.');
        $gateway = $response['data'];
        if (! $gateway) {
            return;
        }
        $this->saveLink($link, $gateway);
        if (($gateway['status'] ?? '') === 'paid') {
            $this->settleLink($link, $gateway, actor: $actor);
        }
    }

    public function refresh(Order|SelfDriveBooking $order, bool $canRefund, ?User $actor = null): array
    {
        return Cache::lock($this->lockKey($order), 180)->block(5, function () use ($order, $canRefund, $actor) {
            $link = $this->links($order)
                ->whereIn('status', ['creating', 'created'])->first();
            if ($link) {
                $this->refreshLink($link, $actor);
            }
            $refunds = DB::table('staff_booking_refunds as refunds')
                ->join('staff_booking_payment_links as links', 'links.id', '=', 'refunds.link_id')
                ->where('links.'.$this->bookingColumn($order), $order->id)->whereIn('refunds.status', ['pending', 'submitting'])
                ->get(['refunds.*', 'links.payment_id']);
            foreach ($refunds as $refund) {
                if ($refund->refund_id) {
                    $result = RazorpayService::fetchRefund($refund->refund_id);
                    if ($result['status'] ?? false) {
                        $this->recordRefund($refund, $result['data']);
                    }
                } elseif ($canRefund) {
                    $this->submitRefund($refund, $refund->payment_id);
                }
            }
            return $this->details($order->refresh());
        });
    }

    private function settleLink(object $link, array $gateway, ?string $paymentId = null, ?User $actor = null): void
    {
        $gatewayOrder = $gateway['order_id'] ?? '';
        abort_unless($gatewayOrder && (int) ($gateway['amount_paid'] ?? 0) === (int) $link->amount, 502,
            'Razorpay has not confirmed the payment link amount.');
        if (! $paymentId) {
            $paymentId = $gateway['payments'][0]['payment_id'] ?? null;
        }
        if (! $paymentId) {
            $payments = RazorpayService::fetchOrderPayments($gatewayOrder);
            $paymentId = collect($payments['data']['items'] ?? [])->firstWhere('status', 'captured')['id'] ?? null;
        }
        abort_unless($paymentId, 502, 'Captured payment has not been confirmed.');
        $payment = RazorpayService::fetchPayment($paymentId)['data'] ?? [];
        abort_unless(($payment['id'] ?? null) === $paymentId && ($payment['status'] ?? '') === 'captured'
            && ($payment['order_id'] ?? null) === $gatewayOrder && ($payment['currency'] ?? '') === 'INR'
            && (int) ($payment['amount'] ?? 0) === (int) $link->amount, 502, 'Payment verification is pending.');

        DB::transaction(function () use ($link, $gateway, $gatewayOrder, $paymentId, $actor): void {
            $order = $this->lockBookingForLink($link);
            $current = DB::table('staff_booking_payment_links')->where('id', $link->id)->lockForUpdate()->first();
            if ($current->payment_id === $paymentId) {
                return;
            }
            abort_if($current->payment_id !== null, 409, 'A different payment is recorded for this link.');
            DB::table('staff_booking_payment_links')->where('id', $link->id)->update([
                'status' => 'paid', 'link_id' => $gateway['id'], 'gateway_order_id' => $gatewayOrder,
                'payment_id' => $paymentId, 'payment_confirmed_at' => now(),
                'confirmed_by_staff_id' => $actor?->id, 'confirmed_by_staff_name' => $actor?->name,
                'updated_at' => now(),
            ]);
            DB::afterCommit(fn () => app(StaffBookingWhatsApp::class)->sendFinancialNotice(
                $order->refresh(), $current, 'payment_received'
            ));
            if ($order instanceof SelfDriveBooking) {
                $this->recordSelfDrivePayment($order, $current->amount / 100, $paymentId, $gatewayOrder);
                return;
            }

            $extra = $order->extraOptions ?? [];
            $processed = $extra['processed_payment_ids'] ?? [];
            $alreadyRecorded = in_array($paymentId, $processed, true)
                || ($order->razorpay_payment_id ?? null) === $paymentId;
            $paid = round($order->paid_amount + ($alreadyRecorded ? 0 : $current->amount / 100), 2);
            $remaining = max(0, round((float) $order->grand_total - $paid, 2));
            $extra = array_merge($extra, [
                'paid_amount' => $paid, 'remaining_amount' => $remaining, 'razorpay_payment_id' => $paymentId,
                'razorpay_order_id' => $gatewayOrder, 'processed_payment_ids' => array_values(array_unique([...$processed, $paymentId])),
            ]);
            $updates = ['extraOptions' => $extra, 'payment_method' => 'razorpay', 'payment_status' => $remaining <= 0 ? 'paid' : 'partial'];
            foreach (['razorpay_payment_id' => $paymentId, 'razorpay_order_id' => $gatewayOrder,
                'paid_amount' => $paid, 'remaining_amount' => $remaining] as $column => $value) {
                if (Schema::hasColumn('orders', $column)) {
                    $updates[$column] = $value;
                }
            }
            $order->forceFill($updates)->saveQuietly();
            Lead::query()->whereKey($extra['customer_lead_id'] ?? 0)->where('booking_id', $order->id)
                ->update(['payment_status' => Lead::PAYMENT_SUCCESS, 'last_activity_at' => now()]);
        });
    }

    private function recordSelfDrivePayment(SelfDriveBooking $booking, float $amount, string $paymentId, string $gatewayOrder): void
    {
        $firstPayment = (float) $booking->paid_amount <= 0;
        $paid = round((float) $booking->paid_amount + $amount, 2);
        $remaining = max(0, round($booking->payableAmount() - $paid, 2));
        $updates = [
            'payment_method' => 'razorpay', 'payment_reference' => $paymentId,
            'paid_amount' => $paid, 'remaining_amount' => $remaining, 'balance_due' => $remaining,
            'payment_status' => $remaining > 0 ? 'partial' : 'paid',
            'payment_completed_at' => $remaining > 0 ? null : now(),
        ];
        if ($firstPayment) {
            $updates['payment_type'] = $remaining > 0 ? 'advance' : 'full';
            $updates['advance_amount'] = $remaining > 0 ? $amount : 0;
        }
        foreach (['razorpay_payment_id' => $paymentId, 'razorpay_order_id' => $gatewayOrder] as $column => $value) {
            if (Schema::hasColumn($booking->getTable(), $column)) {
                $updates[$column] = $value;
            }
        }

        $ready = $booking->booking_status === 'pending_payment' && ! $booking->isTerminal();
        if ($ready) {
            $updates['booking_status'] = 'pending_vendor_confirmation';
        }
        if ($remaining <= 0 && $booking->booking_status === 'final_bill_generated'
            && $booking->trip_end_datetime && $booking->final_bill_generated_at
            && in_array(data_get($booking->return_completion_audit, 'method'), ['vendor_inspection', 'admin_override'], true)) {
            $booking->forceFill($updates + [
                'status' => SelfDriveBooking::STATUS_COMPLETED, 'booking_status' => 'completed',
                'settlement_status' => 'completed', 'completed_at' => now(),
            ])->save();
        } else {
            $booking->forceFill($updates)->saveQuietly();
        }

        $leadId = DB::table('staff_booking_creations')->where('self_drive_booking_id', $booking->id)->value('lead_id');
        if ($leadId) {
            Lead::query()->whereKey($leadId)->where('booking_type', Lead::SERVICE_SELF_DRIVE)->where('booking_id', $booking->id)
                ->update(['payment_status' => Lead::PAYMENT_SUCCESS, 'last_activity_at' => now()]);
        }
        if ($ready) {
            DB::afterCommit(function () use ($booking): void {
                $status = StaffBookingWhatsApp::forBooking($booking)->where('link_id', 0)->value('status');
                app(SelfDriveBookingService::class)->notifyVerifiedCreation($booking, includeCustomer: !in_array($status, ['accepted', 'sent', 'delivered', 'read', 'sending', 'unconfirmed'], true));
            });
        }
    }

    public function refund(Order|SelfDriveBooking $order, User $actor, int $linkId, array $data): array
    {
        return Cache::lock($this->lockKey($order), 180)->block(5, function () use ($order, $actor, $linkId, $data) {
            $link = $this->links($order)->find($linkId);
            abort_unless($link && $link->status === 'paid' && $link->payment_id, 422, 'A captured Razorpay payment is required.');
            $amount = (int) round((float) $data['amount'] * 100);
            $row = DB::table('staff_booking_refunds')->where('request_id', $data['request_id'])->first();
            if ($row) {
                abort_unless((int) $row->link_id === $linkId && (int) $row->amount === $amount
                    && $row->reason === $data['reason'], 409, 'This refund request has different details.');
            } else {
                $history = DB::table('staff_booking_refunds')->where('link_id', $linkId);
                abort_if((clone $history)->where('status', 'submitting')->exists(), 409, 'Refresh the earlier refund before starting another.');
                $payment = RazorpayService::fetchPayment($link->payment_id)['data'] ?? [];
                abort_unless(($payment['id'] ?? '') === $link->payment_id && ($payment['status'] ?? '') === 'captured'
                    && (int) ($payment['amount'] ?? 0) === (int) $link->amount && ($payment['currency'] ?? '') === 'INR',
                    422, 'Razorpay has no captured balance available for this payment.');
                $reserved = (int) (clone $history)->where('status', '!=', 'failed')->sum('amount');
                $knownProcessed = (int) (clone $history)->where('status', 'processed')->sum('amount');
                $external = max(0, (int) ($payment['amount_refunded'] ?? 0) - $knownProcessed);
                abort_if($amount > $link->amount - $reserved - $external, 422, 'The refund exceeds the available payment balance.');
                $id = DB::table('staff_booking_refunds')->insertGetId([
                    'link_id' => $linkId, 'staff_id' => $actor->id, 'staff_name' => $actor->name, 'request_id' => $data['request_id'],
                    'amount' => $amount, 'reason' => $data['reason'], 'created_at' => now(), 'updated_at' => now(),
                ]);
                $row = DB::table('staff_booking_refunds')->find($id);
            }
            if ($row->status === 'submitting') {
                $this->submitRefund($row, $link->payment_id);
            }
            return $this->details($order->refresh());
        });
    }

    private function submitRefund(object $row, string $paymentId): void
    {
        $result = RazorpayService::refund($paymentId, $row->amount / 100, $row->reason,
            ['staff_refund_reference' => $row->request_id], $row->request_id);
        abort_unless($result['status'] ?? false, 502, 'Refund confirmation is pending. Use Refresh status to retry the same request.');
        $this->recordRefund($row, $result['data']);
    }

    private function recordRefund(object $row, array $entity): void
    {
        $link = DB::table('staff_booking_payment_links')->find($row->link_id);
        abort_unless($link && ($entity['payment_id'] ?? null) === $link->payment_id
            && (int) ($entity['amount'] ?? 0) === (int) $row->amount && ($entity['currency'] ?? '') === 'INR'
            && preg_match('/^rfnd_[A-Za-z0-9]+$/', $entity['id'] ?? ''), 502, 'Razorpay refund details could not be verified.');
        $state = in_array($entity['status'] ?? '', ['processed', 'failed'], true) ? $entity['status'] : 'pending';

        DB::transaction(function () use ($row, $entity, $state, $link): void {
            $order = $this->lockBookingForLink($link);
            $current = DB::table('staff_booking_refunds')->where('id', $row->id)->lockForUpdate()->first();
            if (in_array($current->status, ['processed', 'failed'], true)) {
                return;
            }
            abort_if($current->refund_id && $current->refund_id !== $entity['id'], 409, 'Refund reference mismatch.');
            DB::table('staff_booking_refunds')->where('id', $row->id)->update([
                'refund_id' => $entity['id'], 'status' => $state, 'updated_at' => now(),
            ]);
            if ($state !== 'processed') {
                return;
            }
            DB::afterCommit(fn () => app(StaffBookingWhatsApp::class)->sendFinancialNotice(
                $order->refresh(), $current, 'refund_processed'
            ));
            if ($order instanceof SelfDriveBooking) {
                $total = round((float) $order->refund_amount + $row->amount / 100, 2);
                $fullyRefunded = $total >= (float) $order->paid_amount;
                $order->forceFill([
                    'refund_amount' => $total, 'refund_reference' => $entity['id'],
                    'refund_status' => $fullyRefunded ? 'refunded' : 'partial_refund',
                    'payment_status' => $fullyRefunded ? 'refunded' : $order->payment_status,
                ])->saveQuietly();
                return;
            }

            $extra = $order->extraOptions ?? [];
            $total = round(max((float) ($order->refund_amount ?? 0), (float) ($extra['refund_amount'] ?? 0)) + $row->amount / 100, 2);
            $fullyRefunded = $order->paid_amount > 0 && $total >= $order->paid_amount;
            $metadata = ['refund_amount' => $total, 'refund_status' => $fullyRefunded ? 'refunded' : 'partial_refund',
                'refund_reference' => $entity['id'], 'last_refund_reference' => $entity['id']];
            $updates = ['extraOptions' => array_merge($extra, $metadata)];
            foreach ($metadata as $column => $value) {
                if (Schema::hasColumn('orders', $column)) {
                    $updates[$column] = $value;
                }
            }
            if ($fullyRefunded) {
                $updates['payment_status'] = 'refunded';
            }
            $order->forceFill($updates)->saveQuietly();
        });
    }

    public function handleWebhook(string $event, array $link, array $payment, array $refund): bool
    {
        if ($event === 'payment_link.paid' && ($link['reference_id'] ?? null)) {
            $row = DB::table('staff_booking_payment_links')->where('reference', $link['reference_id'])->first();
            if ($row) {
                if ($row->status !== 'paid') {
                    $this->saveLink($row, $link);
                    $link['order_id'] ??= $payment['order_id'] ?? null;
                    $this->settleLink($row, $link, $payment['id'] ?? null);
                }
                return true;
            }
        }
        if (in_array($event, ['refund.created', 'refund.processed', 'refund.failed'], true) && ! empty($refund['id'])) {
            $reference = $refund['receipt'] ?? data_get($refund, 'notes.staff_refund_reference');
            $query = DB::table('staff_booking_refunds')->where('refund_id', $refund['id']);
            if ($reference) {
                $query->orWhere('request_id', $reference);
            }
            if ($row = $query->first()) {
                $this->recordRefund($row, $refund);
                return true;
            }
        }
        if (in_array($event, ['payment.captured', 'order.paid', 'payment.failed'], true)) {
            if (data_get($payment, 'notes.staff_payment_reference')) {
                return true;
            }
            $gatewayOrder = $payment['order_id'] ?? null;
            if ($gatewayOrder && DB::table('staff_booking_payment_links')->where('gateway_order_id', $gatewayOrder)->exists()) {
                return true;
            }
        }
        return false;
    }
}
