<?php

namespace App\Services;

use App\Models\SelfDriveBooking;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Actual return, a declared receipt and completion commit as one booking write. */
class AdminSelfDriveCompletion
{
    public function version(SelfDriveBooking $booking): string
    {
        $attributes = $booking->getAttributes();
        // Table-only review aggregates are not part of the booking/payment version.
        unset($attributes['trip_rating_average'], $attributes['trip_rating_count'], $attributes['trip_complaint_count']);
        ksort($attributes);
        return hash_hmac('sha256', json_encode($attributes), (string) config('app.key'));
    }

    public function returned(SelfDriveBooking $booking): bool
    {
        return (bool) ($booking->trip_end_datetime && $booking->final_bill_generated_at
            && (in_array(data_get($booking->return_completion_audit, 'method'), ['vendor_inspection', 'admin_override'], true)
                || ($booking->return_admin_confirmed_at && $booking->return_admin_confirmed_by && filled($booking->return_admin_reason))));
    }

    // minimal-completion-v2
    public function quickInput(SelfDriveBooking $booking, array $input): array
    {
        $input['completion_note'] = 'Quick completion confirmed in the admin panel.';
        $input['received_amount'] = $input['received_amount'] ?? 0;
        if ($this->returned($booking)) return $input;

        $clock = Validator::make($input, ['quick_at' => ['required', 'date', 'before_or_equal:now']])->validate();
        $at = \Carbon\Carbon::parse($clock['quick_at']);
        $start = $booking->trip_start_datetime ?? $booking->start_datetime;
        $scheduledEnd = $booking->end_datetime && $start
            && $booking->end_datetime->gt($start) && $booking->end_datetime->lte($at);
        $end = $booking->trip_end_datetime ?? ($scheduledEnd ? $booking->end_datetime : $at);
        if (!$start || $start->gt($at) || !$end || $end->lte($start)) {
            $this->fail('Booking has not started or its saved dates are invalid. Correct the booking dates first.');
        }
        $input['started_at'] = $start->format('Y-m-d H:i:s');
        $input['returned_at'] = $end->format('Y-m-d H:i:s');
        $input['start_km'] = $booking->start_km ?? ($input['start_km'] ?? null);
        $input['end_km'] = $input['end_km'] ?? $booking->end_km ?? data_get($booking->return_draft, 'details.end_km');
        $input['fuel'] = $input['fuel'] ?? $booking->drop_fuel_level ?? data_get($booking->return_draft, 'details.fuel');
        // Existing charges are retained; this short form never adds an undisclosed charge.
        foreach (['damage_amount', 'fuel_charge', 'cleaning_charge', 'other_charge'] as $key) {
            $input[$key] = $booking->{$key} ?? 0;
        }
        $input['note'] = $booking->damage_note ?: data_get($booking->return_draft, 'details.note')
            ?: 'Existing recorded charges retained during admin quick completion.';
        $input['reason'] = 'Admin quick completion confirmed using saved trip dates or booking schedule.';
        $input['_quick_date_sources'] = [
            'start' => $booking->trip_start_datetime ? 'recorded_actual' : 'booking_schedule',
            'end' => $booking->trip_end_datetime ? 'recorded_actual'
                : ($scheduledEnd ? 'booking_schedule' : 'quick_completion_time'),
        ];
        return $input;
    }

    public function quickPreview(SelfDriveBooking $booking, array $input): array
    {
        $returns = app(PartnerReturnCompletionService::class);
        return $this->returned($booking) ? $returns->bill($booking)
            : $returns->preview($booking, $this->quickInput($booking, $input), true);
    }

    public function completeQuick(int $id, array $input, User $actor): SelfDriveBooking
    {
        abort_unless($actor->canUseAdminLogin(), 403);
        return $this->complete($id, $this->quickInput(SelfDriveBooking::findOrFail($id), $input), $actor);
    }

    // completion-security-refund-v3
    private function refundInput(array $input): ?array
    {
        Validator::make($input, ['refund_security' => ['nullable', 'boolean']])->validate();
        if (empty($input['refund_security'])) return null;
        $data = Validator::make($input, [
            'security_refund_amount' => ['required', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,2'],
            'security_refund_method' => ['required', 'in:cash,online'],
            'security_refund_reference' => ['required_if:security_refund_method,online', 'nullable', 'string', 'max:200'],
            'security_refund_confirmed' => ['required', 'accepted'],
        ])->validate();
        return [
            'amount' => number_format((float) $data['security_refund_amount'], 2, '.', ''),
            'method' => $data['security_refund_method'],
            'reference' => trim($data['security_refund_reference'] ?? ''),
        ];
    }

    private function checkRefundReplay(SelfDriveBooking $booking, ?array $refund): void
    {
        $saved = data_get($booking->return_completion_audit, 'completion.security_refund');
        $previous = $saved ? array_intersect_key($saved, array_flip(['amount', 'method', 'reference'])) : null;
        if ($previous !== $refund) {
            $this->fail('This completion was already saved with different refund details. Use Security Refund for any remaining actual refund.');
        }
    }

    public function complete(int $id, array $input, User $actor): SelfDriveBooking
    {
        abort_unless($actor->canUseAdminLogin(), 403);
        $receipt = Validator::make($input, [
            'completion_request' => ['required', 'uuid'],
            'completion_version' => ['required', 'string', 'size:64'],
            'received_amount' => ['required', 'numeric', 'min:0', 'max:10000000', 'decimal:0,2'],
            'received_method' => ['required_if:money_received,true', 'nullable', 'in:cash,upi,bank,card'],
            'received_reference' => ['nullable', 'string', 'max:200'],
            'money_received' => ['nullable', 'boolean'],
            'completion_note' => ['required', 'string', 'min:10', 'max:2000'],
        ])->validate();
        $refund = $this->refundInput($input);
        $amount = round((float) $receipt['received_amount'], 2);
        if ($amount > 0 && (empty($receipt['money_received']) || empty($receipt['received_method']))) {
            $this->fail('Confirm that this payment was actually received and choose its payment method.');
        }
        if ($amount > 0 && $receipt['received_method'] !== 'cash' && blank($receipt['received_reference'] ?? null)) {
            $this->fail('UPI, bank and card receipts require a transaction reference.');
        }
        $booking = SelfDriveBooking::findOrFail($id);
        $payments = app(StaffBookingPayments::class);
        return $payments->withPaymentLock($booking, function () use ($id, $input, $actor, $receipt, $amount, $payments, $refund): SelfDriveBooking {
            $booking = SelfDriveBooking::findOrFail($id);
            // Payment-link capture and manual cash must not both settle the same balance.
            // Check the form snapshot before contacting the gateway.
            if ($booking->status === 'completed' && data_get($booking->return_completion_audit, 'completion.request_id') === $receipt['completion_request']) {
                $this->checkRefundReplay($booking, $refund);
                return $booking;
            }
            if (!hash_equals($this->version($booking), $receipt['completion_version'])) {
                $this->fail('Booking or payment changed. Close and reopen the completion popup to review the current bill.');
            }
            if ($refund) {
                $summary = SelfDriveSecurityRefundService::summary($booking);
                if ($summary['pending'] === null || (float) $refund['amount'] > (float) $summary['pending'] + 0.009) {
                    $this->fail($summary['pending'] === null ? 'Reconcile the existing security refund first.'
                        : 'Available security refund is ₹'.$summary['pending'].'.');
                }
            }
            if ($amount > 0 && StaffBookingPayments::manages($id, 'self_drive')) {
                $payments->closeActiveLinks($booking, $actor);
            }
            return DB::transaction(function () use ($id, $input, $actor, $receipt, $amount, $refund): SelfDriveBooking {
                $booking = SelfDriveBooking::query()->lockForUpdate()->findOrFail($id);
                if ($booking->status === 'completed' && data_get($booking->return_completion_audit, 'completion.request_id') === $receipt['completion_request']) {
                    $this->checkRefundReplay($booking, $refund);
                    return $booking;
                }
                if (!hash_equals($this->version($booking), $receipt['completion_version'])) {
                    $this->fail('Booking or online payment changed. Reopen the completion popup; do not record the same payment again.');
                }
                if (in_array($booking->status, ['completed', 'cancelled', 'rejected', 'failed'], true)
                    || in_array($booking->booking_status, ['cancelled', 'rejected', 'failed'], true)) {
                    $this->fail('This booking cannot be completed from its current status.');
                }
                if ($booking->vendorPayoutItem()->exists()) {
                    $this->fail('Payout already exists. Reconcile the booking before changing its final bill.');
                }
                $returns = app(PartnerReturnCompletionService::class);
                $recorded = $this->returned($booking);
                if ($recorded) {
                    $balance = round((float) $booking->remaining_amount, 2);
                } else {
                    $preview = $returns->preview($booking, $input, true);
                    if (empty($input['confirmation']) || !hash_equals($preview['confirmation'], (string) $input['confirmation'])) {
                        $this->fail('Check the final bill preview before confirming completion.');
                    }
                    $balance = round((float) $preview['balance_due'], 2);
                }
                if (abs($amount - $balance) > 0.009) {
                    $this->fail('Remaining final-bill balance is ₹'.number_format($balance, 2).'. Enter only the payment actually received. Full settlement is required to complete the booking.');
                }
                if ($amount > 0) {
                    $booking->paid_amount = round((float) $booking->paid_amount + $amount, 2);
                    // Keep the original checkout/payment method so this receipt cannot silently reprice card fees.
                    // Receipt method and reference are saved separately in the completion audit below.
                    // For a new return, extra charges are applied by finish(). Do not clamp this receipt against the old bill.
                    if ($recorded) $booking->syncPayment();
                    $booking->saveQuietly();
                }
                $booking->refresh();
                if (!$recorded) {
                    // The original preview was verified above. Re-sign only for the audited receipt just written.
                    $input['confirmation'] = $returns->preview($booking, $input, true)['confirmation'];
                    $input['reviewed'] = true;
                    $booking = $returns->finish($id, $input, (int) $actor->id, true);
                } else {
                    $booking->syncPayment();
                    if ($booking->payment_status !== 'paid' || (float) $booking->remaining_amount > 0.009) {
                        $this->fail('Payment balance remains. Booking has not been completed.');
                    }
                    $booking->status = 'completed';
                    $booking->booking_status = 'completed';
                    $booking->settlement_status = 'completed';
                    $booking->completed_at ??= now();
                    $booking->save();
                }
                if ($booking->status !== 'completed') {
                    $this->fail('Final bill is not fully settled. No completion or receipt was saved.');
                }
                $audit = $booking->return_completion_audit ?? [];
                $audit['completion'] = [
                    'request_id' => $receipt['completion_request'], 'actor_id' => (int) $actor->id,
                    'recorded_at' => now()->toIso8601String(), 'received_amount' => $amount,
                    'received_method' => $amount > 0 ? $receipt['received_method'] : null,
                    'received_reference' => $amount > 0 ? ($receipt['received_reference'] ?? null) : null,
                    'note' => $receipt['completion_note'],
                    'date_sources' => $input['_quick_date_sources'] ?? null,
                ];
                $booking->return_completion_audit = $audit;
                $booking->saveQuietly();
                if ($refund) {
                    // This records a refund the admin has actually paid; it never initiates a bank transfer.
                    app(SelfDriveSecurityRefundService::class)->record($id, $refund + [
                        'refunded_at' => now()->toIso8601String(), 'confirmed' => true,
                        'request_key' => $receipt['completion_request'], 'skip_checks' => false,
                        'note' => 'Security returned during admin booking completion.',
                    ], (int) $actor->id);
                    $booking->refresh();
                    $audit = $booking->return_completion_audit ?? [];
                    $audit['completion']['security_refund'] = $refund + [
                        'request_key' => $receipt['completion_request'], 'recorded_at' => now()->toIso8601String(),
                    ];
                    $booking->return_completion_audit = $audit;
                    $booking->saveQuietly();
                }
                return $booking;
            });
        });
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['received_amount' => $message]);
    }
}
