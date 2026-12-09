<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Purpose:
 * Admin Health Center controller. Provides a diagnostics dashboard
 * showing system environment, database, storage, and service status.
 *
 * Access:
 * Admin-only (role:1). Exposes system internals — not for managers.
 */

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\BirthdayRewardService;
use App\Services\HealthService;
use App\Services\StampService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class HealthController extends Controller
{
    public function __construct(
        private readonly HealthService $healthService
    ) {}

    /**
     * Display the Health Center page.
     *
     * GET /{locale}/admin/health
     */
    public function index(string $locale): View
    {
        $results = $this->healthService->runChecks();

        // Group checks by category for display
        $categories = [];
        foreach ($results['checks'] as $check) {
            $categories[$check['category']][] = $check;
        }

        return view('admin.health.index', [
            'categories' => $categories,
            'summary' => $results['summary'],
            'birthdaySweep' => cache()->get(BirthdayRewardService::LAST_SWEEP_CACHE_KEY),
            'stampExpiry' => cache()->get(StampService::LAST_EXPIRY_RUN_CACHE_KEY),
        ]);
    }

    /**
     * Run the birthday voucher sweep synchronously.
     *
     * POST /{locale}/admin/health/birthday-sweep
     *
     * Manual trigger for installs without cron, and the demo/testing lever.
     * The sweep is idempotent, so repeated clicks are harmless.
     */
    public function runBirthdaySweep(string $locale, BirthdayRewardService $birthdayRewardService): RedirectResponse
    {
        $result = $birthdayRewardService->runDue();

        session()->flash('toast', [
            'type' => 'success',
            'text' => trans('common.birthday_sweep_completed', [
                'issued' => $result['issued'],
                'clubs' => $result['clubs'],
            ]),
        ]);

        return redirect()->route('admin.health.index', ['locale' => str_replace('_', '-', strtolower($locale))]);
    }

    /**
     * Process expired stamps synchronously.
     *
     * POST /{locale}/admin/health/stamp-expiry
     *
     * Manual trigger for installs without cron, and the demo/testing lever.
     * Processing is idempotent, so repeated clicks are harmless.
     */
    public function runStampExpiry(string $locale, StampService $stampService): RedirectResponse
    {
        $expired = $stampService->processExpiredStamps();

        session()->flash('toast', [
            'type' => 'success',
            'text' => trans('common.stamp_expiry_completed', [
                'expired' => $expired,
            ]),
        ]);

        return redirect()->route('admin.health.index', ['locale' => str_replace('_', '-', strtolower($locale))]);
    }

    /**
     * Return health check results as JSON.
     *
     * GET /{locale}/admin/health/json
     *
     * Useful for external monitoring or AJAX refresh.
     */
    public function json(string $locale): JsonResponse
    {
        $results = $this->healthService->runChecks();

        return response()->json([
            'success' => true,
            'data' => $results,
        ]);
    }
}
