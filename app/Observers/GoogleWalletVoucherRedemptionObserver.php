<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Google Wallet Observer — Voucher Redemption Updates
 *
 * Observes VoucherRedemption model. Dispatches UpdateGoogleWalletPass jobs
 * when vouchers are redeemed, updating the pass state to COMPLETED/EXPIRED.
 */

namespace App\Observers;

use App\Jobs\UpdateGoogleWalletPass;
use App\Models\VoucherRedemption;

class GoogleWalletVoucherRedemptionObserver
{
    /**
     * Handle VoucherRedemption created (voucher redeemed).
     */
    public function created(VoucherRedemption $redemption): void
    {
        if (\App\Services\GoogleWalletService::$suspended) {
            return;
        }
        if (! config('default.feature_google_wallet')) {
            return;
        }

        $voucher = $redemption->voucher;
        if (! $voucher || ! ($voucher->meta['google_wallet_enabled'] ?? false)) {
            return;
        }

        $partner = $voucher->creator;
        if (! $partner || ! ($partner->meta['google_wallet_permission'] ?? false)) {
            return;
        }

        UpdateGoogleWalletPass::dispatch(
            'offer',
            $voucher->id,
            $redemption->member_id
        )->onQueue('google-wallet');
    }
}
