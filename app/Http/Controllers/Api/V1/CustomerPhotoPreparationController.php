<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\MediaFormats;
use Illuminate\Http\Request;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

final class CustomerPhotoPreparationController
{
    public function __invoke(Request $request)
    {
        $request->validate(['photo' => 'required|file|max:25600']);
        $photo = $request->file('photo');
        $format = MediaFormats::inspect($photo, false, 'photo');
        $coder = match ($format['extension']) {
            'jpg' => 'jpeg', 'heic', 'heif', 'avif' => 'heic',
            default => $format['extension'],
        };
        $binary = config('customer_kyc.photo_converter', '/usr/bin/convert');
        abort_unless(is_string($binary) && is_executable($binary), 503,
            'Photo conversion is not available. Open the photo on your phone or save a JPEG copy.');

        // Fixed format from content inspection. Decode only the first frame,
        // constrain CPU and memory, remove metadata, and never persist the original.
        $process = new Process([
            $binary, '-limit', 'thread', '2', '-limit', 'time', '20',
            '-limit', 'memory', '192MiB', '-limit', 'map', '256MiB',
            '-limit', 'disk', '0', '-limit', 'width', '16000', '-limit', 'height', '16000',
            $coder.':'.$photo->getPathname().'[0]', '-auto-orient', '-thumbnail', '1920x1920>',
            '-background', 'white', '-alpha', 'remove', '-alpha', 'off', '-strip',
            '-sampling-factor', '4:2:0', '-quality', '83', '-define', 'jpeg:extent=700KB', 'jpeg:-',
        ]);
        $process->setTimeout(23);
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            MediaFormats::fail('This photo could not be decoded. Retake the photo or choose another copy.', 'photo');
        }
        $bytes = $process->getOutput();
        if (!$process->isSuccessful() || !str_starts_with($bytes, "\xFF\xD8") || strlen($bytes) > 800 * 1024) {
            MediaFormats::fail('This photo could not be converted. Retake the photo or choose another copy.', 'photo');
        }

        return response($bytes, 200, [
            'Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
