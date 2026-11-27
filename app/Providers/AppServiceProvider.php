<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Gate;
use App\Services\StaffAccess;
use Laravel\Sanctum\Sanctum;
use App\Models\FleetManagement\TransporterProfile;
use App\Models\SelfDriveVendor;
use App\Observers\TransporterProfileObserver;
use App\Observers\SelfDriveVendorObserver;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if(env('APP_ENV') === 'production') {
            $url = \Request::url();
            $check = strstr($url, 'http://');
            if($check){
                $newUrl = str_replace('http', 'https', $url);
                header("Location:" . $newUrl);
            }
        }
		TransporterProfile::observe(TransporterProfileObserver::class);
		SelfDriveVendor::observe(SelfDriveVendorObserver::class);
		
		
        Sanctum::authenticateAccessTokensUsing(function ($token, bool $valid): bool {
            if (! $valid || $token->name !== StaffAccess::TOKEN) {
                return $valid;
            }

            if (request()->is('api/v1/partner/staff/*', 'api/v1/partner/me', 'api/v1/partner/logout')) {
                return true;
            }

            return request()->is('api/v1/partner/*')
                && in_array('staff:access', $token->abilities ?? [], true)
                && in_array('partner:access', $token->abilities ?? [], true)
                && $token->tokenable instanceof \App\Models\User
                && StaffAccess::allowed($token->tokenable);
        });

        Gate::before(function ($user, $ability) {
            return $user->hasRole('Super Admin') ? true : null;
        });
    }
}
