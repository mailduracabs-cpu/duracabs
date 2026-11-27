<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\V1\CustomerKycController;
use App\Models\AppMedia;
use App\Models\CustomerKycProfile;
use App\Models\User;
use App\Services\Media\MediaService;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class SyncCustomerKycMedia extends Command
{
    protected $signature = 'media:sync-customer-kyc {--user= : Customer ID to sync}';
    protected $description = 'Register and optimize one customer manual KYC through the existing Media Library';

    public function handle(MediaService $service): int
    {
        $id = filter_var($this->option('user'), FILTER_VALIDATE_INT);
        if (!$id || $id < 1) { $this->error('Supply --user with a positive customer ID.'); return self::FAILURE; }
        $lock = Cache::lock('customer-kyc:'.$id, 150);
        if (!$lock->get()) { $this->error('KYC is busy. Retry after the current review/upload finishes.'); return self::FAILURE; }
        $created = [];
        try {
            $count = DB::transaction(function () use ($id, $service, &$created): int {
                $customer = User::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                $profile = CustomerKycProfile::query()->whereKey($id)->lockForUpdate()->first();
                if ($profile?->method !== 'manual') return 0;
                $evidence = $profile->evidence ?? [];
                $count = 0;
                foreach (CustomerKycController::manualPhotos($customer) as $slot => $file) {
                    $existing = isset($file['media_id']) ? AppMedia::query()->find($file['media_id']) : null;
                    if ($existing && $existing->original_path === $file['path'] &&
                        ($existing->metadata['encrypted'] ?? false) === true && $existing->fileExists()) continue;
                    $bytes = Crypt::decryptString(Storage::disk('local')->get($file['path']));
                    $temporary = tempnam(sys_get_temp_dir(), 'dura-kyc-');
                    if ($temporary === false) throw new \RuntimeException('Cannot create a private temporary file.');
                    try {
                        chmod($temporary, 0600);
                        if (file_put_contents($temporary, $bytes) === false) throw new \RuntimeException('Temporary KYC write failed.');
                        $extension = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$file['mime']];
                        $upload = new UploadedFile($temporary, 'kyc-'.$slot.'.'.$extension, $file['mime'], null, true);
                        $media = $service->uploadEncryptedKyc($upload, $customer, $slot);
                        $created[] = $media->original_path;
                        $evidence[$slot] = ['path' => $media->original_path, 'mime' => 'image/webp', 'media_id' => $media->id];
                        $count++;
                    } finally { unlink($temporary); }
                }
                if ($count > 0) $profile->forceFill(['evidence' => $evidence])->save();
                // Review state, verified_at, customer status and original encrypted files are preserved.
                return $count;
            });
            $this->info('Media Library KYC sync complete: '.$count.' photo(s). Review status preserved.');
            if ($count > 0) $this->line('Previous encrypted files retained privately as rollback backups.');
            return self::SUCCESS;
        } catch (Throwable $error) {
            foreach ($created as $path) Storage::disk('local')->delete($path);
            $this->error($error->getMessage());
            return self::FAILURE;
        } finally { $lock->release(); }
    }
}
