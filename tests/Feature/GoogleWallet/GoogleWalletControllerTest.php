<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Google Wallet Controller Tests
 *
 * Exercises GoogleWalletController::save() for both the happy path
 * (synchronous provisioning succeeds → redirect to Google) and the
 * fallback path (provisioning times out / fails → async job dispatch
 * + friendly redirect).
 *
 * Uses container mock for GoogleWalletService — NOT Http::fake(),
 * which cannot intercept the google/apiclient SDK.
 */

use App\Jobs\ProvisionGoogleWalletClass;
use App\Jobs\ProvisionGoogleWalletPass;
use App\Models\Card;
use App\Models\Club;
use App\Models\Member;
use App\Models\Partner;
use App\Services\GoogleWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'default.feature_google_wallet' => true,
        'default.app_is_installed'      => true,
    ]);
});

/**
 * Helper: Create a loyalty Card with all three gates OPEN (system flag,
 * partner permission, per-card toggle) and a member enrolled in it.
 *
 * Returns [Card, Member, Partner].
 */
function createEnrolledCardSetup(): array
{
    $partner = Partner::factory()->create([
        'meta' => ['google_wallet_permission' => true],
    ]);
    $club = Club::factory()->create(['created_by' => $partner->id]);
    $card = Card::factory()->create([
        'club_id'    => $club->id,
        'created_by' => $partner->id,
        'meta'       => ['google_wallet_enabled' => true],
    ]);
    $member = Member::factory()->create();

    // Enroll the member in the card
    $card->members()->syncWithoutDetaching([$member->id]);

    return [$card, $member, $partner];
}

// ═══════════════════════════════════════════════════════════════════════════
// FALLBACK PATH — Google API failure triggers async dispatch + friendly redirect
// ═══════════════════════════════════════════════════════════════════════════

it('falls back to async dispatch when synchronous provisioning fails', function () {
    Queue::fake();

    [$card, $member] = createEnrolledCardSetup();

    // Mock the service: withHttpTimeout returns self, createOrUpdateLoyaltyClass throws
    $mockService = Mockery::mock(GoogleWalletService::class)->makePartial();
    $mockService->shouldReceive('withHttpTimeout')->andReturnSelf();
    $mockService->shouldReceive('createOrUpdateLoyaltyClass')
        ->andThrow(new \GuzzleHttp\Exception\ConnectException(
            'Connection timed out',
            new \GuzzleHttp\Psr7\Request('POST', 'https://walletobjects.googleapis.com')
        ));
    // createOrUpdateLoyaltyObject should NOT be reached (exception thrown above)

    app()->instance(GoogleWalletService::class, $mockService);

    $response = $this->actingAs($member, 'member')
        ->get(route('member.google-wallet.save', [
            'locale'   => 'en-us',
            'type'     => 'loyalty',
            'model_id' => $card->id,
        ]));

    // 1. Redirects back to the card detail page — NOT a 500
    $response->assertRedirect(route('member.card', ['card_id' => $card->id]));

    // 2. ProvisionGoogleWalletClass dispatched to 'google-wallet' queue
    Queue::assertPushed(ProvisionGoogleWalletClass::class, function ($job) use ($card) {
        return $job->type === 'loyalty'
            && $job->modelId === $card->id
            && $job->queue === 'google-wallet';
    });

    // 3. ProvisionGoogleWalletPass dispatched to 'google-wallet' queue
    Queue::assertPushed(ProvisionGoogleWalletPass::class, function ($job) use ($card, $member) {
        return $job->type === 'loyalty'
            && $job->modelId === $card->id
            && $job->memberId === $member->id
            && $job->queue === 'google-wallet';
    });

    // 4. Session has the 'preparing' flash message (via toast)
    $response->assertSessionHas('toast', function (array $toast) {
        return $toast['type'] === 'info'
            && $toast['text'] === trans('common.google_wallet_pass_preparing');
    });
});

// ═══════════════════════════════════════════════════════════════════════════
// HAPPY PATH — synchronous provisioning succeeds → redirect to Google
// ═══════════════════════════════════════════════════════════════════════════

it('redirects to Google save URL when synchronous provisioning succeeds', function () {
    Queue::fake();

    [$card, $member] = createEnrolledCardSetup();

    $expectedSaveUrl = 'https://pay.google.com/gp/v/save/test-jwt-token-here';

    // Mock the service: all provisioning methods succeed (no-op)
    $mockService = Mockery::mock(GoogleWalletService::class)->makePartial();
    $mockService->shouldReceive('withHttpTimeout')->andReturnSelf();
    $mockService->shouldReceive('createOrUpdateLoyaltyClass')->once();
    $mockService->shouldReceive('createOrUpdateLoyaltyObject')->once();
    $mockService->shouldReceive('buildObjectId')->andReturn('test-object-id');
    $mockService->shouldReceive('generateSaveUrl')->andReturn($expectedSaveUrl);

    app()->instance(GoogleWalletService::class, $mockService);

    $response = $this->actingAs($member, 'member')
        ->get(route('member.google-wallet.save', [
            'locale'   => 'en-us',
            'type'     => 'loyalty',
            'model_id' => $card->id,
        ]));

    // 1. Redirects to the Google save URL
    $response->assertRedirect($expectedSaveUrl);

    // 2. NO fallback jobs dispatched
    Queue::assertNotPushed(ProvisionGoogleWalletClass::class);
    Queue::assertNotPushed(ProvisionGoogleWalletPass::class);

    // 3. NO error/toast in session
    $response->assertSessionMissing('toast');
    $response->assertSessionMissing('error');
});
