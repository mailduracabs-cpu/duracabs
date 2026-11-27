<?php

namespace App\Services;

use App\Models\SelfDriveBooking;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SelfDriveDeletionApproval
{
    private static array $approvedIds = [];

    public static function assertApproved(int $bookingId): void
    {
        if (!in_array($bookingId, self::$approvedIds, true)) {
            throw ValidationException::withMessages(['otp' => 'Admin OTP verification is required to delete a booking.']);
        }
    }

    public function request(array $ids, User $actor, string $reason): array
    {
        $this->authorize($actor);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 250) {
            throw ValidationException::withMessages(['reason' => 'Enter a deletion reason up to 250 characters.']);
        }
        $ids = $this->ids($ids);
        $bookings = SelfDriveBooking::query()->whereKey($ids)->orderBy('id')->get();
        abort_unless($bookings->count() === count($ids), 409, 'The selected bookings changed. Refresh the list.');

        // Limit OTP requests across different selections in this administrator session.
        $rateKey = 'self-drive-delete-request:'.$actor->id;
        if (!Cache::add($rateKey, true, now()->addMinute())) {
            throw ValidationException::withMessages(['otp' => 'Please wait one minute before requesting another deletion OTP.']);
        }

        return app(OtpService::class)->sendPurposeOtp($this->adminMobile(), $this->purpose($actor, $ids), [
            'booking_ids' => $ids, 'actor_id' => $actor->id, 'reason' => $reason,
            'versions' => $bookings->mapWithKeys(fn ($booking) => [$booking->id => StaffBookingEdits::version($booking)])->all(),
        ]);
    }

    public function delete(array $ids, User $actor, string $otp, string $verificationId): int
    {
        $this->authorize($actor);
        $ids = $this->ids($ids);
        $purpose = $this->purpose($actor, $ids);

        return Cache::lock('verify-'.$purpose, 30)->block(5, function () use ($ids, $actor, $otp, $verificationId, $purpose): int {
            return DB::transaction(function () use ($ids, $actor, $otp, $verificationId, $purpose): int {
                $records = SelfDriveBooking::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
                abort_unless($records->count() === count($ids), 409, 'The selected bookings changed. Refresh the list.');
                if ($verificationId === '') {
                    throw ValidationException::withMessages(['otp' => 'Send the Admin OTP first.']);
                }
                $result = app(OtpService::class)->verifyPurposeOtp($this->adminMobile(), $purpose, $otp, $verificationId);
                if (!($result['status'] ?? false)) {
                    throw ValidationException::withMessages(['otp' => $result['message'] ?? 'Admin OTP verification failed.']);
                }
                $approval = $result['data']['payload'] ?? [];
                abort_unless(($approval['booking_ids'] ?? []) === $ids && (int) ($approval['actor_id'] ?? 0) === (int) $actor->id,
                    403, 'This OTP belongs to another deletion request.');
                foreach ($records as $record) {
                    abort_unless(hash_equals($approval['versions'][$record->id] ?? '', StaffBookingEdits::version($record)),
                        409, 'A booking changed after the OTP request. Refresh and request approval again.');
                }

                DB::table('booking_deletion_audits')->insert([
                    'verification_id' => $verificationId, 'staff_id' => $actor->id, 'staff_name' => $actor->name,
                    'reason' => $approval['reason'], 'records' => $records->map(fn ($record) => [
                        'id' => $record->id, 'booking_no' => $record->booking_no, 'customer_id' => $record->customer_id,
                        'vehicle_id' => $record->vehicle_id, 'status' => $record->status,
                        'total' => $record->payableAmount(), 'paid' => $record->paid_amount,
                    ])->toJson(), 'created_at' => now(),
                ]);

                self::$approvedIds = $ids;
                try {
                    foreach ($records as $record) {
                        if (!$record->delete()) {
                            throw ValidationException::withMessages(['otp' => 'Booking deletion was blocked. Refresh and try again.']);
                        }
                    }
                } finally {
                    self::$approvedIds = [];
                }

                return $records->count();
            });
        });
    }

    private function authorize(User $actor): void
    {
        abort_unless($actor->isAdmin() && $actor->isActiveAccount(), 403, 'Only Admin can request booking deletion.');
    }

    private function adminMobile(): string
    {
        $mobile = preg_replace('/\D+/', '', (string) (
            config('services.wallet.super_admin_mobile') ?: config('services.whatsapp.admin_number')
        ));
        if (strlen($mobile) === 12 && str_starts_with($mobile, '91')) {
            $mobile = substr($mobile, 2);
        }
        if (strlen($mobile) !== 10) {
            throw ValidationException::withMessages(['otp' => 'Configure the Admin OTP mobile number in server settings.']);
        }

        return $mobile;
    }

    private function ids(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        abort_unless($ids !== [] && $ids[0] > 0, 422, 'Select bookings to delete.');

        return $ids;
    }

    private function purpose(User $actor, array $ids): string
    {
        return 'self_drive_delete_'.hash('sha256', $actor->id.'|'.session()->getId().'|'.implode(',', $ids));
    }
}
