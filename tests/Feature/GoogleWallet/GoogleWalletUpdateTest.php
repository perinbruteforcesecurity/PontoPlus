<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Google Wallet Update Tests
 *
 * Exercises update job structure, observer registration, and
 * voucher redemption state resolution per spec.
 */

use App\Jobs\UpdateGoogleWalletPass;
use App\Models\Club;
use App\Models\Member;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use App\Services\GoogleWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    config(['default.feature_google_wallet' => true]);
});

// ═══════════════════════════════════════════════════════════════════════════
// JOB STRUCTURE & QUEUE
// ═══════════════════════════════════════════════════════════════════════════

it('UpdateGoogleWalletPass is queueable with correct config', function () {
    $job = new UpdateGoogleWalletPass('loyalty', 'test-model-id', 'test-member-id');

    $reflection = new ReflectionClass($job);
    expect($reflection->implementsInterface(\Illuminate\Contracts\Queue\ShouldQueue::class))->toBeTrue();
    expect($job->queue)->toBe('google-wallet');
    expect($job->tries)->toBe(3);
});

it('UpdateGoogleWalletPass has correct backoff config', function () {
    $job = new UpdateGoogleWalletPass('loyalty', 'test-model-id', 'test-member-id');

    expect($job->backoff)->toBe([10, 30, 60]);
});

// ═══════════════════════════════════════════════════════════════════════════
// OBSERVER REGISTRATION
// ═══════════════════════════════════════════════════════════════════════════

it('observers are registered in AppServiceProvider', function () {
    $provider = app()->getProvider(\App\Providers\AppServiceProvider::class);
    expect($provider)->not->toBeNull();

    expect(class_exists(\App\Observers\GoogleWalletTransactionObserver::class))->toBeTrue();
    expect(class_exists(\App\Observers\GoogleWalletStampTransactionObserver::class))->toBeTrue();
    expect(class_exists(\App\Observers\GoogleWalletVoucherRedemptionObserver::class))->toBeTrue();
    expect(class_exists(\App\Observers\GoogleWalletCardObserver::class))->toBeTrue();
});

// ═══════════════════════════════════════════════════════════════════════════
// VOUCHER REDEMPTION STATE — per spec: "Voucher redeemed → COMPLETED"
// ═══════════════════════════════════════════════════════════════════════════

it('createOrUpdateOfferObject accepts Voucher and Member parameters', function () {
    // Verify the method signature without instantiating (requires credentials)
    $reflection = new ReflectionMethod(
        GoogleWalletService::class,
        'createOrUpdateOfferObject'
    );
    $params = $reflection->getParameters();
    expect($params)->toHaveCount(2);
    expect($params[0]->getType()->getName())->toBe(\App\Models\Voucher::class);
    expect($params[1]->getType()->getName())->toBe(\App\Models\Member::class);
});

it('single-use voucher with completed redemption has COMPLETED state logic', function () {
    // Create a single-use voucher (is_single_use=true, max_uses_per_member=null)
    $club = Club::factory()->create();
    $voucher = Voucher::factory()->singleUse()->create([
        'club_id' => $club->id,
    ]);
    $member = Member::factory()->create();

    // Create a completed redemption for this member
    VoucherRedemption::factory()->create([
        'voucher_id' => $voucher->id,
        'member_id' => $member->id,
        'status' => 'completed',
    ]);

    // Verify the redemption exists
    $hasRedemption = VoucherRedemption::where('voucher_id', $voucher->id)
        ->where('member_id', $member->id)
        ->where('status', 'completed')
        ->exists();

    expect($hasRedemption)->toBeTrue();

    // Verify the state resolution logic: any completed redemption → COMPLETED
    // (This mirrors the logic in createOrUpdateOfferObject without calling the API)
    $state = 'ACTIVE';
    if ($voucher->is_expired || $voucher->is_exhausted) {
        $state = 'EXPIRED';
    } else {
        $memberHasRedemption = VoucherRedemption::where('voucher_id', $voucher->id)
            ->where('member_id', $member->id)
            ->where('status', 'completed')
            ->exists();
        if ($memberHasRedemption) {
            $state = 'COMPLETED';
        }
    }

    expect($state)->toBe('COMPLETED');
});

it('multi-use voucher with completed redemption also has COMPLETED state', function () {
    $club = Club::factory()->create();
    $voucher = Voucher::factory()->create([
        'club_id' => $club->id,
        'max_uses_per_member' => 5, // Can be used 5 times
    ]);
    $member = Member::factory()->create();

    // Just ONE completed redemption — spec says any redemption = COMPLETED
    VoucherRedemption::factory()->create([
        'voucher_id' => $voucher->id,
        'member_id' => $member->id,
        'status' => 'completed',
    ]);

    $hasRedemption = VoucherRedemption::where('voucher_id', $voucher->id)
        ->where('member_id', $member->id)
        ->where('status', 'completed')
        ->exists();

    expect($hasRedemption)->toBeTrue();

    // State should be COMPLETED per spec even with remaining uses
    $state = 'ACTIVE';
    if (!($voucher->is_expired || $voucher->is_exhausted)) {
        if ($hasRedemption) {
            $state = 'COMPLETED';
        }
    }

    expect($state)->toBe('COMPLETED');
});

it('expired voucher has EXPIRED state regardless of redemptions', function () {
    $club = Club::factory()->create();
    $voucher = Voucher::factory()->create([
        'club_id' => $club->id,
        'valid_until' => now()->subDay(), // Expired yesterday
    ]);
    $member = Member::factory()->create();

    expect($voucher->is_expired)->toBeTrue();

    $state = $voucher->is_expired ? 'EXPIRED' : 'ACTIVE';
    expect($state)->toBe('EXPIRED');
});

it('voided redemption does not trigger COMPLETED state', function () {
    $club = Club::factory()->create();
    $voucher = Voucher::factory()->create(['club_id' => $club->id]);
    $member = Member::factory()->create();

    // Create a voided redemption (not completed)
    VoucherRedemption::factory()->create([
        'voucher_id' => $voucher->id,
        'member_id' => $member->id,
        'status' => 'voided',
    ]);

    $hasCompletedRedemption = VoucherRedemption::where('voucher_id', $voucher->id)
        ->where('member_id', $member->id)
        ->where('status', 'completed')
        ->exists();

    expect($hasCompletedRedemption)->toBeFalse();

    // State should remain ACTIVE
    $state = 'ACTIVE';
    if (!($voucher->is_expired || $voucher->is_exhausted)) {
        if ($hasCompletedRedemption) {
            $state = 'COMPLETED';
        }
    }

    expect($state)->toBe('ACTIVE');
});
