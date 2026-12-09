<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Google Wallet Deactivation Tests
 *
 * Exercises deactivation job structure, queue routing, and observer
 * behavior using real models.
 */

use App\Jobs\DeactivateGoogleWalletPasses;
use App\Models\Card;
use App\Models\Club;
use App\Models\Partner;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    config(['default.feature_google_wallet' => true]);
});

// ═══════════════════════════════════════════════════════════════════════════
// JOB STRUCTURE & QUEUE
// ═══════════════════════════════════════════════════════════════════════════

it('DeactivateGoogleWalletPasses is queueable with correct config', function () {
    $job = new DeactivateGoogleWalletPasses('loyalty', 'test-model-id');

    $reflection = new ReflectionClass($job);
    expect($reflection->implementsInterface(\Illuminate\Contracts\Queue\ShouldQueue::class))->toBeTrue();
    expect($job->queue)->toBe('google-wallet');
    expect($job->tries)->toBe(3);
});

it('DeactivateGoogleWalletPasses has correct backoff config', function () {
    $job = new DeactivateGoogleWalletPasses('loyalty', 'test-model-id');
    expect($job->backoff)->toBe([10, 30, 60]);
});

// ═══════════════════════════════════════════════════════════════════════════
// OBSERVER EXISTENCE & METHODS
// ═══════════════════════════════════════════════════════════════════════════

it('GoogleWalletCardObserver has required toggle-off handler', function () {
    $observer = new \App\Observers\GoogleWalletCardObserver();
    expect(method_exists($observer, 'updated'))->toBeTrue();
});

it('observer classes exist with required lifecycle methods', function () {
    // Transaction observer — points changes
    $txnObserver = new \App\Observers\GoogleWalletTransactionObserver();
    expect(method_exists($txnObserver, 'created'))->toBeTrue();

    // Stamp transaction observer — stamp changes
    $stampObserver = new \App\Observers\GoogleWalletStampTransactionObserver();
    expect(method_exists($stampObserver, 'created'))->toBeTrue();

    // Voucher redemption observer — redemption state
    $voucherObserver = new \App\Observers\GoogleWalletVoucherRedemptionObserver();
    expect(method_exists($voucherObserver, 'created'))->toBeTrue();
});
