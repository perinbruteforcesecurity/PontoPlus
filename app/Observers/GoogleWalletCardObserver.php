<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Google Wallet Card Observer — Class Provisioning & Deactivation
 *
 * Observes Card, StampCard, and Voucher models. Handles:
 * - Toggle-on: provisions class + backfills objects for existing members
 * - Detail changes while enabled: updates class
 * - Toggle-off / deactivation: revokes all member objects
 */

namespace App\Observers;

use App\Jobs\DeactivateGoogleWalletPasses;
use App\Jobs\ProvisionGoogleWalletClass;
use App\Jobs\ProvisionGoogleWalletPass;
use App\Models\Card;
use App\Models\StampCard;
use App\Models\Voucher;
use Illuminate\Database\Eloquent\Model;

class GoogleWalletCardObserver
{
    /**
     * Handle Card/StampCard/Voucher updates.
     *
     * Triggers:
     * 1. google_wallet_enabled toggled ON → provision class + backfill members
     * 2. Card details changed while enabled → update class
     * 3. google_wallet_enabled toggled OFF → deactivate all passes
     * 4. is_active changed to false → deactivate all passes
     */
    public function updated(Model $model): void
    {
        if (\App\Services\GoogleWalletService::$suspended) {
            return;
        }
        if (! config('default.feature_google_wallet')) {
            return;
        }

        $originalMeta = $model->getOriginal('meta');
        $walletWasEnabled = is_array($originalMeta) ? ($originalMeta['google_wallet_enabled'] ?? false) : false;
        $walletIsEnabled = $model->meta['google_wallet_enabled'] ?? false;
        $wasActive = $model->getOriginal('is_active');
        $isActive = $model->is_active;

        $type = match (true) {
            $model instanceof Card => 'loyalty',
            $model instanceof StampCard => 'stamp',
            $model instanceof Voucher => 'offer',
            default => null,
        };

        if ($type === null) {
            return;
        }

        // ── Toggle-ON: Provision class + backfill objects for existing members ──
        $walletJustEnabled = (! $walletWasEnabled && $walletIsEnabled);
        if ($walletJustEnabled) {
            ProvisionGoogleWalletClass::dispatch($type, $model->id)
                ->onQueue('google-wallet');

            $this->provisionExistingMembers($model, $type);

            return;
        }

        // ── Detail changes while enabled: Update class ──
        if ($walletIsEnabled && $isActive) {
            if ($model->wasChanged()) {
                ProvisionGoogleWalletClass::dispatch($type, $model->id)
                    ->onQueue('google-wallet');
            }
        }

        // ── Toggle-OFF or deactivation: Revoke all member objects ──
        // Only dispatch if wallet was actually enabled — no passes exist to revoke otherwise.
        if ($walletWasEnabled) {
            $deactivated = ($wasActive && ! $isActive);
            $walletDisabled = (! $walletIsEnabled);

            if ($deactivated || $walletDisabled) {
                DeactivateGoogleWalletPasses::dispatch($type, $model->id)
                    ->onQueue('google-wallet');
            }
        }
    }

    /**
     * Provision pass objects for members who were already enrolled
     * when google_wallet_enabled was toggled on.
     */
    private function provisionExistingMembers(Model $model, string $type): void
    {
        $members = $model->members;

        foreach ($members as $member) {
            ProvisionGoogleWalletPass::dispatch($type, $model->id, $member->id)
                ->onQueue('google-wallet');
        }
    }
}
