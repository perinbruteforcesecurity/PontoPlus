<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Google Wallet Observer — Data Change Updates
 *
 * Observes Transaction model. Dispatches UpdateGoogleWalletPass jobs when
 * points are earned or redeemed, updating the loyalty pass balance.
 *
 * Gated by triple-gate: system flag, partner permission, per-card toggle.
 */

namespace App\Observers;

use App\Jobs\UpdateGoogleWalletPass;
use App\Models\Transaction;

class GoogleWalletTransactionObserver
{
    /**
     * Handle Transaction created (points earned/redeemed).
     */
    public function created(Transaction $transaction): void
    {
        if (\App\Services\GoogleWalletService::$suspended) {
            return;
        }
        if (! config('default.feature_google_wallet')) {
            return;
        }

        $card = $transaction->card;
        if (! $card || ! ($card->meta['google_wallet_enabled'] ?? false)) {
            return;
        }

        $partner = $card->partner;
        if (! $partner || ! ($partner->meta['google_wallet_permission'] ?? false)) {
            return;
        }

        UpdateGoogleWalletPass::dispatch(
            'loyalty',
            $card->id,
            $transaction->member_id
        )->onQueue('google-wallet');
    }
}
