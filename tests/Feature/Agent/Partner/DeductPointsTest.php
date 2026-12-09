<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Agent API: Points Deduction Endpoint Tests
 *
 * Tests the POST /api/agent/v1/partner/transactions/deduct endpoint.
 * Mirrors the REST API deduction tests in Partner/PartnerDeductPointsTest.php
 * adapted for the agent API envelope and authentication model.
 */

use App\Models\Staff;
use App\Models\Transaction;
use App\Services\Card\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

require_once __DIR__ . '/../Helpers.php';

// ═════════════════════════════════════════════════════════════════════════════
// SETUP
// ═════════════════════════════════════════════════════════════════════════════

function seedDeductionScenario(int $initialPoints = 500, array $keyOverrides = []): array
{
    [$partner, $agentKey] = createAgentPartner(
        array_merge(['scopes' => ['write:transactions']], $keyOverrides)
    );
    $club = createAgentClub($partner->id);
    $card = createAgentCard($partner->id, $club->id, [
        'points_expiration_months' => 12,
    ]);
    $member = createAgentMember();

    // Seed points via the service
    if ($initialPoints > 0) {
        $txService = app(TransactionService::class);
        $txService->addAgentPurchase(
            member: $member,
            card: $card,
            purchase_amount: null,
            points: $initialPoints,
            note: 'Seed points for deduction test',
        );
    }

    return [$partner, $agentKey, $card, $member];
}

// ═════════════════════════════════════════════════════════════════════════════
// HAPPY PATH
// ═════════════════════════════════════════════════════════════════════════════

describe('Deduction Happy Path', function () {
    it('deducts points and returns correct envelope', function () {
        [$partner, $key, $card, $member] = seedDeductionScenario(500);

        $response = $this->postJson('/api/agent/v1/partner/transactions/deduct', [
            'card_id' => $card->id,
            'member_identifier' => $member->email,
            'points' => 200,
            'note' => 'Gift card redemption',
        ], agentHeaders($key->raw_key));

        $response->assertStatus(200)
            ->assertJsonPath('error', false)
            ->assertJsonPath('data.points_deducted', 200)
            ->assertJsonPath('data.new_balance', 300)
            ->assertJsonPath('data.member_balance', 300)
            ->assertJsonPath('data.card_id', $card->id)
            ->assertJsonPath('data.member_id', $member->id);

        expect($response->json('data.transaction_id'))->not->toBeNull();
    });

    it('deducts full balance', function () {
        [$partner, $key, $card, $member] = seedDeductionScenario(100);

        $response = $this->postJson('/api/agent/v1/partner/transactions/deduct', [
            'card_id' => $card->id,
            'member_identifier' => $member->id,
            'points' => 100,
            'note' => 'Full balance deduction',
        ], agentHeaders($key->raw_key));

        $response->assertStatus(200)
            ->assertJsonPath('data.points_deducted', 100)
            ->assertJsonPath('data.new_balance', 0);
    });

    it('stores external reference on transaction', function () {
        [$partner, $key, $card, $member] = seedDeductionScenario(500);

        $this->postJson('/api/agent/v1/partner/transactions/deduct', [
            'card_id' => $card->id,
            'member_identifier' => $member->email,
            'points' => 50,
            'note' => 'External reward',
            'reference' => 'giftcard:order:99',
        ], agentHeaders($key->raw_key))->assertStatus(200);

        $tx = Transaction::where('event', 'partner_deducted_points')
            ->where('member_id', $member->id)
            ->latest()
            ->first();

        expect($tx->external_reference)->toBe('giftcard:order:99');
    });
});

// ═════════════════════════════════════════════════════════════════════════════
// STAFF DELEGATION
// ═════════════════════════════════════════════════════════════════════════════

describe('Deduction Staff Delegation', function () {
    it('attributes deduction to staff in the same club as the card', function () {
        [$partner, $key, $card, $member] = seedDeductionScenario(500);

        // Staff must be in the same club as the card for isRelatedToCard() to pass
        $staff = Staff::factory()->create([
            'created_by' => $partner->id,
            'club_id' => $card->club_id,
        ]);

        $response = $this->postJson('/api/agent/v1/partner/transactions/deduct', [
            'card_id' => $card->id,
            'member_identifier' => $member->email,
            'points' => 100,
            'note' => 'Staff deduction',
            'staff_id' => $staff->id,
        ], agentHeaders($key->raw_key));

        $response->assertStatus(200);

        $tx = Transaction::find($response->json('data.transaction_id'));
        expect($tx->staff_id)->toBe($staff->id);
    });

    it('rejects staff not belonging to partner', function () {
        [$partner, $key, $card, $member] = seedDeductionScenario(500);

        // Create staff for a different partner
        $otherPartner = \App\Models\Partner::factory()->create();
        $otherStaff = Staff::factory()->create([
            'created_by' => $otherPartner->id,
        ]);

        $response = $this->postJson('/api/agent/v1/partner/transactions/deduct', [
            'card_id' => $card->id,
            'member_identifier' => $member->email,
            'points' => 100,
            'note' => 'Cross-partner staff test',
            'staff_id' => $otherStaff->id,
        ], agentHeaders($key->raw_key));

        $response->assertStatus(404)
            ->assertJsonPath('code', 'NOT_FOUND');
    });

    it('rejects same-partner staff assigned to a different club', function () {
        [$partner, $key, $card, $member] = seedDeductionScenario(500);

        // Create a second club and assign staff to it (not the card's club)
        $otherClub = createAgentClub($partner->id);
        $wrongClubStaff = Staff::factory()->create([
            'created_by' => $partner->id,
            'club_id' => $otherClub->id,
        ]);

        $response = $this->postJson('/api/agent/v1/partner/transactions/deduct', [
            'card_id' => $card->id,
            'member_identifier' => $member->email,
            'points' => 100,
            'note' => 'Wrong club staff test',
            'staff_id' => $wrongClubStaff->id,
        ], agentHeaders($key->raw_key));

        $response->assertStatus(404)
            ->assertJsonPath('code', 'NOT_FOUND');
    });
});

// ═════════════════════════════════════════════════════════════════════════════
// VALIDATION
// ═════════════════════════════════════════════════════════════════════════════

describe('Deduction Validation', function () {
    it('requires all mandatory fields', function () {
        [$partner, $key, $card, $member] = seedDeductionScenario(500);

        $response = $this->postJson('/api/agent/v1/partner/transactions/deduct', [], agentHeaders($key->raw_key));

        $response->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED');
        $errors = $response->json('details.errors');
        expect($errors)->toHaveKeys(['card_id', 'member_identifier', 'points', 'note']);
    });

    it('rejects zero points', function () {
        [$partner, $key, $card, $member] = seedDeductionScenario(500);

        $response = $this->postJson('/api/agent/v1/partner/transactions/deduct', [
            'card_id' => $card->id,
            'member_identifier' => $member->email,
            'points' => 0,
            'note' => 'Zero points',
        ], agentHeaders($key->raw_key));

        $response->assertStatus(422);
    });

    it('rejects negative points', function () {
        [$partner, $key, $card, $member] = seedDeductionScenario(500);

        $response = $this->postJson('/api/agent/v1/partner/transactions/deduct', [
            'card_id' => $card->id,
            'member_identifier' => $member->email,
            'points' => -100,
            'note' => 'Negative points',
        ], agentHeaders($key->raw_key));

        $response->assertStatus(422);
    });
});

// ═════════════════════════════════════════════════════════════════════════════
// INSUFFICIENT BALANCE
// ═════════════════════════════════════════════════════════════════════════════

describe('Deduction Insufficient Balance', function () {
    it('rejects deduction exceeding balance', function () {
        [$partner, $key, $card, $member] = seedDeductionScenario(100);

        $response = $this->postJson('/api/agent/v1/partner/transactions/deduct', [
            'card_id' => $card->id,
            'member_identifier' => $member->email,
            'points' => 200,
            'note' => 'Over-deduction',
        ], agentHeaders($key->raw_key));

        $response->assertStatus(422)
            ->assertJsonPath('code', 'INSUFFICIENT_POINTS');
    });

    it('rejects deduction on zero balance', function () {
        [$partner, $key, $card, $member] = seedDeductionScenario(0);

        $response = $this->postJson('/api/agent/v1/partner/transactions/deduct', [
            'card_id' => $card->id,
            'member_identifier' => $member->email,
            'points' => 1,
            'note' => 'Zero balance deduction',
        ], agentHeaders($key->raw_key));

        $response->assertStatus(422)
            ->assertJsonPath('code', 'INSUFFICIENT_POINTS');
    });
});

// ═════════════════════════════════════════════════════════════════════════════
// AUTHORIZATION
// ═════════════════════════════════════════════════════════════════════════════

describe('Deduction Authorization', function () {
    it('rejects card not owned by partner', function () {
        [$partner, $key, $card, $member] = seedDeductionScenario(500);

        // Create a card owned by a different partner
        $otherPartner = \App\Models\Partner::factory()->create();
        $otherClub = createAgentClub($otherPartner->id);
        $otherCard = createAgentCard($otherPartner->id, $otherClub->id);

        $response = $this->postJson('/api/agent/v1/partner/transactions/deduct', [
            'card_id' => $otherCard->id,
            'member_identifier' => $member->email,
            'points' => 100,
            'note' => 'Cross-partner card test',
        ], agentHeaders($key->raw_key));

        $response->assertStatus(404)
            ->assertJsonPath('code', 'NOT_FOUND');
    });

    it('rejects inactive card', function () {
        [$partner, $key, $card, $member] = seedDeductionScenario(500);

        $card->update(['is_active' => false]);

        $response = $this->postJson('/api/agent/v1/partner/transactions/deduct', [
            'card_id' => $card->id,
            'member_identifier' => $member->email,
            'points' => 100,
            'note' => 'Inactive card test',
        ], agentHeaders($key->raw_key));

        $response->assertStatus(422)
            ->assertJsonPath('code', 'CARD_INACTIVE');
    });

    it('rejects unknown member identifier', function () {
        [$partner, $key, $card, $member] = seedDeductionScenario(500);

        $response = $this->postJson('/api/agent/v1/partner/transactions/deduct', [
            'card_id' => $card->id,
            'member_identifier' => 'nonexistent@example.com',
            'points' => 100,
            'note' => 'Unknown member test',
        ], agentHeaders($key->raw_key));

        $response->assertStatus(404)
            ->assertJsonPath('code', 'NOT_FOUND');
    });
});

// ═════════════════════════════════════════════════════════════════════════════
// TRANSACTION RECORD
// ═════════════════════════════════════════════════════════════════════════════

describe('Deduction Transaction Record', function () {
    it('creates partner_deducted_points event', function () {
        [$partner, $key, $card, $member] = seedDeductionScenario(500);

        $response = $this->postJson('/api/agent/v1/partner/transactions/deduct', [
            'card_id' => $card->id,
            'member_identifier' => $member->email,
            'points' => 150,
            'note' => 'Audit trail test',
        ], agentHeaders($key->raw_key));

        $response->assertStatus(200);

        $tx = Transaction::find($response->json('data.transaction_id'));
        expect($tx->event)->toBe('partner_deducted_points');
        expect($tx->points)->toBe(-150);
        expect($tx->note)->toBe('Audit trail test');
        expect($tx->card_id)->toBe($card->id);
        expect($tx->member_id)->toBe($member->id);
    });
});
