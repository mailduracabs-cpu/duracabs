<?php

use App\Http\Controllers\Api\V1\PartnerController;
use App\Http\Controllers\Api\V1\StaffOperationsController;
use App\Http\Controllers\Api\V1\StaffProfileController;
use App\Http\Middleware\PartnerEndpointThrottle;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/partner/staff')->group(function (): void {
    Route::post('/send-otp', [PartnerController::class, 'sendOtp'])
        ->name('staff.login.send')->middleware(PartnerEndpointThrottle::class.':5,1');
    Route::post('/verify-otp', [PartnerController::class, 'verifyOtp'])
        ->name('staff.login.verify')->middleware(PartnerEndpointThrottle::class.':15,1');

    Route::middleware(['auth:sanctum', PartnerEndpointThrottle::class.':60,1'])->group(function (): void {
        Route::get('/profile', [StaffProfileController::class, 'show']);
        Route::post('/profile', [StaffProfileController::class, 'update']);
        Route::get('/profile/photo', [StaffProfileController::class, 'photo']);
    });

    Route::middleware(['auth:sanctum', PartnerEndpointThrottle::class.':60,1'])
        ->controller(StaffOperationsController::class)->group(function (): void {
            Route::get('/leads', 'leads');
            Route::get('/leads/{lead}/follow-up', 'followUpHistory')->whereNumber('lead');
            Route::post('/leads/{lead}/follow-up', 'followUp')->whereNumber('lead');
            Route::post('/accounts/customer/lookup', 'lookupCustomer');
            Route::post('/accounts/{type}', 'account')->whereIn('type', ['customer', 'vendor']);
            Route::get('/cities', 'cities');
            Route::get('/fares', 'fares');
            Route::post('/round-trip/fares', 'roundTripFares');
            Route::get('/self-drive/pickup-places', 'pickupPlaces');
            Route::get('/bookings', 'bookings');
            Route::post('/bookings', 'createBooking');
            Route::get('/self-drive/vehicles', 'selfDriveVehicles');
            Route::post('/self-drive/bookings', 'createSelfDriveBooking');
            Route::get('/report', 'report');
            Route::get('/bookings/{booking}', 'bookingDetails')->whereNumber('booking');
            Route::post('/bookings/{booking}/edit', 'updateBooking')->whereNumber('booking');
            Route::post('/bookings/{booking}/status', 'updateBookingStatus')->whereNumber('booking');
            Route::post('/bookings/{booking}/notes', 'updateBookingNotes')->whereNumber('booking');
            Route::post('/bookings/{booking}/whatsapp', 'sendBookingWhatsApp')->whereNumber('booking');
            Route::get('/bookings/{booking}/payments', 'paymentDetails')->whereNumber('booking');
            Route::post('/bookings/{booking}/payment-link', 'paymentLink')->whereNumber('booking');
            Route::post('/bookings/{booking}/payment-refresh', 'paymentRefresh')->whereNumber('booking');
            Route::post('/bookings/{booking}/payments/{link}/refund', 'refund')
                ->whereNumber(['booking', 'link'])->middleware(PartnerEndpointThrottle::class.':10,1');
        });
});
