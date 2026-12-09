<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Google Wallet Triple-Gate Tests
 *
 * Exercises all three gates independently for both Card and Voucher models.
 * Uses real models with Queue::fake to verify correct dispatch/block behavior.
 */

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
});

/**
 * Helper: Create a Card with a properly linked Partner.
 */
function createCardWithPartner(array $partnerMeta = [], array $cardMeta = []): Card
{
    $partner = Partner::factory()->create([
        'meta' => $partnerMeta,
    ]);
    $club = Club::factory()->create(['created_by' => $partner->id]);
    return Card::factory()->create([
        'club_id' => $club->id,
        'created_by' => $partner->id,
        'meta' => $cardMeta,
    ]);
}

/**
 * Helper: Create a Voucher with a properly linked Partner via creator().
 */
function createVoucherWithCreator(array $partnerMeta = [], array $voucherMeta = []): Voucher
{
    $partner = Partner::factory()->create([
        'meta' => $partnerMeta,
    ]);
    $club = Club::factory()->create(['created_by' => $partner->id]);
    return Voucher::factory()->create([
        'club_id' => $club->id,
        'created_by' => $partner->id,
        'meta' => $voucherMeta,
    ]);
}

// ═══════════════════════════════════════════════════════════════════════════
// CARD GATES
// ═══════════════════════════════════════════════════════════════════════════

it('blocks card dispatch when system feature flag is off', function () {
    config(['default.feature_google_wallet' => false]);

    $card = createCardWithPartner(
        ['google_wallet_permission' => true],
        ['google_wallet_enabled' => true]
    );
    $member = Member::factory()->create();

    GoogleWalletService::dispatchProvisionIfEnabled($card, $member, 'loyalty');

    Queue::assertNothingPushed();
});

it('blocks card dispatch when partner permission is off', function () {
    config(['default.feature_google_wallet' => true]);

    $card = createCardWithPartner(
        ['google_wallet_permission' => false],
        ['google_wallet_enabled' => true]
    );
    $member = Member::factory()->create();

    GoogleWalletService::dispatchProvisionIfEnabled($card, $member, 'loyalty');

    Queue::assertNothingPushed();
});

it('blocks card dispatch when card toggle is off', function () {
    config(['default.feature_google_wallet' => true]);

    $card = createCardWithPartner(
        ['google_wallet_permission' => true],
        ['google_wallet_enabled' => false]
    );
    $member = Member::factory()->create();

    GoogleWalletService::dispatchProvisionIfEnabled($card, $member, 'loyalty');

    Queue::assertNothingPushed();
});

it('dispatches card provision job when all three gates are open', function () {
    config(['default.feature_google_wallet' => true]);

    $card = createCardWithPartner(
        ['google_wallet_permission' => true],
        ['google_wallet_enabled' => true]
    );
    $member = Member::factory()->create();

    GoogleWalletService::dispatchProvisionIfEnabled($card, $member, 'loyalty');

    Queue::assertPushed(ProvisionGoogleWalletPass::class, function ($job) use ($card, $member) {
        return $job->type === 'loyalty'
            && $job->modelId === $card->id
            && $job->memberId === $member->id
            && $job->queue === 'google-wallet';
    });
});

// ═══════════════════════════════════════════════════════════════════════════
// VOUCHER GATES — exercises the creator() fallback path
// ═══════════════════════════════════════════════════════════════════════════

it('dispatches voucher provision when all three gates are open via creator()', function () {
    config(['default.feature_google_wallet' => true]);

    $voucher = createVoucherWithCreator(
        ['google_wallet_permission' => true],
        ['google_wallet_enabled' => true]
    );
    $member = Member::factory()->create();

    GoogleWalletService::dispatchProvisionIfEnabled($voucher, $member, 'offer');

    Queue::assertPushed(ProvisionGoogleWalletPass::class, function ($job) use ($voucher, $member) {
        return $job->type === 'offer'
            && $job->modelId === $voucher->id
            && $job->memberId === $member->id
            && $job->queue === 'google-wallet';
    });
});

it('blocks voucher dispatch when feature flag is off', function () {
    config(['default.feature_google_wallet' => false]);

    $voucher = createVoucherWithCreator(
        ['google_wallet_permission' => true],
        ['google_wallet_enabled' => true]
    );
    $member = Member::factory()->create();

    GoogleWalletService::dispatchProvisionIfEnabled($voucher, $member, 'offer');

    Queue::assertNothingPushed();
});

it('blocks voucher dispatch when creator permission is off', function () {
    config(['default.feature_google_wallet' => true]);

    $voucher = createVoucherWithCreator(
        ['google_wallet_permission' => false],
        ['google_wallet_enabled' => true]
    );
    $member = Member::factory()->create();

    GoogleWalletService::dispatchProvisionIfEnabled($voucher, $member, 'offer');

    Queue::assertNothingPushed();
});

it('blocks voucher dispatch when voucher toggle is off', function () {
    config(['default.feature_google_wallet' => true]);

    $voucher = createVoucherWithCreator(
        ['google_wallet_permission' => true],
        ['google_wallet_enabled' => false]
    );
    $member = Member::factory()->create();

    GoogleWalletService::dispatchProvisionIfEnabled($voucher, $member, 'offer');

    Queue::assertNothingPushed();
});

it('voucher has no partner() relation — creator() is used instead', function () {
    $voucher = Voucher::factory()->create();

    // Voucher should have creator(), not partner()
    expect(method_exists($voucher, 'creator'))->toBeTrue();
    expect($voucher->creator)->toBeInstanceOf(Partner::class);

    // $voucher->partner should be null (no such relation on Voucher)
    expect($voucher->partner ?? null)->toBeNull();
});
