<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class CustomerSupportLocationController
{
    private const SESSION_SECONDS = 900;
    private const BROWSER_IDLE_SECONDS = 900;
    private const FRESH_SECONDS = 60;

    public function start(Request $request)
    {
        $id = $this->customerId($request);
        $options = $request->validate([
            'mode' => ['sometimes', 'in:browser'],
            'resume_session' => ['sometimes', 'required', 'uuid'],
        ]);
        $browser = ($options['mode'] ?? null) === 'browser';
        $resumeId = $options['resume_session'] ?? null;
        abort_if($resumeId !== null && ! $browser, 422);
        $session = Cache::lock(self::key($id).':lock', 10)->block(5, function () use ($id, $browser, $resumeId): array {
            $key = self::key($id);
            $saved = $resumeId !== null ? Cache::get($key) : null;
            if (is_array($saved) && $saved['expires_at'] > now()->timestamp) {
                abort_unless($saved['id'] === $resumeId && ($saved['renewable'] ?? false), 409);

                return [
                    'id' => $saved['id'],
                    'expires_at' => $saved['expires_at'],
                    'renewable' => true,
                ];
            }

            $lifetime = $browser ? self::BROWSER_IDLE_SECONDS : self::SESSION_SECONDS;
            $session = [
                'id' => $resumeId ?? (string) Str::uuid(),
                'expires_at' => now()->timestamp + $lifetime,
                'renewable' => $browser,
            ];
            Cache::put($key, $session, $lifetime);

            return $session;
        });

        return response()->json($session)->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, string $session)
    {
        $id = $this->customerId($request);
        $data = $request->validate([
            'mode' => ['sometimes', 'in:browser'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);
        Cache::lock(self::key($id).':lock', 10)->block(5, function () use ($id, $session, $data): void {
            $key = self::key($id);
            $saved = Cache::get($key);
            $browser = ($data['mode'] ?? null) === 'browser';
            abort_unless(is_array($saved) && $saved['expires_at'] > now()->timestamp, $browser ? 410 : 409);
            abort_unless($saved['id'] === $session && (! $browser || ($saved['renewable'] ?? false)), 409);
            $saved['position'] = [
                'latitude' => round((float) $data['latitude'], 5),
                'longitude' => round((float) $data['longitude'], 5),
                'updated_at' => now()->timestamp,
            ];
            if (($saved['renewable'] ?? false) === true) {
                $saved['expires_at'] = now()->timestamp + self::BROWSER_IDLE_SECONDS;
            }
            Cache::put($key, $saved, max(1, $saved['expires_at'] - now()->timestamp));
        });

        return response()->noContent();
    }

    public function stop(Request $request, string $session)
    {
        $id = $this->customerId($request);
        Cache::lock(self::key($id).':lock', 10)->block(5, function () use ($id, $session): void {
            $key = self::key($id);
            if (data_get(Cache::get($key), 'id') === $session) {
                Cache::forget($key);
            }
        });

        return response()->noContent();
    }

    public static function recentPosition(int $userId): ?array
    {
        $session = Cache::get(self::key($userId));
        $position = $session['position'] ?? null;
        $now = now()->timestamp;
        if (! is_array($position) || $session['expires_at'] <= $now
            || $position['updated_at'] <= $now - self::FRESH_SECONDS) {
            return null;
        }

        return $position;
    }

    private function customerId(Request $request): int
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isActiveAccount() && $user->isCustomer(), 403);

        return (int) $user->id;
    }

    private static function key(int $id): string
    {
        return 'customer-support-location:'.$id;
    }
}
