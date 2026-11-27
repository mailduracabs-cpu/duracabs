<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\StaffAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class StaffProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return $this->profile(StaffAccess::user($request));
    }

    public function update(Request $request): JsonResponse
    {
        $actor = StaffAccess::user($request);
        $phone = ['nullable', 'string', 'regex:/^\+?[1-9]\d{7,14}$/'];
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'contact_mobile' => $phone,
            'whatsapp_number' => $phone,
            'file' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);
        $disk = Storage::disk('local');
        $file = $request->file('file');
        $photo = $file ? app(\App\Services\Media\MediaService::class)->uploadApplicationFile(
            $file, \App\Enums\MediaType::Profile, $actor, 'staff_profile_photo', 'staff-profile', [
                'disk' => 'local', 'is_public' => false, 'directory' => 'staff-profile-photos',
                'uploaded_by' => $actor->id,
            ])->storedPath() : null;
        abort_if($photo === false, 500, 'The profile photo could not be saved.');

        try {
            $previousPhoto = DB::transaction(function () use ($actor, $data, $photo): ?string {
                $user = User::query()->lockForUpdate()->findOrFail($actor->id);
                $previous = DB::table('staff_profiles')->where('user_id', $user->id)->value('photo_path');
                $user->update(['name' => $data['name']]);
                DB::table('staff_profiles')->updateOrInsert(['user_id' => $user->id], [
                    'contact_mobile' => $data['contact_mobile'] ?? null,
                    'whatsapp_number' => $data['whatsapp_number'] ?? null,
                    'photo_path' => $photo ?? $previous,
                    'updated_at' => now(),
                ]);

                return $previous;
            });
        } catch (Throwable $exception) {
            if ($photo) {
                app(\App\Services\Media\MediaService::class)->deleteApplicationFile('local', $photo);
            }
            throw $exception;
        }

        if ($photo && $previousPhoto) {
            app(\App\Services\Media\MediaService::class)->deleteApplicationFile('local', $previousPhoto);
        }

        return $this->profile($actor->refresh(), 'Staff profile saved.');
    }

    public function photo(Request $request): StreamedResponse
    {
        $actor = StaffAccess::user($request);
        $path = DB::table('staff_profiles')->where('user_id', $actor->id)->value('photo_path');
        $disk = Storage::disk('local');
        abort_unless($path && $disk->exists($path), 404);

        return $disk->response($path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function profile(User $actor, ?string $message = null): JsonResponse
    {
        $profile = DB::table('staff_profiles')->where('user_id', $actor->id)->first();

        return response()->json(['status' => true, 'message' => $message, 'data' => [
            'id' => $actor->id,
            'name' => $actor->name,
            'login_mobile' => $actor->mobile,
            'contact_mobile' => $profile ? $profile->contact_mobile : $actor->mobile,
            'whatsapp_number' => $profile?->whatsapp_number,
            'has_photo' => filled($profile?->photo_path),
        ]]);
    }
}
