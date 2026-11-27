<?php

namespace App\Services;

use App\Models\User;

/** Mixed-role accounts keep their stored roles; this token is customer-only. */
final class CustomerAppAccess
{
    public const TOKEN = 'dura_customer_scoped_token';
    public const ABILITY = 'customer:access';

    public static function eligible(User $user): bool
    {
        return (bool) $user->is_active && $user->isCustomer();
    }

    public static function needsScope(User $user): bool
    {
        return $user->roles()->where('name', '!=', User::ROLE_CUSTOMER)->exists()
            || $user->permissions()->exists()
            || $user->staffAccountCreation()->exists()
            || \App\Models\FleetManagement\TransporterProfile::where('user_id', $user->id)->exists();
    }

    public static function restricted(?object $token): bool
    {
        return $token !== null && ($token->name === self::TOKEN
            || in_array(self::ABILITY, (array) $token->abilities, true));
    }

    public static function view(User $user): User
    {
        // In-memory relations only: never sync/detach roles or permissions.
        $user->loadMissing('roles');
        $user->setRelation('roles', $user->roles->filter(
            fn ($role) => $role->name === User::ROLE_CUSTOMER
        )->values());
        $user->setRelation('permissions', $user->newCollection());
        return $user;
    }

    public static function allows(string $action): bool
    {
        $action = ltrim($action, "\\");
        $prefix = 'App\\Http\\Controllers\\Api\\V1\\';
        $allowed = [
            'AuthController' => ['logout'],
            'HomeController' => ['appConfig', 'home', 'banners', 'popularRoutes', 'recommendedTrips', 'contact', 'settings', 'tourPackages', 'aiHomeFeed'],
            'MasterController' => ['cities', 'vehicleCategories', 'offers', 'pages', 'coupons', 'serviceTypes'],
            'SmartHomeController' => ['index', 'heroBanners', 'blocks'],
            'TaxiController' => ['home', 'categories', 'routes', 'search', 'popularDestinations', 'airportRoutes', 'fareEstimate', 'roundTripFareEstimate', 'localFareEstimate', 'roundTripMultiCityEstimate'],
            'MapsController' => ['placeAutocomplete', 'placeDetails', 'geocode', 'reverseGeocode'],
            'AiController' => ['chat', 'tripPlanner', 'tourItinerary', 'recommendation', 'search'],
            'ProfileController' => ['profile', 'update', 'addresses', 'saveAddress', 'deleteAddress', 'uploadProfileImage', 'logout', 'saveDeviceToken'],
            'BookingController' => ['store', 'index', 'show', 'cancel', 'coupons', 'applyCoupon', 'reschedule', 'confirm', 'driverDetails', 'updateLiveLocation', 'stopLiveLocation'],
            'SelfDriveController' => ['index', 'heroVehicles', 'search', 'show', 'checkAvailability', 'customerProfile', 'updateCustomerProfile', 'booking', 'pendingBooking', 'bookingStatus', 'bookingDetails', 'uploadAadhaar', 'uploadDrivingLicence', 'verifyPickupOtp', 'updateCustomerLiveLocation', 'stopCustomerLiveLocation', 'vehicleDocument', 'customerDocument', 'pickupUpload', 'refundStatus', 'kmCalculate', 'damageDetect', 'bikeIndex', 'bikeShow', 'bikeSearch', 'bikeCheckAvailability', 'bikeBooking', 'bikePendingBooking', 'bikeCancelBooking'],
            'SelfDriveBookingChatController' => ['index', 'store', 'incoming', 'call'],
            'SelfDriveReturnBillController' => ['show'],
            'CustomerKycController' => ['status', 'start', 'sync', 'manual'],
            'CustomerSupportLocationController' => ['start', 'update', 'stop'],
            'CustomerReferralController' => ['show', 'apply'],
            'TripReviewController' => ['profile', 'show', 'store'],
            'ReviewController' => ['index', 'store', 'myReviews'],
            'RatingController' => ['index', 'myRatings', 'store', 'summary'],
            'NotificationController' => ['index', 'read', 'readAll', 'count', 'saveDeviceToken', 'removeDeviceToken'],
            'WalletController' => ['balance', 'history', 'createRechargeOrder', 'verifyRechargePayment', 'payment'],
            'PaymentController' => ['razorpayOrder', 'verify', 'walletPayment', 'status', 'history'],
            'CustomerJourneyController' => ['searchPerformed', 'checkoutStarted', 'paymentStarted', 'paymentSucceeded', 'paymentFailed', 'bookingCompleted', 'bookingCancelled'],
            'CustomerAppReleaseController' => ['__invoke'],
        ];
        foreach ($allowed as $controller => $methods) {
            if (in_array($action, array_map(fn ($method) => $prefix.$controller.'@'.$method, $methods), true)) return true;
        }
        // Every unlisted action, including closures/admin/partner/staff, is denied.
        return false;
    }
}
