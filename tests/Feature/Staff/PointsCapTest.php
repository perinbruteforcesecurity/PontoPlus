<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Purpose:
 * Verifies that max_points_per_purchase is enforced as a hard ceiling
 * on all transaction write paths, including after tier multiplier application.
 *
 * Tests the service layer directly (TransactionService) and the web
 * staff form (EarnController) to ensure both enforce the cap.
 */

use App\Models\Card;
use App\Models\Club;
use App\Models\Member;
use App\Models\Staff;
use App\Models\Tier;
use App\Models\Transaction;
use App\Services\Card\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

// ═══════════════════════════════════════════════════════════════════════════
// HELPERS
// ═══════════════════════════════════════════════════════════════════════════

function createPointsCapCard(string $clubId, string $partnerId, array $overrides = []): Card
{
    return Card::create(array_merge([
        'id' => Str::uuid()->toString(),
        'name' => 'Cap Test Card',
        'head' => ['en' => 'Cap Test Card'],
        'club_id' => $clubId,
        'created_by' => $partnerId,
        'currency' => 'USD',
        'currency_unit_amount' => 1,
        'points_per_currency' => 100,
        'min_points_per_purchase' => 1,
        'max_points_per_purchase' => 1000,
        'points_expiration_months' => 12,
        'initial_bonus_points' => 0,
        'is_active' => true,
    ], $overrides));
}

// ═══════════════════════════════════════════════════════════════════════════
// SERVICE LAYER TESTS — TransactionService::addPurchase
// ═══════════════════════════════════════════════════════════════════════════

describe('Points Cap — Service Layer', function () {

    beforeEach(function () {
        $this->club = Club::factory()->create();
        $this->staff = Staff::factory()->create([
            'club_id' => $this->club->id,
            'created_by' => $this->club->created_by,
        ]);
        $this->member = Member::factory()->create();
        $this->service = app(TransactionService::class);
    });

    it('clamps manual points-only above max to max_points_per_purchase', function () {
        $card = createPointsCapCard($this->club->id, $this->club->created_by, [
            'max_points_per_purchase' => 1000,
        ]);

        $transaction = $this->service->addPurchase(
            member_identifier: $this->member->unique_identifier,
            card_identifier: $card->unique_identifier,
            staff: $this->staff,
            purchase_amount: null,
            points: 999999.0,
            image: null,
            note: 'Over-limit manual points',
            points_only: true,
        );

        expect($transaction->points)->toBeLessThanOrEqual(1000);
    });

    it('clamps purchase-calculated points above max to max_points_per_purchase', function () {
        $card = createPointsCapCard($this->club->id, $this->club->created_by, [
            'max_points_per_purchase' => 500,
            'points_per_currency' => 100, // $100 purchase = 10,000 points unclamped
        ]);

        $transaction = $this->service->addPurchase(
            member_identifier: $this->member->unique_identifier,
            card_identifier: $card->unique_identifier,
            staff: $this->staff,
            purchase_amount: 100.0,
            points: null,
            image: null,
            note: null,
            points_only: false,
        );

        expect($transaction->points)->toBeLessThanOrEqual(500);
    });

    it('clamps points after tier multiplier pushes above max', function () {
        $card = createPointsCapCard($this->club->id, $this->club->created_by, [
            'max_points_per_purchase' => 1000,
        ]);

        // Create a 2.0x tier for this club
        $tier = Tier::create([
            'id' => Str::uuid()->toString(),
            'club_id' => $this->club->id,
            'name' => 'Gold',
            'level' => 2,
            'points_threshold' => 0,
            'points_multiplier' => 2.0,
            'is_default' => false,
            'is_active' => true,
            'created_by' => $this->club->created_by,
        ]);

        // Assign member to tier via MemberTier (how getTierForClub reads it)
        \App\Models\MemberTier::create([
            'member_id' => $this->member->id,
            'tier_id' => $tier->id,
            'club_id' => $this->club->id,
            'qualifying_points' => 0,
            'qualifying_spend' => 0,
            'qualifying_transactions' => 0,
            'is_active' => true,
        ]);

        // 600 base points × 2.0 multiplier = 1200, should clamp to 1000
        $transaction = $this->service->addPurchase(
            member_identifier: $this->member->unique_identifier,
            card_identifier: $card->unique_identifier,
            staff: $this->staff,
            purchase_amount: null,
            points: 600.0,
            image: null,
            note: 'Tier multiplied over max',
            points_only: true,
        );

        expect($transaction->points)->toBeLessThanOrEqual(1000);
    });

    it('allows points within max_points_per_purchase', function () {
        $card = createPointsCapCard($this->club->id, $this->club->created_by, [
            'max_points_per_purchase' => 1000,
        ]);

        $transaction = $this->service->addPurchase(
            member_identifier: $this->member->unique_identifier,
            card_identifier: $card->unique_identifier,
            staff: $this->staff,
            purchase_amount: null,
            points: 500.0,
            image: null,
            note: 'Normal points',
            points_only: true,
        );

        expect($transaction->points)->toBe(500);
    });

    it('treats null max_points_per_purchase as unlimited', function () {
        $card = createPointsCapCard($this->club->id, $this->club->created_by, [
            'max_points_per_purchase' => null,
            'min_points_per_purchase' => null,
        ]);

        $transaction = $this->service->addPurchase(
            member_identifier: $this->member->unique_identifier,
            card_identifier: $card->unique_identifier,
            staff: $this->staff,
            purchase_amount: null,
            points: 999999.0,
            image: null,
            note: 'Unlimited card',
            points_only: true,
        );

        expect($transaction->points)->toBe(999999);
    });

    it('awards zero points when max_points_per_purchase is zero', function () {
        $card = createPointsCapCard($this->club->id, $this->club->created_by, [
            'max_points_per_purchase' => 0,
            'min_points_per_purchase' => 0,
        ]);

        $transaction = $this->service->addPurchase(
            member_identifier: $this->member->unique_identifier,
            card_identifier: $card->unique_identifier,
            staff: $this->staff,
            purchase_amount: null,
            points: 500.0,
            image: null,
            note: 'Referral-only card',
            points_only: true,
        );

        expect($transaction->points)->toBe(0);
    });

    it('sets manual_points_override only when caller explicitly provides points', function () {
        $card = createPointsCapCard($this->club->id, $this->club->created_by, [
            'max_points_per_purchase' => 100000,
        ]);

        // Purchase mode with NO explicit points — server calculates
        $transaction = $this->service->addPurchase(
            member_identifier: $this->member->unique_identifier,
            card_identifier: $card->unique_identifier,
            staff: $this->staff,
            purchase_amount: 10.0,
            points: null,
            image: null,
            note: null,
            points_only: false,
        );

        expect($transaction->meta['manual_points_override'] ?? false)->toBeFalse();
    });

    it('treats null max_points_per_purchase as unlimited for purchase-amount mode', function () {
        $card = createPointsCapCard($this->club->id, $this->club->created_by, [
            'max_points_per_purchase' => null,
            'min_points_per_purchase' => null,
            'points_per_currency' => 100, // $10 purchase = 1000 points
        ]);

        // Purchase mode: calculatePoints() must not clamp to 0 when max is null
        $transaction = $this->service->addPurchase(
            member_identifier: $this->member->unique_identifier,
            card_identifier: $card->unique_identifier,
            staff: $this->staff,
            purchase_amount: 10.0,
            points: null,
            image: null,
            note: 'Purchase mode, unlimited card',
            points_only: false,
        );

        // Must be 1000, not 0
        expect($transaction->points)->toBe(1000);
    });

    it('enforces max as the absolute ceiling even when min exceeds max', function () {
        $card = createPointsCapCard($this->club->id, $this->club->created_by, [
            'max_points_per_purchase' => 0,
            'min_points_per_purchase' => 100, // Contradictory: min > max
        ]);

        $transaction = $this->service->addPurchase(
            member_identifier: $this->member->unique_identifier,
            card_identifier: $card->unique_identifier,
            staff: $this->staff,
            purchase_amount: null,
            points: 500.0,
            image: null,
            note: 'Max must win over min',
            points_only: true,
        );

        // Max=0 must be the final word, not min=100
        expect($transaction->points)->toBe(0);
    });
});

// ═══════════════════════════════════════════════════════════════════════════
// WEB STAFF FORM — EarnController
// ═══════════════════════════════════════════════════════════════════════════

describe('Points Cap — Web Staff Form', function () {

    beforeEach(function () {
        $this->club = Club::factory()->create();
        $this->staff = Staff::factory()->create([
            'club_id' => $this->club->id,
            'created_by' => $this->club->created_by,
        ]);
        $this->member = Member::factory()->create();

        $this->actingAs($this->staff, 'staff');
    });

    it('ignores tampered readonly points field for purchase-amount mode', function () {
        $card = createPointsCapCard($this->club->id, $this->club->created_by, [
            'max_points_per_purchase' => 1000,
            'points_per_currency' => 10, // $10 purchase = 100 points
        ]);

        // Simulate a tampered form: points_only=false but points=999999
        $response = $this->post(
            route('staff.earn.points.post', [
                'locale' => 'en-us',
                'member_identifier' => $this->member->unique_identifier,
                'card_identifier' => $card->unique_identifier,
            ]),
            [
                'purchase_amount' => 10.0,
                'points' => 999999, // Tampered value
                'points_only' => false,
                'note' => 'Tampered test',
            ]
        );

        $response->assertRedirect();

        // The transaction should use server-calculated points, not the tampered value
        $transaction = Transaction::where('member_id', $this->member->id)
            ->where('card_id', $card->id)
            ->where('event', 'staff_credited_points_for_purchase')
            ->firstOrFail();

        // Server calculates: $10 / $1 * 10 = 100 points, well under 1000 max
        expect($transaction->points)->toBeLessThanOrEqual(1000)
            ->and($transaction->points)->not->toBe(999999);
    });
});
