<?php

use App\Services\BirthdayRewardService;
use App\Services\StampService;
use App\Support\SchedulerFallback;
use Illuminate\Support\Facades\Schedule;

/**
 * Define the schedule.
 *
 * Schedule the install command to run daily at 04:45 if the APP_DEMO environment variable is set to true.
 */
Schedule::command('install')->dailyAt('04:45')->when(function () {
    return env('APP_DEMO', false);
})->description('Refresh demo data daily');

/**
 * OTP Code Cleanup
 *
 * Remove expired OTP codes hourly to keep the database clean.
 */
Schedule::command('otp:cleanup --hours=24')
    ->hourly()
    ->description('Clean up expired OTP codes');

/**
 * Stamp Card Expiration
 *
 * Process expired stamps daily based on per-card expiry rules. Runs inline
 * via Schedule::call (NOT via the queue) so it works on installs without a
 * queue worker, even on the null queue driver. Installs without cron are
 * covered by the web-traffic fallback (TriggerScheduledFallbacks middleware)
 * and the manual run on the admin Health Center; processing is idempotent
 * (only rows with next_stamp_expires_at <= now), so overlap is harmless.
 */
Schedule::call(fn () => app(StampService::class)->processExpiredStamps())
    ->dailyAt('03:00')
    ->description('Process expired stamp cards');

/**
 * Birthday Reward Sweep
 *
 * Issue birthday vouchers daily. Runs inline via Schedule::call (NOT via the
 * queue) so it works on installs without a queue worker, even on the null
 * queue driver. Installs without cron are covered by the web-traffic
 * fallback (TriggerScheduledFallbacks middleware) and the manual run on
 * the admin Health Center; the sweep is idempotent, so overlap is harmless.
 */
Schedule::call(fn () => app(BirthdayRewardService::class)->runDue())
    ->dailyAt('02:30')
    ->description('Issue birthday vouchers');

/**
 * Health Center Heartbeat
 *
 * Write a timestamp to cache every minute so the Health Center
 * can verify the scheduler is running. TTL is 10 minutes —
 * if the scheduler stops, the key expires and the check reports a warning.
 * The web-traffic fallbacks (SchedulerFallback) only fire while this key
 * is absent.
 */
Schedule::call(function () {
    cache()->put(SchedulerFallback::HEARTBEAT_CACHE_KEY, now(), now()->addMinutes(10));
})
    ->everyMinute()
    ->description('Health Center scheduler heartbeat');
