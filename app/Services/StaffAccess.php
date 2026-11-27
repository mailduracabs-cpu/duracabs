<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class StaffAccess
{
    public const TOKEN = 'duracabs_staff_app';
    public const ACCESS = 'Use Staff App';
    public const INQUIRIES = 'View Staff App Inquiries';
    public const FOLLOW_UP = 'Record Staff App Follow-ups';
    public const WITH_DRIVER = 'Create Staff App With Driver Bookings';
    public const SELF_DRIVE = 'Create Staff App Self Drive Bookings';
    public const COLLECT = 'Collect Staff App Payments';
    public const REFUND = 'Refund Staff App Payments';

    public static function allowed(User $user, string $permission = self::ACCESS): bool
    {
        return $user->isActiveAccount() && ($user->isAdmin() || $user->checkPermissionTo($permission));
    }

    public static function user(Request $request, ?string $permission = null): User
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();
        abort_unless($user instanceof User && $token instanceof PersonalAccessToken
            && $token->name === self::TOKEN && in_array('staff:access', $token->abilities ?? [], true)
            && self::allowed($user), 401, 'Staff sign-in is required.');

        abort_if($permission && ! self::allowed($user, $permission), 403, 'Your staff role does not have this permission.');

        return $user;
    }

    public static function profile(User $user): array
    {
        return [
            'id' => $user->id,
            'contact_person' => $user->name,
            'mobile' => $user->mobile,
            'roles' => ['staff'],
            'can_report' => $user->isAdmin(),
            'can_view_inquiries' => self::allowed($user, self::INQUIRIES),
            'can_follow_up' => self::allowed($user, self::FOLLOW_UP),
            'can_book_with_driver' => self::allowed($user, self::WITH_DRIVER),
            'can_book_self_drive' => self::allowed($user, self::SELF_DRIVE),
            'can_collect' => self::allowed($user, self::COLLECT),
            'can_refund' => self::allowed($user, self::REFUND),
        ];
    }
}
