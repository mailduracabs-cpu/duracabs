<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class CustomerKycManualThrottle
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Please sign in again.'], 401);
        }

        // Separate from DigiLocker, status polling and live location. A new key
        // retires the previous 3-per-hour block without flushing other caches.
        $key = 'customer-kyc-manual-upload-v3:'.$user->getAuthIdentifier();
        $attempts = RateLimiter::hit($key, 60);
        if ($attempts > 5) {
            $seconds = max(1, RateLimiter::availableIn($key));
            return response()->json([
                'message' => 'Too many attempts. Please wait before submitting again.',
                'retry_after' => $seconds,
            ], 429)->withHeaders([
                'Retry-After' => (string) $seconds,
                'X-RateLimit-Reset' => (string) (time() + $seconds),
                'Access-Control-Expose-Headers' => 'Retry-After, X-RateLimit-Reset',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        return $next($request);
    }
}
