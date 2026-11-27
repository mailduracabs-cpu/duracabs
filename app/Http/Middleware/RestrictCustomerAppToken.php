<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\CustomerAppAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Sanctum;

final class RestrictCustomerAppToken
{
    public function handle(Request $request, Closure $next)
    {
        $bearer = $request->bearerToken();
        if (!$bearer) return $next($request);
        $model = Sanctum::personalAccessTokenModel();
        $token = $model::findToken($bearer);
        if (!CustomerAppAccess::restricted($token)) return $next($request);
        $user = $token->tokenable;
        $expiration = (int) config('sanctum.expiration', 0);
        if (!($user instanceof User) || !CustomerAppAccess::eligible($user)
            || (array) $token->abilities !== [CustomerAppAccess::ABILITY]
            || ($token->expires_at && $token->expires_at->isPast())
            || ($expiration > 0 && (!$token->created_at || $token->created_at->lte(now()->subMinutes($expiration))))) {
            return response()->json(['status' => false, 'message' => 'Please login again.'], 401);
        }
        if (!$request->is('api/*') || !CustomerAppAccess::allows($request->route()?->getActionName() ?? '')) {
            return response()->json(['status' => false, 'message' => 'Use the appropriate Admin or Partner login for this action.'], 403);
        }
        // A browser admin cookie must not override the scoped bearer identity.
        $user = CustomerAppAccess::view($user)->withAccessToken($token);
        Auth::guard('sanctum')->setUser($user);
        Auth::shouldUse('sanctum');
        $request->setUserResolver(fn ($guard = null) => $user);
        return $next($request);
    }
}
