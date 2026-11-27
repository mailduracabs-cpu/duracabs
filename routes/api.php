<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Api\MobileApiController;
use App\Http\Controllers\Api\V1\AdminApiController;
use App\Http\Controllers\Api\V1\AiController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BookingController;
use App\Http\Controllers\Api\V1\CustomerJourneyController;
use App\Http\Controllers\Api\V1\EmailController;
use App\Http\Controllers\Api\V1\HomeController;

use App\Http\Controllers\Api\V1\MapsController;
use App\Http\Controllers\Api\V1\MasterController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\RatingController;
use App\Http\Controllers\Api\V1\ReviewController;
use App\Http\Controllers\Api\V1\SelfDriveController;
use App\Http\Controllers\Api\V1\TaxiController;
use App\Http\Controllers\Api\V1\UploadController;
use App\Http\Controllers\Api\V1\WalletController;
use App\Http\Controllers\Api\V1\WhatsAppController;
use App\Http\Controllers\Api\V1\MediaController;
use App\Http\Controllers\Api\V1\CustomerLeadController;
use App\Http\Controllers\Api\V1\SmartHomeController;





/*
|--------------------------------------------------------------------------
| Smart Home CMS
|--------------------------------------------------------------------------
*/

Route::get('/smart-home', [
    SmartHomeController::class,
    'index',
]);

Route::get('/smart-home/hero-banners', [
    SmartHomeController::class,
    'heroBanners',
]);

Route::get('/smart-home/blocks/{blockType}', [
    SmartHomeController::class,
    'blocks',
])->where(
    'blockType',
    'hero|popular_route|featured_vehicle|recommended_vehicle|self_drive|offer|festival'
);
/*
|--------------------------------------------------------------------------
| inquiries User
|--------------------------------------------------------------------------
*/
Route::post('/inquiries', [CustomerLeadController::class, 'store']);
Route::get('/inquiries', [CustomerLeadController::class, 'index']);
/*
|--------------------------------------------------------------------------
| Authenticated User
|--------------------------------------------------------------------------
*/



Route::middleware('auth:sanctum')->get(
    '/user',
    function (Request $request) {
        return $request->user();
    }
);

/*
|--------------------------------------------------------------------------
| Old Mobile APIs
|--------------------------------------------------------------------------
|
| Existing Flutter/website compatibility ke liye in routes ko preserve
| kiya gaya hai.
|
*/

Route::post('/send-otp', [
    MobileApiController::class,
    'sendOtp',
]);

Route::post('/verify-otp', [
    MobileApiController::class,
    'verifyOtp',
]);

Route::get('/home', [
    MobileApiController::class,
    'home',
]);

Route::get('/cars', [
    MobileApiController::class,
    'cars',
]);

Route::get('/routes', [
    MobileApiController::class,
    'routes',
]);

Route::post('/booking', [
    MobileApiController::class,
    'booking',
]);

/*
|--------------------------------------------------------------------------
| Meta WhatsApp Cloud API Webhook
|--------------------------------------------------------------------------
|
| Meta verification aur incoming webhook dono public rahenge.
|
| GET  /api/whatsapp/webhook  -> Meta verification
| POST /api/whatsapp/webhook  -> Incoming messages/status updates
|
*/

Route::get('/whatsapp/webhook', [
    WhatsAppController::class,
    'verifyWebhook',
])->name('whatsapp.webhook.verify');

Route::post('/whatsapp/webhook', [
    WhatsAppController::class,
    'webhook',
])->name('whatsapp.webhook.receive');

/*
|--------------------------------------------------------------------------
| Dura Cabs App APIs V1
|--------------------------------------------------------------------------
*/

Route::prefix('v1/customer-support-location')->middleware(['auth:sanctum', 'throttle:20,1'])
        ->controller(\App\Http\Controllers\Api\V1\CustomerSupportLocationController::class)
        ->group(function (): void {
            Route::post('/', 'start');
            Route::put('/{session}', 'update')->whereUuid('session');
            Route::delete('/{session}', 'stop')->whereUuid('session');
        });

Route::get(
    '/self-drive/hero-vehicles',
    [SelfDriveController::class, 'heroVehicles']
);


Route::prefix('v1')->group(function () {
    // existing routes

    Route::get(
        'self-drive/hero-vehicles',
        [SelfDriveController::class, 'heroVehicles']
    );
Route::prefix('bike-rental')->group(function (): void {
    Route::get('/', [SelfDriveController::class, 'bikeIndex']);
    Route::post('/search', [SelfDriveController::class, 'bikeSearch']);
    Route::post('/check-availability', [SelfDriveController::class, 'bikeCheckAvailability']);

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('/booking', [SelfDriveController::class, 'bikeBooking']);
        Route::middleware('auth:sanctum')->get('/pending-booking', [SelfDriveController::class, 'bikePendingBooking']);

        Route::middleware('auth:sanctum')->get('/booking/{bookingId}', [SelfDriveController::class, 'bookingDetails'])
            ->where('bookingId', '[A-Za-z0-9\-]+');

        Route::post('/booking/{bookingId}/cancel', [SelfDriveController::class, 'bikeCancelBooking'])
            ->where('bookingId', '[A-Za-z0-9\-]+');

        Route::post('/vendor-confirm', [SelfDriveController::class, 'vendorConfirm']);
        Route::post('/vendor-reject', [SelfDriveController::class, 'vendorReject']);
    });

    Route::get('/{id}', [SelfDriveController::class, 'bikeShow'])
        ->whereNumber('id');
});
    /*
    |--------------------------------------------------------------------------
    | Customer Journey Tracking
    |--------------------------------------------------------------------------
    */

    Route::prefix('customer-journey')->group(function (): void {
        Route::post('/search-performed', [
            CustomerJourneyController::class,
            'searchPerformed',
        ]);

        Route::post('/checkout-started', [
            CustomerJourneyController::class,
            'checkoutStarted',
        ]);

        Route::post('/payment-started', [
            CustomerJourneyController::class,
            'paymentStarted',
        ]);

        Route::post('/payment-succeeded', [
            CustomerJourneyController::class,
            'paymentSucceeded',
        ]);

        Route::post('/payment-failed', [
            CustomerJourneyController::class,
            'paymentFailed',
        ]);

        Route::post('/booking-completed', [
            CustomerJourneyController::class,
            'bookingCompleted',
        ]);

        Route::post('/booking-cancelled', [
            CustomerJourneyController::class,
            'bookingCancelled',
        ]);

        Route::get('/{identifier}', [
            CustomerJourneyController::class,
            'show',
        ])->where(
            'identifier',
            '[A-Za-z0-9\-]+'
        );
    });


    /*
    |--------------------------------------------------------------------------
    | Authentication
    |--------------------------------------------------------------------------
    */

    Route::post('/send-otp', [
        AuthController::class,
        'sendOtp',
    ]);

    Route::post('/verify-otp', [
        AuthController::class,
        'verifyOtp',
    ]);

    Route::post('/firebase-login', [
        AuthController::class,
        'firebaseLogin',
    ]);

    Route::post('/google-login', [
        AuthController::class,
        'googleLogin',
    ]);

    Route::post('/email-login', [
        AuthController::class,
        'emailLogin',
    ]);

    Route::post('/whatsapp-login', [
        AuthController::class,
        'whatsappLogin',
    ]);

    Route::post('/facebook-login', [
        AuthController::class,
        'facebookLogin',
    ]);

    Route::post('/apple-login', [
        AuthController::class,
        'appleLogin',
    ]);

    Route::post('/guest-login', [
        AuthController::class,
        'guestLogin',
    ]);
	Route::middleware('auth:sanctum')
    ->prefix('media')
    ->group(function (): void {
        Route::get(
            '/',
            [MediaController::class, 'index']
        );

        Route::post(
            '/',
            [MediaController::class, 'store']
        );

        Route::get(
            '/{media}',
            [MediaController::class, 'show']
        );

        Route::post(
            '/{media}/replace',
            [MediaController::class, 'replace']
        );

        Route::delete(
            '/{media}',
            [MediaController::class, 'destroy']
        );
    });
    /*
    |--------------------------------------------------------------------------
    | Ratings
    |--------------------------------------------------------------------------
    */

    Route::get('/ratings', [
        RatingController::class,
        'index',
    ]);

    Route::get('/my-ratings', [
        RatingController::class,
        'myRatings',
    ]);

    Route::post('/rating-store', [
        RatingController::class,
        'store',
    ]);

    Route::get('/rating-summary', [
        RatingController::class,
        'summary',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Home
    |--------------------------------------------------------------------------
    */

    Route::get('/app-config', [
        HomeController::class,
        'appConfig',
    ]);

    Route::get('/home', [
        HomeController::class,
        'home',
    ]);

    Route::get('/banners', [
        HomeController::class,
        'banners',
    ]);

    Route::get('/popular-routes', [
        HomeController::class,
        'popularRoutes',
    ]);

    Route::get('/recommended-trips', [
        HomeController::class,
        'recommendedTrips',
    ]);

    Route::get('/contact-details', [
        HomeController::class,
        'contact',
    ]);

    Route::get('/settings', [
        HomeController::class,
        'settings',
    ]);

    Route::get('/tour-packages', [
        HomeController::class,
        'tourPackages',
    ]);

    Route::get('/ai-home-feed', [
        HomeController::class,
        'aiHomeFeed',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Master Data
    |--------------------------------------------------------------------------
    */

    Route::get('/cities', [
        MasterController::class,
        'cities',
    ]);

    Route::get('/vehicle-categories', [
        MasterController::class,
        'vehicleCategories',
    ]);

    Route::get('/offers', [
        MasterController::class,
        'offers',
    ]);

    Route::get('/pages', [
        MasterController::class,
        'pages',
    ]);

    Route::get('/coupons-master', [
        MasterController::class,
        'coupons',
    ]);

    Route::get('/service-types', [
        MasterController::class,
        'serviceTypes',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Taxi / With Driver
    |--------------------------------------------------------------------------
    */

    Route::get('/taxi/home', [
        TaxiController::class,
        'home',
    ]);

    Route::get('/taxi/categories', [
        TaxiController::class,
        'categories',
    ]);

    Route::get('/taxi/popular-destinations', [
        TaxiController::class,
        'popularDestinations',
    ]);

    Route::get('/taxi/airport-routes', [
        TaxiController::class,
        'airportRoutes',
    ]);

    Route::get('/one-way-routes', [
        TaxiController::class,
        'routes',
    ]);

    Route::get('/one-way-route-search', [
        TaxiController::class,
        'search',
    ]);

    Route::post('/taxi/fare-estimate', [
        TaxiController::class,
        'fareEstimate',
    ]);

    Route::post('/round-trip-estimate', [
        TaxiController::class,
        'roundTripFareEstimate',
    ]);

    Route::post('/taxi/round-trip-fare-estimate', [
        TaxiController::class,
        'roundTripFareEstimate',
    ]);

    Route::post('/taxi/round-trip-multicity', [
        TaxiController::class,
        'roundTripMultiCityEstimate',
    ]);

    Route::post('/taxi/local-fare-estimate', [
        TaxiController::class,
        'localFareEstimate',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Self Drive / Without Driver
    |--------------------------------------------------------------------------
    */

    Route::prefix('self-drive')->group(function () {

        /*
        |----------------------------------------------------------------------
        | Public vehicle search
        |----------------------------------------------------------------------
        */

        Route::get('/', [
            SelfDriveController::class,
            'index',
        ]);

        Route::post('/search', [
            SelfDriveController::class,
            'search',
        ]);

        Route::post('/check-availability', [
            SelfDriveController::class,
            'checkAvailability',
        ]);


        /*
        |----------------------------------------------------------------------
        | Customer profile auto-fill
        |----------------------------------------------------------------------
        */

        Route::get('/customer-profile', [
            SelfDriveController::class,
            'customerProfile',
        ])->middleware('auth:sanctum');

        Route::post('/customer-profile-update', [
            SelfDriveController::class,
            'updateCustomerProfile',
        ])->middleware('auth:sanctum');

        Route::get('/customer-document/{type}', [
            SelfDriveController::class,
            'customerDocument',
        ])->middleware('auth:sanctum')
            ->where('type', 'aadhaar_front|aadhaar_back|driving_licence_front|driving_licence_back');

        // Links are issued only by the authenticated booking-owner API.
        Route::get('/booking/{bookingId}/rental-document/{type}', [
            \App\Http\Controllers\InvoiceController::class,
            'sharedSelfDriveDocument',
        ])->middleware('signed')
            ->whereNumber('bookingId')
            ->where('type', 'invoice|agreement')
            ->name('self-drive.customer-rental-document');

        /*
        |----------------------------------------------------------------------
        | Booking creation and customer status
        |----------------------------------------------------------------------
        */

        Route::post('/booking', [
            SelfDriveController::class,
            'booking',
        ])->middleware('auth:sanctum');

        Route::middleware('auth:sanctum')->get('/pending-booking', [
            SelfDriveController::class,
            'pendingBooking',
        ]);

        Route::middleware('auth:sanctum')->post('/booking-status', [
            SelfDriveController::class,
            'bookingStatus',
        ]);

        /*
        |----------------------------------------------------------------------
        | Vendor confirmation
        |----------------------------------------------------------------------
        */

        Route::post('/vendor-confirm', [
            SelfDriveController::class,
            'vendorConfirm',
        ]);

        Route::post('/vendor-reject', [
            SelfDriveController::class,
            'vendorReject',
        ]);

        /*
        |----------------------------------------------------------------------
        | Customer document verification
        |----------------------------------------------------------------------
        */

        Route::middleware('auth:sanctum')->post('/aadhaar-upload', [
            SelfDriveController::class,
            'uploadAadhaar',
        ]);

        Route::middleware('auth:sanctum')->post('/driving-licence-upload', [
            SelfDriveController::class,
            'uploadDrivingLicence',
        ]);

        Route::post('/documents-verify', [
            SelfDriveController::class,
            'verifyDocuments',
        ]);

        /*
        |----------------------------------------------------------------------
        | Pickup OTP and secure document unlock
        |----------------------------------------------------------------------
        */

        Route::post('/pickup-otp-generate', [
            SelfDriveController::class,
            'generatePickupOtp',
        ]);

        Route::post('/pickup-otp-verify', [
            SelfDriveController::class,
            'verifyPickupOtp',
        ]);

        /*
        |----------------------------------------------------------------------
        | Pickup inspection
        |----------------------------------------------------------------------
        */

        Route::post('/pickup-upload', [
            SelfDriveController::class,
            'pickupUpload',
        ])->middleware('auth:sanctum');

        /*
        |----------------------------------------------------------------------
        | Customer live location during running Self Drive trip
        |----------------------------------------------------------------------
        */

        Route::middleware('auth:sanctum')->group(function (): void {
            Route::post('/booking/{bookingId}/live-location', [
                SelfDriveController::class,
                'updateCustomerLiveLocation',
            ])->where('bookingId', '[A-Za-z0-9\-]+');

            Route::post('/booking/{bookingId}/live-location/stop', [
                SelfDriveController::class,
                'stopCustomerLiveLocation',
            ])->where('bookingId', '[A-Za-z0-9\-]+');

            Route::get('/booking/{bookingId}/document/{type}', [
                SelfDriveController::class,
                'vehicleDocument',
            ])
                ->where('bookingId', '[A-Za-z0-9\-]+')
                ->where('type', 'rc|insurance|puc|pollution|aadhaar_front|aadhaar_back|driving_licence_front|driving_licence_back');
        });

        /*
        |----------------------------------------------------------------------
        | End booking OTP
        |----------------------------------------------------------------------
        */

        Route::post('/end-otp-generate', [
            SelfDriveController::class,
            'generateEndOtp',
        ]);

        Route::post('/end-otp-verify', [
            SelfDriveController::class,
            'verifyEndOtp',
        ]);

        /*
        |----------------------------------------------------------------------
        | Return inspection
        |----------------------------------------------------------------------
        */

        Route::post('/drop-upload', [
            SelfDriveController::class,
            'dropUpload',
        ]);

        Route::post('/km-calculate', [
            SelfDriveController::class,
            'kmCalculate',
        ]);

        Route::post('/damage-detect', [
            SelfDriveController::class,
            'damageDetect',
        ]);

        /*
        |----------------------------------------------------------------------
        | Final bill and settlement
        |----------------------------------------------------------------------
        */

        Route::get('/final-bill/{bookingId}', [
            \App\Http\Controllers\Api\V1\SelfDriveReturnBillController::class,
            'show',
        ])->where('bookingId', '[A-Za-z0-9\-]+')->middleware('auth:sanctum');

        Route::get('/refund-status/{bookingId}', [
            SelfDriveController::class,
            'refundStatus',
        ])->where('bookingId', '[A-Za-z0-9\-]+');

        /*
        |----------------------------------------------------------------------
        | Self Drive Customer / Vendor Chat and Recorded Calls
        |----------------------------------------------------------------------
        */

        Route::middleware('auth:sanctum')->group(function (): void {
            Route::get('/booking/{booking}/chat', [
                \App\Http\Controllers\Api\V1\SelfDriveBookingChatController::class,
                'index',
            ])->whereNumber('booking');

            Route::post('/booking/{booking}/chat', [
                \App\Http\Controllers\Api\V1\SelfDriveBookingChatController::class,
                'store',
            ])->whereNumber('booking');

            Route::post('/booking/{booking}/call', [
                \App\Http\Controllers\Api\V1\SelfDriveBookingChatController::class,
                'call',
            ])->whereNumber('booking');

            Route::get('/calls/incoming', [
                \App\Http\Controllers\Api\V1\SelfDriveBookingChatController::class,
                'incoming',
            ]);
        });

        /*
        |----------------------------------------------------------------------
        | Self drive booking details
        |----------------------------------------------------------------------
        */

        Route::middleware('auth:sanctum')->get('/booking/{bookingId}', [
            SelfDriveController::class,
            'bookingDetails',
        ])->where('bookingId', '[A-Za-z0-9\-]+');

        /*
        |----------------------------------------------------------------------
        | Vehicle detail
        |--------------------------------------------------------------------------
        |
        | Dynamic route hamesha sab static routes ke baad honi chahiye.
        |
        */

        Route::get('/{id}', [
            SelfDriveController::class,
            'show',
        ])->whereNumber('id');
    });

    /*
    |--------------------------------------------------------------------------
    | General Booking
    |--------------------------------------------------------------------------
    */

    Route::middleware('auth:sanctum')->post('/booking', [
    BookingController::class,
    'store',
]);

    Route::middleware('auth:sanctum')->get('/my-bookings', [
        BookingController::class,
        'index',
    ]);

    Route::middleware('auth:sanctum')->get('/booking/{booking_id}', [
        BookingController::class,
        'show',
    ]);

    Route::middleware('auth:sanctum')->post('/booking-cancel', [
        BookingController::class,
        'cancel',
    ]);

    Route::middleware('auth:sanctum')->post('/booking/reschedule', [
        BookingController::class,
        'reschedule',
    ]);

    Route::middleware('auth:sanctum')->post('/booking/confirm', [
        BookingController::class,
        'confirm',
    ]);

    Route::middleware('auth:sanctum')->post('/booking/driver-details', [
        BookingController::class,
        'driverDetails',
    ]);

    Route::get('/coupons', [
        BookingController::class,
        'coupons',
    ]);

    Route::post('/apply-coupon', [
        BookingController::class,
        'applyCoupon',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Authenticated Customer APIs
    |--------------------------------------------------------------------------
    */

    Route::middleware('auth:sanctum')->group(function () {
		
		
		
		/*
|--------------------------------------------------------------------------
| Customer Live Location
|--------------------------------------------------------------------------
*/

Route::post('/booking/{booking}/live-location', [
    BookingController::class,
    'updateLiveLocation',
])->where('booking', '[A-Za-z0-9\-]+');

Route::post('/booking/{booking}/live-location/stop', [
    BookingController::class,
    'stopLiveLocation',
])->where('booking', '[A-Za-z0-9\-]+');

        /*
        |----------------------------------------------------------------------
        | Profile
        |----------------------------------------------------------------------
        */

        Route::get('/profile', [
            ProfileController::class,
            'profile',
        ]);

        Route::post('/profile-update', [
            ProfileController::class,
            'update',
        ]);

        Route::get('/addresses', [
            ProfileController::class,
            'addresses',
        ]);

        Route::post('/address-save', [
            ProfileController::class,
            'saveAddress',
        ]);

        Route::post('/address-delete', [
            ProfileController::class,
            'deleteAddress',
        ]);

        Route::post('/device-token-save', [
            ProfileController::class,
            'saveDeviceToken',
        ]);

        /*
        |----------------------------------------------------------------------
        | Wallet
        |----------------------------------------------------------------------
        */

        Route::get('/wallet/balance', [
            WalletController::class,
            'balance',
        ]);

        Route::get('/wallet/history', [
            WalletController::class,
            'history',
        ]);

        Route::post('/wallet/add-money', [
            WalletController::class,
            'addMoney',
        ]);

        Route::post('/wallet/recharge/order', [
            WalletController::class,
            'createRechargeOrder',
        ]);

        Route::post('/wallet/recharge/verify', [
            WalletController::class,
            'verifyRechargePayment',
        ]);

        Route::post('/wallet/payment', [
            WalletController::class,
            'payment',
        ]);

        Route::post('/payment/wallet', [
            PaymentController::class,
            'walletPayment',
        ]);

        Route::post('/wallet/refund', [
            WalletController::class,
            'refund',
        ]);

        Route::post('/wallet/cashback', [
            WalletController::class,
            'cashback',
        ]);


        Route::post('/wallet/admin-recharge/send-otp', [
            WalletController::class,
            'sendAdminRechargeOtp',
        ]);

        Route::post('/wallet/admin-recharge/verify-otp', [
            WalletController::class,
            'verifyAdminRechargeOtp',
        ]);

        /*
        |----------------------------------------------------------------------
        | Logout and Account
        |----------------------------------------------------------------------
        */

        Route::post('/logout', [
            AuthController::class,
            'logout',
        ]);

        Route::post('/delete-account', [
            AuthController::class,
            'deleteAccount',
        ]);
    });

    /*
    |--------------------------------------------------------------------------
    | Inquiry
    |--------------------------------------------------------------------------
    */

  /*
    |--------------------------------------------------------------------------
    | notification
    |--------------------------------------------------------------------------
    */
	

	Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('/device-token-save', [
        NotificationController::class,
        'saveDeviceToken',
    ]);

    Route::post('/device-token-remove', [
        NotificationController::class,
        'removeDeviceToken',
    ]);
});	
    /*
    |--------------------------------------------------------------------------
    | Reviews
    |--------------------------------------------------------------------------
    */

    Route::get('/reviews', [
        ReviewController::class,
        'index',
    ]);

    Route::post('/review-store', [
        ReviewController::class,
        'store',
    ]);

    Route::get('/my-reviews', [
        ReviewController::class,
        'myReviews',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    */

    Route::get('/notifications', [
        NotificationController::class,
        'index',
    ]);

    Route::post('/notification-read', [
        NotificationController::class,
        'read',
    ]);

    Route::post('/notification-read-all', [
        NotificationController::class,
        'readAll',
    ]);

    Route::get('/notification-count', [
        NotificationController::class,
        'count',
    ]);

    Route::post('/send-notification', [
        NotificationController::class,
        'send',
    ]);

	
	    /*
    |--------------------------------------------------------------------------
    | WhatsApp Cloud API
    |--------------------------------------------------------------------------
    |
    | Internal sending endpoints.
    | In production, sending and testing routes should be protected by
    | authentication or admin middleware.
    |
    */

    Route::prefix('whatsapp')->group(function (): void {

        /*
        |--------------------------------------------------------------------------
        | Normal text message
        |--------------------------------------------------------------------------
        */

        Route::post('/send-message', [
            WhatsAppController::class,
            'sendMessage',
        ])->name('api.v1.whatsapp.send-message');

        /*
        |--------------------------------------------------------------------------
        | Booking messages
        |--------------------------------------------------------------------------
        */

        Route::post('/booking-confirmation', [
            WhatsAppController::class,
            'bookingConfirmation',
        ])->name('api.v1.whatsapp.booking-confirmation');

        Route::post('/booking-cancellation', [
            WhatsAppController::class,
            'bookingCancellation',
        ])->name('api.v1.whatsapp.booking-cancellation');

        /*
        |--------------------------------------------------------------------------
        | Driver and vehicle details
        |--------------------------------------------------------------------------
        */

        Route::post('/driver-details', [
            WhatsAppController::class,
            'driverDetails',
        ])->name('api.v1.whatsapp.driver-details');

        Route::post('/car-details', [
            WhatsAppController::class,
            'carDetails',
        ])->name('api.v1.whatsapp.car-details');

        /*
        |--------------------------------------------------------------------------
        | Payment messages
        |--------------------------------------------------------------------------
        */

        Route::post('/payment-reminder', [
            WhatsAppController::class,
            'paymentReminder',
        ])->name('api.v1.whatsapp.payment-reminder');

        /*
        |--------------------------------------------------------------------------
        | Offer and marketing messages
        |--------------------------------------------------------------------------
        */

        Route::post('/offer-message', [
            WhatsAppController::class,
            'offerMessage',
        ])->name('api.v1.whatsapp.offer-message');

        /*
        |--------------------------------------------------------------------------
        | Approved Meta template message
        |--------------------------------------------------------------------------
        */

        Route::post('/template-message', [
            WhatsAppController::class,
            'templateMessage',
        ])->name('api.v1.whatsapp.template-message');

        /*
        |--------------------------------------------------------------------------
        | Meta connection test
        |--------------------------------------------------------------------------
        */

        Route::get('/test-connection', [
            WhatsAppController::class,
            'testConnection',
        ])->name('api.v1.whatsapp.test-connection');
    });
    /*
    |--------------------------------------------------------------------------
    | Email
    |--------------------------------------------------------------------------
    */

    Route::post('/email/booking-confirmation', [
        EmailController::class,
        'bookingConfirmation',
    ]);

    Route::post('/email/invoice', [
        EmailController::class,
        'invoice',
    ]);

    Route::post('/email/payment-receipt', [
        EmailController::class,
        'paymentReceipt',
    ]);

    Route::post('/email/cancellation', [
        EmailController::class,
        'cancellation',
    ]);

    Route::post('/email/offer-newsletter', [
        EmailController::class,
        'offerNewsletter',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Maps
    |--------------------------------------------------------------------------
    */

    Route::get('/maps/place-autocomplete', [
        MapsController::class,
        'placeAutocomplete',
    ]);

    Route::get('/maps/place-details', [
        MapsController::class,
        'placeDetails',
    ]);

    Route::post('/maps/distance', [
        MapsController::class,
        'distance',
    ]);

    Route::post('/maps/route', [
        MapsController::class,
        'route',
    ]);

    Route::get('/maps/geocode', [
        MapsController::class,
        'geocode',
    ]);

    Route::get('/maps/reverse-geocode', [
        MapsController::class,
        'reverseGeocode',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Payment
    |--------------------------------------------------------------------------
    */

    Route::post('/payment/razorpay-order', [
        PaymentController::class,
        'razorpayOrder',
    ])->middleware('auth:sanctum');

    Route::post('/payment/verify', [
        PaymentController::class,
        'verify',
    ])->middleware('auth:sanctum');

    Route::post('/payment/status', [
        PaymentController::class,
        'status',
    ])->middleware('auth:sanctum');

    Route::post('/payment/refund', [
        PaymentController::class,
        'refund',
    ]);

    Route::match(
        ['get', 'post'],
        '/payment/webhook',
        [PaymentController::class, 'webhook']
    );

    Route::get('/payment/history', [
        PaymentController::class,
        'history',
    ]);

    /*
    |--------------------------------------------------------------------------
    | AI
    |--------------------------------------------------------------------------
    */

    Route::post('/ai/chat', [
        AiController::class,
        'chat',
    ]);

    Route::post('/ai/tour-itinerary', [AiController::class, 'tourItinerary'])->middleware('throttle:3,1');

    Route::post('/ai/trip-planner', [
        AiController::class,
        'tripPlanner',
    ]);

    Route::post('/ai/image-generate', [
        AiController::class,
        'imageGenerate',
    ]);

    Route::post('/ai/recommendation', [
        AiController::class,
        'recommendation',
    ]);

    Route::post('/ai/search', [
        AiController::class,
        'search',
    ]);

    Route::post('/ai/self-drive-damage-detection', [
        AiController::class,
        'selfDriveDamageDetection',
    ]);

    Route::post('/ai/banner-suggestion', [
        AiController::class,
        'bannerSuggestion',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Upload
    |--------------------------------------------------------------------------
    */

    Route::post('/upload/image', [
        UploadController::class,
        'uploadImage',
    ]);

    Route::post('/upload/multiple-images', [
        UploadController::class,
        'uploadMultipleImages',
    ]);

    Route::post('/upload/video', [
        UploadController::class,
        'uploadVideo',
    ]);

    Route::post('/upload/document', [
        UploadController::class,
        'uploadDocument',
    ]);

    Route::post('/upload/delete', [
        UploadController::class,
        'delete',
    ]);

    Route::post('/upload/replace', [
        UploadController::class,
        'replace',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Admin App
    |--------------------------------------------------------------------------
    */

    Route::middleware('auth:sanctum')
        ->prefix('admin')
        ->group(function (): void {
        Route::get('/dashboard', [
            AdminApiController::class,
            'dashboard',
        ]);

        Route::get('/customers', [
            AdminApiController::class,
            'customers',
        ]);

        Route::get('/bookings', [
            AdminApiController::class,
            'bookings',
        ]);

        Route::get('/inquiries', [
            AdminApiController::class,
            'inquiries',
        ]);

        Route::post('/banner/save', [
            AdminApiController::class,
            'saveBanner',
        ]);

        Route::post('/banner/delete', [
            AdminApiController::class,
            'deleteBanner',
        ]);

        Route::post('/offer/save', [
            AdminApiController::class,
            'saveOffer',
        ]);

        Route::post('/offer/delete', [
            AdminApiController::class,
            'deleteOffer',
        ]);

        Route::post('/car-image/save', [
            AdminApiController::class,
            'saveCarImage',
        ]);

        Route::post('/route-image/save', [
            AdminApiController::class,
            'saveRouteImage',
        ]);

        Route::post('/tour-image/save', [
            AdminApiController::class,
            'saveTourImage',
        ]);

        Route::post('/ai-image/approve', [
            AdminApiController::class,
            'approveAiImage',
        ]);

        Route::post('/ai-image/delete', [
            AdminApiController::class,
            'deleteAiImage',
        ]);

        Route::post('/ai-image/replace', [
            AdminApiController::class,
            'replaceAiImage',
        ]);

        Route::post('/notification/send', [
            AdminApiController::class,
            'sendNotification',
        ]);
    });
});

/* DuraCabs Partner app: separate from customer authentication. */
Route::get('live-bookings/confirm/{token}', [\App\Http\Controllers\Api\V1\LiveBookingsController::class, 'requesterConfirm'])->where('token', '[A-Fa-f0-9]{48}')->middleware('throttle:10,1');
Route::get('live-bookings/whatsapp/webhook', [\App\Http\Controllers\Api\V1\LiveBookingWebhookController::class, 'verify'])->middleware('throttle:30,1');
Route::post('live-bookings/whatsapp/webhook', [\App\Http\Controllers\Api\V1\LiveBookingWebhookController::class, 'receive'])->middleware('throttle:120,1');
Route::post('v1/partner/marketplace/whatsapp-group-outbox/pull', [\App\Http\Controllers\Api\V1\PartnerMarketplaceWhatsAppOutboxController::class, 'pull'])->middleware('App\Http\Middleware\PartnerEndpointThrottle:30,1');
Route::post('v1/partner/marketplace/whatsapp-group-outbox/acknowledge', [\App\Http\Controllers\Api\V1\PartnerMarketplaceWhatsAppOutboxController::class, 'acknowledge'])->middleware('App\Http\Middleware\PartnerEndpointThrottle:60,1');

Route::prefix('v1/partner')->group(function (): void {
    Route::post('/send-otp', [\App\Http\Controllers\Api\V1\PartnerController::class, 'sendOtp'])
        ->middleware('App\Http\Middleware\PartnerEndpointThrottle:5,1');
    Route::post('/verify-otp', [\App\Http\Controllers\Api\V1\PartnerController::class, 'verifyOtp'])
        ->middleware('App\Http\Middleware\PartnerEndpointThrottle:15,1');
    Route::get('/marketplace/fleet-submissions/{submission}/photo', [\App\Http\Controllers\Api\V1\PartnerMarketplaceFleetController::class, 'photo'])->whereNumber('submission')->middleware(['signed', 'App\Http\Middleware\PartnerEndpointThrottle:120,1'])->name('partner.market.fleet-photo');
    Route::get('/marketplace/payments/{payment}/checkout', [\App\Http\Controllers\Api\V1\PartnerMarketplacePaymentController::class, 'checkout'])
        ->whereNumber('payment')->middleware(['signed', 'App\Http\Middleware\PartnerEndpointThrottle:20,1'])->name('partner.market.checkout');
    Route::post('/marketplace/payments/{payment}/checkout-complete', [\App\Http\Controllers\Api\V1\PartnerMarketplacePaymentController::class, 'completeCheckout'])
        ->whereNumber('payment')->middleware(['signed', 'App\Http\Middleware\PartnerEndpointThrottle:20,1'])->name('partner.market.checkout.complete');
    Route::middleware(['auth:sanctum', 'App\Http\Middleware\PartnerEndpointThrottle:60,1'])->group(function (): void {
        Route::get('/marketplace/free-cabs', [\App\Http\Controllers\Api\V1\PartnerFreeCabDutyController::class, 'index']);
        Route::post('/marketplace/free-cabs/duty-received', [\App\Http\Controllers\Api\V1\PartnerFreeCabDutyController::class, 'store'])->middleware('App\Http\Middleware\PartnerEndpointThrottle:10,1');
        Route::get('/live-bookings', [\App\Http\Controllers\Api\V1\LiveBookingsController::class, 'index']);
        Route::get('/live-bookings/{booking}/contact', [\App\Http\Controllers\Api\V1\LiveBookingsController::class, 'contact'])->whereNumber('booking');
        Route::post('/live-bookings/{booking}/interest', [\App\Http\Controllers\Api\V1\LiveBookingsController::class, 'interest'])->whereNumber('booking')->middleware('App\Http\Middleware\PartnerEndpointThrottle:20,1');
        Route::post('/live-bookings/{booking}/duty-received', [\App\Http\Controllers\Api\V1\LiveBookingsController::class, 'dutyReceived'])->whereNumber('booking')->middleware('App\Http\Middleware\PartnerEndpointThrottle:5,1');
        Route::get('/marketplace/alert-settings', [\App\Http\Controllers\Api\V1\PartnerMarketplacePresenceController::class, 'show']);
        Route::post('/marketplace/alert-settings', [\App\Http\Controllers\Api\V1\PartnerMarketplacePresenceController::class, 'save']);
        Route::post('/marketplace/location/stop', [\App\Http\Controllers\Api\V1\PartnerMarketplacePresenceController::class, 'stopLocation']);
        Route::post('/marketplace/location', [\App\Http\Controllers\Api\V1\PartnerMarketplacePresenceController::class, 'location']);
        Route::post('/marketplace/devices', [\App\Http\Controllers\Api\V1\PartnerMarketplacePresenceController::class, 'device']);
        Route::post('/marketplace/devices/remove', [\App\Http\Controllers\Api\V1\PartnerMarketplacePresenceController::class, 'removeDevice']);
        Route::get('/marketplace/alerts', [\App\Http\Controllers\Api\V1\PartnerMarketplacePresenceController::class, 'alerts']);
        Route::post('/marketplace/alerts/{alert}/read', [\App\Http\Controllers\Api\V1\PartnerMarketplacePresenceController::class, 'read'])->whereNumber('alert');
        Route::get('/marketplace/bank-account', [\App\Http\Controllers\Api\V1\PartnerMarketplaceBankController::class, 'show']);
        Route::post('/marketplace/bank-account', [\App\Http\Controllers\Api\V1\PartnerMarketplaceBankController::class, 'save'])->middleware('App\Http\Middleware\PartnerEndpointThrottle:10,1');
        Route::get('/marketplace/{post}/fleet-options', [\App\Http\Controllers\Api\V1\PartnerMarketplaceFleetController::class, 'options'])->whereNumber('post');
        Route::post('/marketplace/{post}/fleet-details', [\App\Http\Controllers\Api\V1\PartnerMarketplaceFleetController::class, 'send'])->whereNumber('post')->middleware('App\Http\Middleware\PartnerEndpointThrottle:10,1');
        Route::get('/marketplace/{post}/reservation', [\App\Http\Controllers\Api\V1\PartnerMarketplacePaymentController::class, 'reservation'])->whereNumber('post');
        Route::post('/marketplace/{post}/assignment-request', [\App\Http\Controllers\Api\V1\PartnerMarketplacePaymentController::class, 'assignmentRequest'])->whereNumber('post')->middleware('App\Http\Middleware\PartnerEndpointThrottle:10,1');
        Route::post('/marketplace/{post}/claim', [\App\Http\Controllers\Api\V1\PartnerMarketplacePaymentController::class, 'claim'])->whereNumber('post')->middleware('App\Http\Middleware\PartnerEndpointThrottle:10,1');
        Route::get('/marketplace/places', [\App\Http\Controllers\Api\V1\PartnerMarketplaceController::class, 'places'])->middleware('App\Http\Middleware\PartnerEndpointThrottle:60,1');
        Route::get('/marketplace/price-estimate', [\App\Http\Controllers\Api\V1\PartnerMarketplaceController::class, 'priceEstimate'])->middleware('App\Http\Middleware\PartnerEndpointThrottle:60,1');
        Route::post('/marketplace/{post}/edit', [\App\Http\Controllers\Api\V1\PartnerMarketplaceController::class, 'edit'])->whereNumber('post')->middleware('App\Http\Middleware\PartnerEndpointThrottle:10,1');
        Route::get('/marketplace/bookings', [\App\Http\Controllers\Api\V1\PartnerMarketplaceWorkspaceController::class, 'bookings']);
        Route::get('/marketplace/inbox', [\App\Http\Controllers\Api\V1\PartnerMarketplaceWorkspaceController::class, 'inbox']);
        Route::get('/marketplace/{post}', [\App\Http\Controllers\Api\V1\PartnerMarketplaceWorkspaceController::class, 'details'])->whereNumber('post');
        Route::post('/marketplace/{post}/read', [\App\Http\Controllers\Api\V1\PartnerMarketplaceWorkspaceController::class, 'readMessages'])->whereNumber('post');
        Route::post('/marketplace/payments/{payment}/checkout-link', [\App\Http\Controllers\Api\V1\PartnerMarketplacePaymentController::class, 'checkoutLink'])->whereNumber('payment')->middleware('App\Http\Middleware\PartnerEndpointThrottle:5,1');

        Route::get('/bookings/{booking}/pickup', [\App\Http\Controllers\Api\V1\PartnerPickupController::class, 'show'])->whereNumber('booking');
        Route::post('/bookings/{booking}/pickup/complete', [\App\Http\Controllers\Api\V1\PartnerPickupController::class, 'complete'])->whereNumber('booking')->middleware('App\Http\Middleware\PartnerEndpointThrottle:5,1');
        Route::get('/bookings/{booking}/return', [\App\Http\Controllers\Api\V1\PartnerReturnController::class, 'show'])->whereNumber('booking');
        Route::post('/bookings/{booking}/return/draft', [\App\Http\Controllers\Api\V1\PartnerReturnController::class, 'draft'])->whereNumber('booking');
        Route::post('/bookings/{booking}/return/photo', [\App\Http\Controllers\Api\V1\PartnerReturnController::class, 'photo'])->whereNumber('booking');
        Route::get('/bookings/{booking}/return/photo/{slot}', [\App\Http\Controllers\Api\V1\PartnerReturnController::class, 'photoView'])->whereNumber('booking');
        Route::post('/bookings/{booking}/return/otp', [\App\Http\Controllers\Api\V1\PartnerReturnController::class, 'otp'])->whereNumber('booking')->middleware('App\Http\Middleware\PartnerEndpointThrottle:3,1');
        Route::post('/bookings/{booking}/return/verify', [\App\Http\Controllers\Api\V1\PartnerReturnController::class, 'verify'])->whereNumber('booking')->middleware('App\Http\Middleware\PartnerEndpointThrottle:3,1');
        Route::post('/bookings/{booking}/return/preview', [\App\Http\Controllers\Api\V1\PartnerReturnController::class, 'preview'])->whereNumber('booking');
        Route::post('/bookings/{booking}/return/complete', [\App\Http\Controllers\Api\V1\PartnerReturnController::class, 'complete'])->whereNumber('booking');
        Route::post('/bookings/{booking}/return/admin-request', [\App\Http\Controllers\Api\V1\PartnerReturnController::class, 'adminRequest'])->whereNumber('booking');
        Route::post('/marketplace/{post}/quotes/{quote}/select', [\App\Http\Controllers\Api\V1\PartnerMarketplacePaymentController::class, 'selectQuote'])->whereNumber('post')->whereNumber('quote')->middleware('App\Http\Middleware\PartnerEndpointThrottle:10,1');
        Route::post('/marketplace/payments/{payment}/order', [\App\Http\Controllers\Api\V1\PartnerMarketplacePaymentController::class, 'createOrder'])->whereNumber('payment')->middleware('App\Http\Middleware\PartnerEndpointThrottle:5,1');
        Route::post('/marketplace/payments/{payment}/verify', [\App\Http\Controllers\Api\V1\PartnerMarketplacePaymentController::class, 'verify'])->whereNumber('payment')->middleware('App\Http\Middleware\PartnerEndpointThrottle:10,1');
        // Phase 4: marketplace lifecycle and refund routes (authenticated vendors).
        Route::get('/marketplace/payments/{payment}', [\App\Http\Controllers\Api\V1\PartnerMarketplaceLifecycleController::class, 'show'])->whereNumber('payment');
        Route::post('/marketplace/payments/{payment}/end', [\App\Http\Controllers\Api\V1\PartnerMarketplaceLifecycleController::class, 'end'])->whereNumber('payment');
        Route::post('/marketplace/payments/{payment}/confirm-completion', [\App\Http\Controllers\Api\V1\PartnerMarketplaceLifecycleController::class, 'confirmCompletion'])->whereNumber('payment');
        Route::post('/marketplace/payments/{payment}/cancel', [\App\Http\Controllers\Api\V1\PartnerMarketplaceLifecycleController::class, 'cancel'])->whereNumber('payment')->middleware('App\Http\Middleware\PartnerEndpointThrottle:5,1');
        Route::post('/marketplace/payments/{payment}/retry-refund', [\App\Http\Controllers\Api\V1\PartnerMarketplaceLifecycleController::class, 'retryRefund'])->whereNumber('payment')->middleware('App\Http\Middleware\PartnerEndpointThrottle:3,1');
        Route::get('/marketplace', [\App\Http\Controllers\Api\V1\PartnerMarketplaceController::class, 'index']);
        Route::post('/marketplace', [\App\Http\Controllers\Api\V1\PartnerMarketplaceController::class, 'store'])->middleware('App\Http\Middleware\PartnerEndpointThrottle:10,1');
        Route::post('/marketplace/{post}/quotes', [\App\Http\Controllers\Api\V1\PartnerMarketplaceController::class, 'quote'])->whereNumber('post')->middleware('App\Http\Middleware\PartnerEndpointThrottle:10,1');
        Route::post('/marketplace/{post}/close', [\App\Http\Controllers\Api\V1\PartnerMarketplaceController::class, 'close'])->whereNumber('post');
        Route::get('/marketplace/{post}/messages', [\App\Http\Controllers\Api\V1\PartnerMarketplaceController::class, 'messages'])->whereNumber('post');
        Route::post('/marketplace/{post}/messages', [\App\Http\Controllers\Api\V1\PartnerMarketplaceController::class, 'sendMessage'])->whereNumber('post')->middleware('App\Http\Middleware\PartnerEndpointThrottle:30,1');
        Route::get('/me', [\App\Http\Controllers\Api\V1\PartnerController::class, 'me']);
        Route::get('/dashboard', [\App\Http\Controllers\Api\V1\PartnerController::class, 'dashboard']);
        Route::get('/bookings', [\App\Http\Controllers\Api\V1\PartnerController::class, 'bookings']);
        Route::post('/bookings/{booking}/accept', [\App\Http\Controllers\Api\V1\PartnerController::class, 'acceptBooking'])->whereNumber('booking')->middleware('App\Http\Middleware\PartnerEndpointThrottle:15,1');
        Route::get('/vehicle-categories', [\App\Http\Controllers\Api\V1\PartnerController::class, 'vehicleCategories']);
        Route::post('/vehicles/{vehicle}/details', [\App\Http\Controllers\Api\V1\PartnerController::class, 'updateVehicle'])->whereNumber('vehicle');
        Route::post('/drivers/{driver}/details', [\App\Http\Controllers\Api\V1\PartnerDispatchController::class, 'updateDriver'])->whereNumber('driver');
        Route::post('/bookings/{booking}/driver-notification', [\App\Http\Controllers\Api\V1\PartnerDispatchController::class, 'retryNotification'])->whereNumber('booking')->middleware('App\Http\Middleware\PartnerEndpointThrottle:3,1');
        Route::get('/drivers', [\App\Http\Controllers\Api\V1\PartnerDispatchController::class, 'drivers']);
        Route::post('/drivers', [\App\Http\Controllers\Api\V1\PartnerDispatchController::class, 'createDriver'])->middleware('App\Http\Middleware\PartnerEndpointThrottle:15,1');
        Route::post('/drivers/{driver}/remove', [\App\Http\Controllers\Api\V1\PartnerDispatchController::class, 'removeDriver'])->whereNumber('driver');
        Route::get('/bookings/{booking}/assignment', [\App\Http\Controllers\Api\V1\PartnerDispatchController::class, 'assignment'])->whereNumber('booking');
        Route::get('/bookings/{booking}/assignment-options', [\App\Http\Controllers\Api\V1\PartnerDispatchController::class, 'options'])->whereNumber('booking');
        Route::post('/bookings/{booking}/assignment', [\App\Http\Controllers\Api\V1\PartnerDispatchController::class, 'assign'])->whereNumber('booking')->middleware('App\Http\Middleware\PartnerEndpointThrottle:30,1');
        Route::post('/vehicles', [\App\Http\Controllers\Api\V1\PartnerController::class, 'createVehicle'])->middleware('App\Http\Middleware\PartnerEndpointThrottle:15,1');
        Route::post('/vehicles/{vehicle}/remove', [\App\Http\Controllers\Api\V1\PartnerController::class, 'removeVehicle'])->whereNumber('vehicle');
        Route::get('/kyc', [\App\Http\Controllers\Api\V1\PartnerKycController::class, 'index']);
        Route::post('/kyc/{type}', [\App\Http\Controllers\Api\V1\PartnerKycController::class, 'upload'])->where('type', 'aadhaar|pan')->middleware('App\Http\Middleware\PartnerEndpointThrottle:15,1');
        Route::get('/kyc/{type}/download', [\App\Http\Controllers\Api\V1\PartnerKycController::class, 'download'])->where('type', 'aadhaar|pan');
        Route::get('/vehicles', [\App\Http\Controllers\Api\V1\PartnerController::class, 'vehicles']);
        Route::get('/earnings', [\App\Http\Controllers\Api\V1\PartnerController::class, 'earnings']);
        Route::get('/document-reminders', [\App\Http\Controllers\Api\V1\PartnerController::class, 'documentReminders']);
        Route::post('/vehicles/{vehicle}/pricing', [\App\Http\Controllers\Api\V1\PartnerController::class, 'updateVehiclePricing'])->whereNumber('vehicle')->middleware('App\Http\Middleware\PartnerEndpointThrottle:30,1');
        Route::get('/vehicles/{vehicle}/assets', [\App\Http\Controllers\Api\V1\PartnerController::class, 'vehicleAssets'])->whereNumber('vehicle');
        Route::post('/vehicles/{vehicle}/assets', [\App\Http\Controllers\Api\V1\PartnerController::class, 'uploadVehicleAsset'])->whereNumber('vehicle')->middleware('App\Http\Middleware\PartnerEndpointThrottle:30,1');
        Route::post('/vehicles/{vehicle}/documents', [\App\Http\Controllers\Api\V1\PartnerController::class, 'updateVehicleDocuments'])->whereNumber('vehicle')->middleware('App\Http\Middleware\PartnerEndpointThrottle:30,1');
        Route::get('/vehicles/{vehicle}/assets/{slot}/download', [\App\Http\Controllers\Api\V1\PartnerController::class, 'downloadVehicleAsset'])->whereNumber('vehicle');
        Route::post('/logout', [\App\Http\Controllers\Api\V1\PartnerController::class, 'logout']);
    });
});

// Filament image/document previews require its authenticated web session.
Route::get('/v1/partner/admin-media/{media}', [\App\Http\Controllers\Api\V1\PartnerController::class, 'adminVehicleDocument'])
    ->whereNumber('media')->middleware(['web', 'auth:web']);

// Private KYC review uses the existing admin session and CSRF protection.
Route::middleware(['web', 'auth:web'])->prefix('v1/partner/admin-kyc')->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\V1\PartnerKycController::class, 'adminIndex']);
    Route::get('/{profile}', [\App\Http\Controllers\Api\V1\PartnerKycController::class, 'adminShow'])->whereNumber('profile');
    Route::get('/{profile}/{type}/download', [\App\Http\Controllers\Api\V1\PartnerKycController::class, 'adminDownload'])->whereNumber('profile')->where('type', 'aadhaar|pan');
    Route::post('/{profile}/{type}/review', [\App\Http\Controllers\Api\V1\PartnerKycController::class, 'adminReview'])->whereNumber('profile')->where('type', 'aadhaar|pan');
});

// Private return inspections are available only to an active admin session.
Route::get('/v1/partner/admin-return/{booking}/photo/{slot}', [
    \App\Http\Controllers\Api\V1\PartnerReturnController::class, 'adminPhoto',
])->whereNumber('booking')->where('slot', 'front|back|left|right')->middleware(['web', 'auth:web']);


// Customer app version checks (public metadata).
require __DIR__ . '/customer_app_updates.php';

// Register this webhook URL separately in Razorpay dashboard (same configured webhook secret).
Route::post('/v1/partner/marketplace/payment-webhook', [\App\Http\Controllers\Api\V1\PartnerMarketplacePaymentController::class, 'webhook']);
require __DIR__.'/staff_operations.php';
require __DIR__.'/partner_aadhaar.php';

// Marketplace posting policy; each endpoint owns its rate counter.
require __DIR__.'/partner_post_policy.php';

require __DIR__.'/partner_market_saved_filters.php';
require __DIR__.'/partner_live_outcomes.php';

Route::prefix('v1/customer-kyc')
    ->middleware('auth:sanctum')
    ->controller(\App\Http\Controllers\Api\V1\CustomerKycController::class)
    ->group(function (): void {
        Route::get('/', 'status')->middleware('throttle:30,1,customer-kyc-status:');
        Route::post('/start', 'start')->middleware('throttle:5,60,customer-kyc-start:');
        Route::post('/sync', 'sync')->middleware('throttle:15,1,customer-kyc-sync:');
        Route::post('/manual', 'manual')->middleware(\App\Http\Middleware\CustomerKycManualThrottle::class);
    });
