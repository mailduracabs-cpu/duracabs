<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Media\MediaService;
use App\Models\CustomerKycProfile;
use App\Models\User;
use App\Models\SelfDriveBooking;
use App\Services\Identity\CustomerDigiLocker;
use App\Services\Identity\IdentityProviderException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class CustomerKycController
{
    public const SLOTS = ['masked_aadhaar', 'aadhaar_back', 'licence_front', 'licence_back'];
    public const CONSENT_VERSION = 'customer-kyc-v1';

    public function status(Request $request)
    {
        $user = $this->customer($request);
        return $this->state($user, CustomerKycProfile::find($user->id));
    }

    public function start(Request $request, CustomerDigiLocker $provider)
    {
        $user = $this->customer($request);
        $this->consent($request);
        abort_unless(config('customer_kyc.digital'), 409, 'Digital verification is not available. You can use manual review.');
        return $this->run($user, function (User $fresh, ?CustomerKycProfile $row) use ($provider) {
            $this->assertEditable($fresh, $row);
            $environment = $provider->environment();
            if ($row?->state === 'pending_digital' && $row->environment === $environment && $row->expires_at?->isFuture()) {
                return $this->state($fresh, $row);
            }
            $session = $provider->start();
            $row = CustomerKycProfile::updateOrCreate(['user_id' => $fresh->id], [
                'state' => 'pending_digital', 'method' => 'digilocker', 'environment' => $environment,
                'session_ref' => $session['session_id'], 'session_url' => $session['authorization_url'],
                'expires_at' => now()->addMinutes(25), 'consented_at' => now(), 'consent_version' => self::CONSENT_VERSION, 'evidence' => null,
            ]);
            self::audit($fresh->id, 'digital_started');
            return $this->state($fresh, $row);
        });
    }

    public function sync(Request $request, CustomerDigiLocker $provider)
    {
        $user = $this->customer($request);
        logger()->info('Customer KYC sync invoked', ['user_id' => $user->id]);
        abort_unless(config('customer_kyc.digital'), 409, 'Digital verification is not available.');
        return $this->run($user, function (User $fresh, ?CustomerKycProfile $row) use ($provider) {
            if ($fresh->isKycApproved() || $row?->state !== 'pending_digital') return $this->state($fresh, $row);
            if ($row->environment !== $provider->environment()) {
                $result = ['state' => 'digital_incomplete'];
            } else {
                $result = $provider->verifyAadhaar($row->session_ref);
            }
            if ($result['state'] === 'pending_digital') return $this->state($fresh, $row);
            DB::transaction(function () use ($fresh, $row, $result) {
                $lockedUser = User::query()->lockForUpdate()->findOrFail($fresh->id);
                $this->assertEditable($lockedUser, $row);
                $verified = $result['state'] === 'verified';
                $row->update([
                    'state' => $result['state'], 'session_ref' => null, 'session_url' => null,
                    'expires_at' => null, 'evidence' => $result['evidence'] ?? null,
                    'verified_at' => $verified ? now() : null,
                ]);
                if ($verified) {
                    $lockedUser->update(['kyc_status' => User::KYC_VENDOR_APPROVED]);
                    $this->updateUpcomingBookings($lockedUser->id, true);
                }
                self::audit($fresh->id, $result['state']);
            });
            return $this->state($fresh->fresh(), $row);
        });
    }

    public function manual(Request $request)
    {
        $user = $this->customer($request);
        $this->consent($request);
        $rules = ['masked_confirmed' => ['required', 'accepted']];
        foreach (self::SLOTS as $slot) $rules[$slot] = ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'];
        $request->validate($rules);

        return $this->run($user, function (User $fresh, ?CustomerKycProfile $row) use ($request) {
            $this->assertEditable($fresh, $row);
            $previousFiles = $row?->method === 'manual'
                ? array_column(self::manualPhotos($fresh), 'path') : [];
            $files = [];
            try {
                foreach (self::SLOTS as $slot) {
                    $file = $request->file($slot);
                    $media = app(MediaService::class)->uploadEncryptedKyc($file, $fresh, $slot);
                    $files[$slot] = ['path' => $media->storedPath(), 'mime' => 'image/webp', 'media_id' => $media->id];
                }
                $row = DB::transaction(function () use ($fresh, $row, $files) {
                    $lockedUser = User::query()->lockForUpdate()->findOrFail($fresh->id);
                    $this->assertEditable($lockedUser, $row);
                    $profile = CustomerKycProfile::updateOrCreate(['user_id' => $fresh->id], [
                        'state' => 'pending_review', 'method' => 'manual', 'environment' => null,
                        'session_ref' => null, 'session_url' => null, 'expires_at' => null,
                        'evidence' => $files, 'consented_at' => now(), 'consent_version' => self::CONSENT_VERSION, 'verified_at' => null,
                    ]);
                    $lockedUser->update(['kyc_status' => User::KYC_UPLOADED]);
                    self::audit($fresh->id, 'manual_submitted');
                    return $profile;
                });
            } catch (Throwable $error) {
                foreach ($files as $file) app(MediaService::class)->deleteApplicationFile('local', $file['path']);
                throw $error;
            }
            foreach ($previousFiles as $oldPath) {
                try {
                    app(MediaService::class)->deleteApplicationFile('local', $oldPath);
                } catch (Throwable) {
                    // A stored replacement remains valid if old-file cleanup needs retrying.
                }
            }
            return $this->state($fresh->fresh(), $row);
        });
    }

    public function adminFile(Request $request, User $user, string $slot)
    {
        abort_unless($request->user()?->isAdmin() && $request->user()?->canUseAdminLogin(), 403);
        $headers = [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
        ];
        $column = \App\Filament\Support\CustomerAdminDetails::LEGACY_FILES[$slot] ?? null;
        if ($column !== null) {
            $path = $user->getAttribute($column);
            abort_unless(is_string($path), 404);
            foreach (['local' => 'private-kyc', 'public' => 'customer-documents'] as $disk => $directory) {
                $prefix = 'self-drive/'.$directory.'/'.$user->id.'/';
                $name = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : '';
                if (! preg_match('/\A[A-Za-z0-9_-]+\.(jpe?g|png|webp)\z/i', $name)) {
                    continue;
                }
                $storage = Storage::disk($disk);
                abort_unless($storage->exists($path), 404);
                $mime = $storage->mimeType($path);
                abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true), 404);
                return $storage->response($path, $name, $headers + ['Content-Type' => $mime], 'inline');
            }
            abort(404);
        }

        abort_unless($slot === 'digital_photo' || in_array($slot, self::SLOTS, true), 404);
        $row = CustomerKycProfile::findOrFail($user->id);
        if ($slot === 'digital_photo') {
            abort_unless($row->method === 'digilocker' && !empty($row->evidence['aadhaar_verified']), 404);
            $file = $row->evidence['photo'] ?? null;
            $mime = $file['mime'] ?? null;
            abort_unless(in_array($mime, ['image/jpeg', 'image/png'], true) && is_string($file['base64'] ?? null), 404);
            $bytes = base64_decode($file['base64'], true);
            abort_if($bytes === false || $bytes === '', 404);
            return response($bytes, 200, $headers + ['Content-Type' => $mime]);
        }

        return self::manualPhotoResponse($user, $slot);
    }

    public static function manualPhotos(User $user): array
    {
        $row = CustomerKycProfile::find($user->id);
        if ($row?->method !== 'manual') {
            return [];
        }

        $files = [];
        foreach (self::SLOTS as $slot) {
            $file = $row->evidence[$slot] ?? [];
            $path = $file['path'] ?? null;
            $prefix = 'private/customer-kyc/'.$user->id.'/';
            if (is_string($path) && str_starts_with($path, $prefix)
                && preg_match('/\A[0-9a-f-]{36}\.enc\z/i', substr($path, strlen($prefix)))
                && in_array($file['mime'] ?? null, ['image/jpeg', 'image/png', 'image/webp'], true)
                && Storage::disk('local')->exists($path)) {
                $files[$slot] = $file;
            }
        }

        return $files;
    }

    // Callers must authorize the customer before invoking this method.
    public static function manualPhotoResponse(User $user, string $slot)
    {
        $file = self::manualPhotos($user)[$slot] ?? null;
        abort_unless($file !== null, 404);
        try {
            $bytes = Crypt::decryptString(Storage::disk('local')->get($file['path']));
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            abort(404);
        }

        return response($bytes, 200, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
            'Content-Type' => $file['mime'],
        ]);
    }

    public function adminUpdatePhoto(Request $request, User $user, string $slot)
    {
        $admin = $request->user();
        abort_unless($admin instanceof User && $admin->isAdmin() && $admin->canUseAdminLogin(), 403);
        $legacyColumn = \App\Filament\Support\CustomerAdminDetails::LEGACY_FILES[$slot] ?? null;
        abort_unless($legacyColumn !== null || in_array($slot, self::SLOTS, true), 404);

        $input = $request->validate([
            'operation' => 'required|in:replace,delete',
            'photo' => ['required_if:operation,replace', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);
        $deleting = $input['operation'] === 'delete';
        $this->withLock($user->id, function () use ($admin, $user, $slot, $legacyColumn, $deleting, $request): void {
            $fresh = User::findOrFail($user->id);
            $photo = $deleting ? null : $request->file('photo');
            $newFile = null;
            try {
                $oldFile = DB::transaction(function () use ($admin, $fresh, $slot, $legacyColumn, $deleting, $photo, &$newFile) {
                    $customer = User::query()->lockForUpdate()->findOrFail($fresh->id);
                    $profile = CustomerKycProfile::whereKey($customer->id)->lockForUpdate()->first();
                    if ($legacyColumn === null) {
                        abort_unless($profile?->method === 'manual', 404);
                        $files = $profile->evidence ?? [];
                        $oldFile = $this->adminPhotoStorage($customer, $files[$slot]['path'] ?? null);
                        abort_if($deleting && ! isset($files[$slot]), 404);
                        if ($photo instanceof UploadedFile) {
                            $newFile = $this->storeAdminPhoto($photo, $customer, true, $slot);
                            $files[$slot] = ['path' => $newFile['path'], 'mime' => $newFile['mime'], 'media_id' => $newFile['media_id']];
                        } else {
                            unset($files[$slot]);
                        }

                        $profile->update([
                            'state' => $files === [] ? 'not_verified' : 'pending_review',
                            'evidence' => $files,
                            'verified_at' => null,
                        ]);
                        $customer->update(['kyc_status' => array_diff(self::SLOTS, array_keys($files)) === []
                            ? User::KYC_UPLOADED : User::KYC_NOT_UPLOADED]);
                        $this->updateUpcomingBookings($customer->id, false);
                    } else {
                        $oldPath = $customer->getAttribute($legacyColumn);
                        $oldFile = $this->adminPhotoStorage($customer, $oldPath);
                        foreach (\App\Filament\Support\CustomerAdminDetails::LEGACY_FILES as $otherColumn) {
                            if ($otherColumn !== $legacyColumn && $customer->getAttribute($otherColumn) === $oldPath) {
                                $oldFile = null;
                            }
                        }
                        abort_if($deleting && blank($oldPath), 404);
                        if ($photo instanceof UploadedFile) {
                            $newFile = $this->storeAdminPhoto($photo, $customer, false, $slot);
                        }
                        $customer->update([$legacyColumn => $newFile['path'] ?? null]);
                        if (! $profile || ($profile->method === 'digilocker' && $profile->state !== 'verified')) {
                            $complete = true;
                            foreach (\App\Filament\Support\CustomerAdminDetails::LEGACY_FILES as $column) {
                                $complete = $complete && filled($customer->getAttribute($column));
                            }
                            $customer->update(['kyc_status' => $complete ? User::KYC_UPLOADED : User::KYC_NOT_UPLOADED]);
                            $this->updateUpcomingBookings($customer->id, false);
                            SelfDriveBooking::query()->where('customer_id', $customer->id)
                                ->where('booking_type', 'car')->where('vendor_confirmation_status', 'confirmed')
                                ->whereIn('status', [SelfDriveBooking::STATUS_CONFIRMED, SelfDriveBooking::STATUS_PICKUP_PENDING])
                                ->whereNull('trip_start_datetime')
                                ->update(['document_status' => $complete ? 'under_verification' : 'partially_uploaded']);
                        }
                    }
                    self::audit($customer->id, $deleting ? 'admin_photo_deleted' : 'admin_photo_replaced', $admin->id, $slot);

                    return $oldFile;
                });
            } catch (Throwable $error) {
                if ($newFile !== null) {
                    app(MediaService::class)->deleteApplicationFile($newFile['disk'], $newFile['path']);
                }

                throw $error;
            }

            if ($oldFile !== null && ! app(MediaService::class)->deleteApplicationFile($oldFile['disk'], $oldFile['path'])) {
                logger()->warning('KYC old photo cleanup failed', ['user_id' => $fresh->id, 'slot' => $slot]);
                session()->flash('kyc_photo_error', 'Record updated. The old file still needs storage cleanup.');
            }
        });

        return redirect()->back()->with('kyc_photo_notice', $deleting ? 'KYC photo deleted.' : 'KYC photo updated.');
    }

    private function storeAdminPhoto(UploadedFile $photo, User $customer, bool $profile, string $slot): array
    {
        $service = app(MediaService::class);
        $media = $profile ? $service->uploadEncryptedKyc($photo, $customer, $slot)
            : $service->uploadApplicationFile($photo, \App\Enums\MediaType::Document,
                $customer, $slot, 'customer-trip-kyc', [
                    'directory' => 'self-drive/private-kyc/'.$customer->id,
                    'uploaded_by' => $customer->id,
                ]);
        return ['disk' => $media->disk, 'path' => $media->storedPath(),
            'mime' => $media->mime_type, 'media_id' => $media->id];
    }

    private function adminPhotoStorage(User $customer, mixed $path): ?array
    {
        if (! is_string($path)) {
            return null;
        }
        foreach ([
            ['local', 'private/customer-kyc', '[a-fA-F0-9-]+\.enc'],
            ['local', 'self-drive/private-kyc', '[A-Za-z0-9_-]+\.(?:jpe?g|png|webp)'],
            ['public', 'self-drive/customer-documents', '[A-Za-z0-9_-]+\.(?:jpe?g|png|webp)'],
        ] as [$disk, $directory, $pattern]) {
            $prefix = $directory.'/'.$customer->id.'/';
            if (str_starts_with($path, $prefix) && preg_match('/\A'.$pattern.'\z/i', substr($path, strlen($prefix)))) {
                return ['disk' => $disk, 'path' => $path];
            }
        }

        return null;
    }

    public function adminReview(User $admin, User $customer, string $action, string $reason = ''): void
    {
        abort_unless($admin->isAdmin() && $admin->canUseAdminLogin(), 403);
        abort_unless(in_array($action, ['approve', 'reject', 'reset'], true), 422);
        $reason = trim($reason);
        if ($action === 'reject') {
            \Illuminate\Support\Facades\Validator::make(['reason' => $reason], [
                'reason' => ['required', 'string', 'max:255'],
            ])->validate();
        }
        $this->withLock($customer->id, function () use ($admin, $customer, $action, $reason) {
            $paths = DB::transaction(function () use ($admin, $customer, $action, $reason) {
                $user = User::query()->lockForUpdate()->findOrFail($customer->id);
                $row = CustomerKycProfile::whereKey($user->id)->lockForUpdate()->first();
                if ($action === 'reset') {
                    abort_unless($row || $user->isKycApproved(), 409, 'There is no KYC to reset.');
                    $files = $row?->method === 'manual' ? array_column($row->evidence ?? [], 'path') : [];
                    $row?->delete();
                    $user->update([
                        'kyc_status' => User::KYC_NOT_UPLOADED, 'aadhar_number' => null,
                        'aadhar_front' => null, 'aadhar_back' => null, 'driving_licence_number' => null,
                        'driving_licence_front' => null, 'driving_licence_back' => null,
                    ]);
                    $this->updateUpcomingBookings($user->id, false);
                    self::audit($user->id, 'admin_reset', $admin->id, $reason);
                    return array_values(array_filter($files, fn ($path) =>
                        is_string($path) && str_starts_with($path, 'private/customer-kyc/'.$user->id.'/')));
                }
                abort_unless($row?->state === 'pending_review' && $row->method === 'manual', 409, 'No manual KYC is awaiting review.');
                $approve = $action === 'approve';
                abort_if($approve && array_diff(self::SLOTS, array_keys(self::manualPhotos($user))) !== [], 409,
                    'All KYC photos are required before approval.');
                $row->update(['state' => $approve ? 'verified' : 'rejected', 'verified_at' => $approve ? now() : null]);
                $user->update(['kyc_status' => $approve ? User::KYC_VENDOR_APPROVED : User::KYC_VENDOR_REJECTED]);
                $this->updateUpcomingBookings($user->id, $approve);
                self::audit($user->id, $approve ? 'admin_approved' : 'admin_rejected', $admin->id, $reason);
                return [];
            });
            if ($paths !== []) {
                foreach ($paths as $path) {
                    try {
                        $disk = Storage::disk('local');
                        if ($disk->exists($path) && !app(MediaService::class)->deleteApplicationFile('local', $path)) {
                            logger()->error('KYC reset private-file cleanup pending', [
                                'user_id' => $customer->id,
                                'path' => $path,
                            ]);
                        }
                    } catch (\Throwable $e) {
                        logger()->error('KYC reset private-file cleanup pending', [
                            'user_id' => $customer->id,
                            'path' => $path,
                            'error_class' => get_class($e),
                        ]);
                    }
                }
            }
        });
    }

    private function updateUpcomingBookings(int $userId, bool $approved): void
    {
        // Approval changes the pre-trip document gate, not the trip or payment.
        SelfDriveBooking::query()->where('customer_id', $userId)
            ->where('booking_type', 'car')->where('vendor_confirmation_status', 'confirmed')
            ->whereIn('status', [SelfDriveBooking::STATUS_CONFIRMED, SelfDriveBooking::STATUS_PICKUP_PENDING])
            ->whereNull('trip_start_datetime')
            ->update([
                'document_status' => $approved ? 'approved' : 'not_uploaded',
                'documents_verified_at' => $approved ? now() : null,
            ]);
    }

    private function customer(Request $request): User
    {
        abort_unless(config('customer_kyc.enabled'), 404);
        $user = $request->user();
        abort_unless($user instanceof User && $user->isCustomer() && $user->isActiveAccount(), 403);
        return $user;
    }

    private function consent(Request $request): void
    {
        $request->validate(['consent' => ['required', 'accepted'], 'consent_version' => ['required', 'in:'.self::CONSENT_VERSION]]);
    }

    private function assertEditable(User $user, ?CustomerKycProfile $row): void
    {
        abort_if($user->isKycApproved() || $row?->locked(), 409, 'KYC is locked. Contact support for a correction.');
    }

    private function state(User $user, ?CustomerKycProfile $row)
    {
        $state = $user->isKycApproved() ? 'verified' : ($row?->state ?? 'not_verified');
        if ($state === 'pending_digital' && !$row->expires_at?->isFuture()) $state = 'digital_incomplete';
        $pending = $state === 'pending_digital';
        $evidence = $row?->method === 'digilocker' ? ($row->evidence ?? []) : [];
        $aadhaarVerified = !empty($evidence['aadhaar_verified']);
        $last4 = $evidence['aadhaar_last4'] ?? null;
        $masked = is_string($last4) && preg_match('/^[0-9]{4}$/', $last4)
            ? 'XXXX XXXX '.$last4 : null;
        $photo = $evidence['photo'] ?? null;
        $photoAvailable = $aadhaarVerified
            && is_array($photo)
            && in_array($photo['mime'] ?? null, ['image/jpeg', 'image/png'], true)
            && !empty($photo['base64']);

        return response()->json(['data' => [
            'aadhaar_verified' => $aadhaarVerified,
            'aadhaar_name' => $aadhaarVerified ? ($evidence['aadhaar_name'] ?? null) : null,
            'aadhaar_dob' => $aadhaarVerified ? ($evidence['aadhaar_dob'] ?? null) : null,
            'aadhaar_address' => $aadhaarVerified ? ($evidence['address'] ?? null) : null,
            'aadhaar_masked_number' => $aadhaarVerified ? $masked : null,
            'aadhaar_gender' => $aadhaarVerified ? ($evidence['gender'] ?? null) : null,
            'aadhaar_photo_available' => $photoAvailable,
            'driving_licence_verified' => !empty($evidence['driving_licence_verified']),
            'state' => $state, 'locked' => $user->isKycApproved() || ($row?->locked() ?? false),
            'method' => $row?->method, 'digital_available' => (bool) config('customer_kyc.digital'),
            'authorization_url' => $pending ? $row->session_url : null,
            'rejection_reason' => $state === 'rejected'
                ? DB::table('customer_kyc_events')->where('user_id', $user->id)
                    ->where('event', 'admin_rejected')->orderByDesc('id')->value('reason')
                : null,
            'consent_version' => self::CONSENT_VERSION,
        ]])->header('Cache-Control', 'private, no-store');
    }

    private function run(User $user, callable $callback)
    {
        try {
            return $this->withLock($user->id, fn () => $callback($user->fresh(), CustomerKycProfile::find($user->id)));
        } catch (IdentityProviderException $error) {
            return response()->json(['message' => $error->getMessage()], $error->httpStatus)
                ->header('Cache-Control', 'private, no-store');
        }
    }

    private function withLock(int $userId, callable $callback)
    {
        $lock = Cache::lock('customer-kyc:'.$userId, 150);
        abort_unless($lock->get(), 429, 'A verification request is already processing. Please wait.');
        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    private static function audit(int $userId, string $event, ?int $actorId = null, string $reason = ''): void
    {
        DB::table('customer_kyc_events')->insert([
            'user_id' => $userId, 'actor_id' => $actorId, 'event' => $event,
            'reason' => $reason !== '' ? $reason : null, 'created_at' => now(),
        ]);
    }
}
