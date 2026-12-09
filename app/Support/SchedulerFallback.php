<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Purpose:
 * Shared gate for running daily scheduled tasks from web traffic on installs
 * without cron. A task runs at most once per day, and only while the
 * scheduler heartbeat is absent — when cron works, the scheduled run owns
 * the task and this gate stays silent, costing two cache reads per attempt.
 *
 * Tasks must be idempotent in the database. The cache entries here are only
 * a cheap gate, so a lost key or duplicate trigger is harmless.
 */

namespace App\Support;

use Closure;

class SchedulerFallback
{
    /**
     * Cache key written every minute by the scheduler heartbeat
     * (routes/console.php) with a 10-minute TTL. While it exists, cron is
     * alive. Read by the Health Center cron check and by this gate.
     */
    public const HEARTBEAT_CACHE_KEY = 'health:scheduler_last_run';

    /**
     * Run $task unless cron is alive, $lastRunKey already records a run for
     * today, or another request holds $lockKey. The task marks today as done
     * by writing its own last-run summary (an array with at least a
     * 'date' => Y-m-d entry) to $lastRunKey when it finishes.
     *
     * @return mixed The task result, or null when nothing ran.
     */
    public static function attempt(string $lastRunKey, string $lockKey, Closure $task): mixed
    {
        if (cache()->has(self::HEARTBEAT_CACHE_KEY)) {
            return null;
        }

        $lastRun = cache()->get($lastRunKey);

        if (is_array($lastRun) && ($lastRun['date'] ?? null) === now()->toDateString()) {
            return null;
        }

        // One concurrent run at most; competing requests skip silently.
        $lock = cache()->lock($lockKey, 600);

        if (! $lock->get()) {
            return null;
        }

        try {
            return $task();
        } finally {
            $lock->release();
        }
    }
}
