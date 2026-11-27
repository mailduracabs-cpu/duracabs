<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function (): void {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Schedule::command('crm:followups --limit=200')
    ->everyFifteenMinutes()
    ->withoutOverlapping(20)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/crm-followups.log'));

Schedule::command('crm:followups --limit=1000')
    ->dailyAt('02:00')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/crm-followups-daily.log'));

Schedule::command('competitor-prices:update --apply')
    ->dailyAt('03:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(180)
    ->onOneServer()
    ->when(fn (): bool => (bool) config('competitor-pricing.auto_apply', false))
    ->appendOutputTo(storage_path('logs/competitor-prices.log'));

// Server cron must run Laravel schedule:run every minute.
Schedule::command('partner:sync-payouts')
    ->everyFiveMinutes()
    ->withoutOverlapping(30)
    ->appendOutputTo(storage_path('logs/partner-payout-sync.log'));

\Illuminate\Support\Facades\Schedule::command('partner-market:dispatch-saved-alerts')->everyTenSeconds()->withoutOverlapping();


// Automatic cleanup of expired, unanswered WhatsApp bookings.
Artisan::command('partner-market:cleanup-expired-live {--apply}', function () {

    $apply = (bool) $this->option('apply');
    $deleted = 0;
    $eligible = 0;

    if ($apply) {
        \App\Services\PartnerMarketplaceSchedule::expireLiveDue();
    }

    $ids = \Illuminate\Support\Facades\DB::table('live_bookings')
        ->where('status', 'expired')
        ->where('expires_at', '<=', now())
        ->whereNull('confirmed_at')
        ->whereNull('confirmed_vendor_id')
        ->orderBy('id')
        ->limit(500)
        ->pluck('id');

    foreach ($ids as $id) {
        $result = \Illuminate\Support\Facades\DB::transaction(
            function () use ($id, $apply) {

                $b = \Illuminate\Support\Facades\DB::table('live_bookings')
                    ->where('id', $id)
                    ->where('status', 'expired')
                    ->where('expires_at', '<=', now())
                    ->whereNull('confirmed_at')
                    ->whereNull('confirmed_vendor_id')
                    ->lockForUpdate()
                    ->first();

                if (!$b) return 0;

                foreach ([
                    'live_booking_interests',
                    'live_booking_vendor_outcomes',
                    'live_booking_interest_notifications',
                    'live_booking_vendor_cooldowns',
                    'partner_market_free_cab_duties',
                ] as $table) {

                    if (\Illuminate\Support\Facades\DB::table($table)
                        ->where('live_booking_id', $id)->exists()) {
                        return 0;
                    }
                }

                if (!$apply) return 1;

                \Illuminate\Support\Facades\DB::table('live_booking_alerts')
                    ->where('live_booking_id', $id)->delete();

                \Illuminate\Support\Facades\DB::table('live_booking_dedup_keys')
                    ->where('booking_id', $id)->delete();

                return \Illuminate\Support\Facades\DB::table('live_bookings')
                    ->where('id', $id)->delete();

            }, 3
        );

        $eligible += $result;

        if ($apply) $deleted += $result;
    }

    $this->info("Eligible: ".$eligible);
    $this->info("Deleted: ".$deleted);

})->purpose('Remove expired unanswered live bookings safely');

Schedule::command('partner-market:cleanup-expired-live --apply')
    ->everyMinute()
    ->withoutOverlapping(5);
