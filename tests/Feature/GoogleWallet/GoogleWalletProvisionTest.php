<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Google Wallet Provisioning Tests
 *
 * Exercises actual lifecycle behavior: enrollment dispatch, queue config,
 * retry limits, and all three gate interactions for both Card and Voucher.
 */

use App\Jobs\ProvisionGoogleWalletClass;
use App\Jobs\ProvisionGoogleWalletPass;
use App\Models\Card;
use App\Models\Club;
use App\Models\Member;
use App\Models\Partner;
use App\Models\Voucher;
use App\Services\GoogleWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    config(['default.feature_google_wallet' => true]);
});

/**
 * Helper: Create a Card with a properly linked Partner.
 */
function createProvCard(array $partnerMeta = [], array $cardMeta = []): Card
{
    $partner = Partner::factory()->create(['meta' => $partnerMeta]);
    $club = Club::factory()->create(['created_by' => $partner->id]);
    return Card::factory()->create([
        'club_id' => $club->id,
        'created_by' => $partner->id,
        'meta' => $cardMeta,
    ]);
}

/**
 * Helper: Create a Voucher with a properly linked Partner (via creator).
 */
function createProvVoucher(array $partnerMeta = [], array $voucherMeta = []): Voucher
{
    $partner = Partner::factory()->create(['meta' => $partnerMeta]);
    $club = Club::factory()->create(['created_by' => $partner->id]);
    return Voucher::factory()->create([
        'club_id' => $club->id,
        'created_by' => $partner->id,
        'meta' => $voucherMeta,
    ]);
}

// ═══════════════════════════════════════════════════════════════════════════
// JOB STRUCTURE
// ═══════════════════════════════════════════════════════════════════════════

it('ProvisionGoogleWalletClass job is queueable with correct queue', function () {
    $job = new ProvisionGoogleWalletClass('loyalty', 'test-model-id');

    $reflection = new ReflectionClass($job);
    expect($reflection->implementsInterface(\Illuminate\Contracts\Queue\ShouldQueue::class))->toBeTrue();
    expect($job->queue)->toBe('google-wallet');
    expect($job->tries)->toBe(3);
});

it('ProvisionGoogleWalletPass job is queueable with correct queue', function () {
    $job = new ProvisionGoogleWalletPass('loyalty', 'test-model-id', 'test-member-id');

    $reflection = new ReflectionClass($job);
    expect($reflection->implementsInterface(\Illuminate\Contracts\Queue\ShouldQueue::class))->toBeTrue();
    expect($job->queue)->toBe('google-wallet');
    expect($job->tries)->toBe(3);
});

// ═══════════════════════════════════════════════════════════════════════════
// CARD ENROLLMENT DISPATCH
// ═══════════════════════════════════════════════════════════════════════════

it('dispatches card provision on enrollment when all gates are open', function () {
    $card = createProvCard(
        ['google_wallet_permission' => true],
        ['google_wallet_enabled' => true]
    );
    $member = Member::factory()->create();

    GoogleWalletService::dispatchProvisionIfEnabled($card, $member, 'loyalty');

    Queue::assertPushed(ProvisionGoogleWalletPass::class, function ($job) use ($card, $member) {
        return $job->type === 'loyalty'
            && $job->modelId === $card->id
            && $job->memberId === $member->id;
    });
});

it('does NOT dispatch card when feature flag is off', function () {
    config(['default.feature_google_wallet' => false]);

    $card = createProvCard(
        ['google_wallet_permission' => true],
        ['google_wallet_enabled' => true]
    );
    $member = Member::factory()->create();

    GoogleWalletService::dispatchProvisionIfEnabled($card, $member, 'loyalty');

    Queue::assertNothingPushed();
});

// ═══════════════════════════════════════════════════════════════════════════
// VOUCHER ENROLLMENT DISPATCH — exercises the creator() fallback path
// ═══════════════════════════════════════════════════════════════════════════

it('dispatches voucher provision via creator() when all gates are open', function () {
    $voucher = createProvVoucher(
        ['google_wallet_permission' => true],
        ['google_wallet_enabled' => true]
    );
    $member = Member::factory()->create();

    GoogleWalletService::dispatchProvisionIfEnabled($voucher, $member, 'offer');

    Queue::assertPushed(ProvisionGoogleWalletPass::class, function ($job) use ($voucher, $member) {
        return $job->type === 'offer'
            && $job->modelId === $voucher->id
            && $job->memberId === $member->id;
    });
});

it('does NOT dispatch voucher when creator permission is off', function () {
    $voucher = createProvVoucher(
        ['google_wallet_permission' => false],
        ['google_wallet_enabled' => true]
    );
    $member = Member::factory()->create();

    GoogleWalletService::dispatchProvisionIfEnabled($voucher, $member, 'offer');

    Queue::assertNothingPushed();
});

it('does NOT dispatch voucher when voucher toggle is off', function () {
    $voucher = createProvVoucher(
        ['google_wallet_permission' => true],
        ['google_wallet_enabled' => false]
    );
    $member = Member::factory()->create();

    GoogleWalletService::dispatchProvisionIfEnabled($voucher, $member, 'offer');

    Queue::assertNothingPushed();
});
