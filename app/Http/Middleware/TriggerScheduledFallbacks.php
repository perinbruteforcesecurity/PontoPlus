<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Purpose:
 * No-cron fallback for the daily scheduled tasks (birthday reward sweep,
 * stamp expiration). After a response has been sent to an authenticated
 * admin, partner, or staff user, each task gets a chance to run. The shared
 * gate (App\Support\SchedulerFallback) keeps them silent while cron is
 * healthy or the task already ran today, so on a properly configured install
 * this middleware costs a few cache reads per request.
 *
 * Staff checkout traffic is the most reliable daily signal on exactly the
 * small self-hosted installs that lack cron — which is why this hooks the
 * web group instead of relying on an admin visiting the dashboard.
 */

namespace App\Http\Middleware;

use App\Services\BirthdayRewardService;
use App\Services\StampService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TriggerScheduledFallbacks
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    /**
     * Runs after the response has been sent (terminable middleware), so the
     * tasks never add latency to the user's request.
     */
    public function terminate(Request $request, Response $response): void
    {
        // Only trusted portal traffic triggers the fallback. Member and guest
        // requests stay out: they are the highest-volume surfaces and the
        // tasks act on partner-configured data.
        if (! auth('admin')->check() && ! auth('partner')->check() && ! auth('staff')->check()) {
            return;
        }

        app(BirthdayRewardService::class)->maybeRunFallback();
        app(StampService::class)->maybeRunExpiryFallback();
    }
}
