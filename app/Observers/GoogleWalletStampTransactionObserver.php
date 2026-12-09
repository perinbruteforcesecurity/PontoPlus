<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Google Wallet Observer — Stamp Transaction Updates
 *
 * Observes StampTransaction model. Dispatches UpdateGoogleWalletPass jobs
 * when stamps are earned or redeemed, updating the stamp pass progress.
 */

namespace App\Observers;

use App\Jobs\UpdateGoogleWalletPass;
use App\Models\StampTransaction;

class GoogleWalletStampTransactionObserver
{
    /**
     * Handle StampTransaction created (stamp earned/redeemed).
     */
    public function created(StampTransaction $stampTransaction): void
    {
        if (\App\Services\GoogleWalletService::$suspended) {
            return;
        }
        if (! config('default.feature_google_wallet')) {
            return;
        }

        $stampCard = $stampTransaction->stampCard;
        if (! $stampCard || ! ($stampCard->meta['google_wallet_enabled'] ?? false)) {
            return;
        }

        $partner = $stampCard->partner;
        if (! $partner || ! ($partner->meta['google_wallet_permission'] ?? false)) {
            return;
        }

        UpdateGoogleWalletPass::dispatch(
            'stamp',
            $stampCard->id,
            $stampTransaction->member_id
        )->onQueue('google-wallet');
    }
}
