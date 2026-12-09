<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Purpose:
 * Verifies that max_points_per_purchase is enforced on Agent API
 * transaction endpoints, including the manual override path.
 *
 * Complements HardeningTest.php — those tests verify the override
 * contract works within limits; these verify the ceiling is enforced.
 */

use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

require_once __DIR__ . '/../Helpers.php';

describe('Agent Points Cap', function () {

    it('clamps manual points override above max_points_per_purchase', function () {
        [$partner, $key] = createAgentPartner(['scopes' => ['write:transactions']]);
        $club = createAgentClub($partner->id);
        $card = createAgentCard($partner->id, $club->id, [
            'initial_bonus_points' => 0,
            'max_points_per_purchase' => 1000,
        ]);
        $member = createAgentMember();

        $response = $this->postJson('/api/agent/v1/partner/transactions/purchase', [
            'card_id' => $card->id,
            'member_identifier' => $member->id,
            'purchase_amount' => 50.00,
            'points' => 200000, // Way above max
        ], agentHeaders($key->raw_key));

        $response->assertStatus(201);

        $transaction = Transaction::where('member_id', $member->id)
            ->where('card_id', $card->id)
            ->where('event', 'staff_credited_points_for_purchase')
            ->firstOrFail();

        expect($transaction->points)->toBeLessThanOrEqual(1000);
    });

    it('allows manual points override within max_points_per_purchase', function () {
        [$partner, $key] = createAgentPartner(['scopes' => ['write:transactions']]);
        $club = createAgentClub($partner->id);
        $card = createAgentCard($partner->id, $club->id, [
            'initial_bonus_points' => 0,
            'max_points_per_purchase' => 100000,
        ]);
        $member = createAgentMember();

        // Same scenario as HardeningTest — 42 points override with $10 purchase
        $response = $this->postJson('/api/agent/v1/partner/transactions/purchase', [
            'card_id' => $card->id,
            'member_identifier' => $member->id,
            'purchase_amount' => 10.00,
            'points' => 42,
        ], agentHeaders($key->raw_key));

        $response->assertStatus(201)
            ->assertJsonPath('data.points_awarded', 42);

        $transaction = Transaction::where('member_id', $member->id)
            ->where('card_id', $card->id)
            ->where('event', 'staff_credited_points_for_purchase')
            ->firstOrFail();

        expect($transaction->points)->toBe(42)
            ->and($transaction->meta['manual_points_override'] ?? false)->toBeTrue();
    });

    it('clamps system purchase points to max when purchase amount generates above max', function () {
        [$partner, $key] = createAgentPartner(['scopes' => ['write:transactions']]);
        $club = createAgentClub($partner->id);
        $card = createAgentCard($partner->id, $club->id, [
            'initial_bonus_points' => 0,
            'max_points_per_purchase' => 500,
            'points_per_currency' => 100, // $100 = 10,000 points unclamped
        ]);
        $member = createAgentMember();

        $response = $this->postJson('/api/agent/v1/partner/transactions/purchase', [
            'card_id' => $card->id,
            'member_identifier' => $member->id,
            'purchase_amount' => 100.00,
        ], agentHeaders($key->raw_key));

        $response->assertStatus(201);

        $transaction = Transaction::where('member_id', $member->id)
            ->where('card_id', $card->id)
            ->where('event', 'staff_credited_points_for_purchase')
            ->firstOrFail();

        expect($transaction->points)->toBeLessThanOrEqual(500);
    });

    it('treats null max_points_per_purchase as unlimited for agent purchases', function () {
        [$partner, $key] = createAgentPartner(['scopes' => ['write:transactions']]);
        $club = createAgentClub($partner->id);
        $card = createAgentCard($partner->id, $club->id, [
            'initial_bonus_points' => 0,
            'max_points_per_purchase' => null,
            'min_points_per_purchase' => null,
        ]);
        $member = createAgentMember();

        $response = $this->postJson('/api/agent/v1/partner/transactions/purchase', [
            'card_id' => $card->id,
            'member_identifier' => $member->id,
            'points' => 999999,
        ], agentHeaders($key->raw_key));

        $response->assertStatus(201)
            ->assertJsonPath('data.points_awarded', 999999);
    });

    it('treats null max_points_per_purchase as unlimited for agent purchase-amount mode', function () {
        [$partner, $key] = createAgentPartner(['scopes' => ['write:transactions']]);
        $club = createAgentClub($partner->id);
        $card = createAgentCard($partner->id, $club->id, [
            'initial_bonus_points' => 0,
            'max_points_per_purchase' => null,
            'min_points_per_purchase' => null,
            'points_per_currency' => 100, // $10 purchase = 1000 points
        ]);
        $member = createAgentMember();

        // Purchase-amount mode (no explicit points) — calculatePoints() must not clamp to 0
        $response = $this->postJson('/api/agent/v1/partner/transactions/purchase', [
            'card_id' => $card->id,
            'member_identifier' => $member->id,
            'purchase_amount' => 10.00,
        ], agentHeaders($key->raw_key));

        $response->assertStatus(201);

        $transaction = Transaction::where('member_id', $member->id)
            ->where('card_id', $card->id)
            ->where('event', 'staff_credited_points_for_purchase')
            ->firstOrFail();

        // Must be 1000, not 0
        expect($transaction->points)->toBe(1000);
    });
});
