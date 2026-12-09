<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Tests for PartnerTransactionController::deductPoints.
 *
 * Covers: validation, authorization, FIFO deduction, insufficient points,
 * cross-partner denial, optional staffId handling, and race condition safety.
 */

use App\Models\Card;
use App\Models\Club;
use App\Models\Member;
use App\Models\Partner;
use App\Models\Staff;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * Set up a full partner → club → card → member → credit transactions chain.
 * Returns all entities needed for deduction testing.
 */
function setupDeductionScenario(int $initialPoints = 1000): array
{
    $partner = Partner::factory()->create(['is_active' => true]);
    $token = $partner->createToken('test-token')->plainTextToken;

    $club = Club::factory()->create([
        'created_by' => $partner->id,
        'is_active' => true,
    ]);

    $card = Card::factory()->create([
        'club_id' => $club->id,
        'created_by' => $partner->id,
        'is_active' => true,
        'currency' => 'USD',
        'points_per_currency' => 1,
        'points_expiration_months' => 12,
    ]);

    $member = Member::factory()->create(['is_active' => true]);

    // Seed a credit transaction so the member has a balance
    if ($initialPoints > 0) {
        Transaction::create([
            'staff_id' => null,
            'member_id' => $member->id,
            'card_id' => $card->id,
            'partner_name' => $partner->name,
            'partner_email' => $partner->email,
            'staff_name' => 'System',
            'card_title' => $card->getTranslations('head'),
            'currency' => 'USD',
            'points_per_currency' => 1,
            'event' => 'staff_credited_points',
            'points' => $initialPoints,
            'points_used' => 0,
            'expires_at' => Carbon::now()->addYear(),
            'created_by' => $partner->id,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    }

    return compact('partner', 'token', 'club', 'card', 'member');
}

function deductionUrl(Card $card, Member $member): string
{
    return "/api/en-us/v1/partner/cards/{$card->unique_identifier}/{$member->unique_identifier}/transactions/deductions";
}

// ---------------------------------------------------------------------------
// Happy path
// ---------------------------------------------------------------------------

describe('Partner deduct points — happy path', function () {

    it('deducts points with valid data', function () {
        ['token' => $token, 'card' => $card, 'member' => $member] = setupDeductionScenario(1000);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(deductionUrl($card, $member), [
            'points' => 500,
            'note' => 'Gift card redemption - $50 Amazon',
        ]);

        $response->assertStatus(200);
        $response->assertJsonFragment([
            'message' => 'Points deducted successfully',
            'points_deducted' => 500,
            'new_balance' => 500,
        ]);
        expect($response->json('transaction'))->not->toBeNull();
    });

    it('deducts exact full balance', function () {
        ['token' => $token, 'card' => $card, 'member' => $member] = setupDeductionScenario(300);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(deductionUrl($card, $member), [
            'points' => 300,
            'note' => 'Full balance redemption',
        ]);

        $response->assertStatus(200);
        $response->assertJsonFragment([
            'new_balance' => 0,
            'points_deducted' => 300,
        ]);
    });

    it('stores optional reference on the transaction', function () {
        ['token' => $token, 'card' => $card, 'member' => $member] = setupDeductionScenario(1000);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(deductionUrl($card, $member), [
            'points' => 100,
            'note' => 'External reward',
            'reference' => 'giftcard:order:12345',
        ]);

        $response->assertStatus(200);

        $txnId = $response->json('transaction.id');
        $txn = Transaction::find($txnId);
        expect($txn->external_reference)->toBe('giftcard:order:12345');
    });

    it('creates a transaction with event partner_deducted_points', function () {
        ['token' => $token, 'card' => $card, 'member' => $member] = setupDeductionScenario(1000);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(deductionUrl($card, $member), [
            'points' => 200,
            'note' => 'Manual adjustment',
        ]);

        $response->assertStatus(200);

        $txnId = $response->json('transaction.id');
        $txn = Transaction::find($txnId);
        expect($txn->event)->toBe('partner_deducted_points');
        expect($txn->points)->toBe(-200);
    });
});

// ---------------------------------------------------------------------------
// staffId handling
// ---------------------------------------------------------------------------

describe('Partner deduct points — staffId', function () {

    it('records staff when valid staffId is provided', function () {
        ['partner' => $partner, 'token' => $token, 'club' => $club, 'card' => $card, 'member' => $member] = setupDeductionScenario(1000);

        $staff = Staff::factory()->create([
            'club_id' => $club->id,
            'created_by' => $partner->id,
            'is_active' => true,
        ]);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(deductionUrl($card, $member), [
            'points' => 100,
            'note' => 'Staff-attributed deduction',
            'staffId' => $staff->id,
        ]);

        $response->assertStatus(200);

        $txnId = $response->json('transaction.id');
        $txn = Transaction::find($txnId);
        expect($txn->staff_id)->toBe($staff->id);
        expect($txn->staff_name)->toBe($staff->name);
    });

    it('attributes to Partner when staffId is omitted', function () {
        ['token' => $token, 'card' => $card, 'member' => $member] = setupDeductionScenario(1000);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(deductionUrl($card, $member), [
            'points' => 100,
            'note' => 'Partner-attributed deduction',
        ]);

        $response->assertStatus(200);

        $txnId = $response->json('transaction.id');
        $txn = Transaction::find($txnId);
        expect($txn->staff_id)->toBeNull();
        expect($txn->staff_name)->toBe('Partner');
    });

    it('rejects staffId from a different partner', function () {
        ['token' => $token, 'card' => $card, 'member' => $member] = setupDeductionScenario(1000);

        // Create a staff belonging to a different partner/club
        $otherPartner = Partner::factory()->create(['is_active' => true]);
        $otherClub = Club::factory()->create([
            'created_by' => $otherPartner->id,
            'is_active' => true,
        ]);
        $otherStaff = Staff::factory()->create([
            'club_id' => $otherClub->id,
            'created_by' => $otherPartner->id,
            'is_active' => true,
        ]);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(deductionUrl($card, $member), [
            'points' => 100,
            'note' => 'Should fail - wrong staff',
            'staffId' => $otherStaff->id,
        ]);

        $response->assertStatus(404);
    });
});

// ---------------------------------------------------------------------------
// Validation
// ---------------------------------------------------------------------------

describe('Partner deduct points — validation', function () {

    it('rejects zero points', function () {
        ['token' => $token, 'card' => $card, 'member' => $member] = setupDeductionScenario(1000);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(deductionUrl($card, $member), [
            'points' => 0,
            'note' => 'Should fail',
        ]);

        $response->assertStatus(422);
        $response->assertJsonStructure(['errors' => ['points']]);
    });

    it('rejects negative points', function () {
        ['token' => $token, 'card' => $card, 'member' => $member] = setupDeductionScenario(1000);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(deductionUrl($card, $member), [
            'points' => -50,
            'note' => 'Should fail',
        ]);

        $response->assertStatus(422);
        $response->assertJsonStructure(['errors' => ['points']]);
    });

    it('rejects missing note', function () {
        ['token' => $token, 'card' => $card, 'member' => $member] = setupDeductionScenario(1000);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(deductionUrl($card, $member), [
            'points' => 100,
        ]);

        $response->assertStatus(422);
        $response->assertJsonStructure(['errors' => ['note']]);
    });

    it('rejects missing points', function () {
        ['token' => $token, 'card' => $card, 'member' => $member] = setupDeductionScenario(1000);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(deductionUrl($card, $member), [
            'note' => 'No points provided',
        ]);

        $response->assertStatus(422);
        $response->assertJsonStructure(['errors' => ['points']]);
    });
});

// ---------------------------------------------------------------------------
// Insufficient points
// ---------------------------------------------------------------------------

describe('Partner deduct points — insufficient balance', function () {

    it('returns 422 when deducting more than available balance', function () {
        ['token' => $token, 'card' => $card, 'member' => $member] = setupDeductionScenario(100);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(deductionUrl($card, $member), [
            'points' => 500,
            'note' => 'Should fail - insufficient points',
        ]);

        $response->assertStatus(422);
        expect($response->json('message'))->toContain('Insufficient points');
    });

    it('returns 422 when member has zero balance', function () {
        ['token' => $token, 'card' => $card, 'member' => $member] = setupDeductionScenario(0);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(deductionUrl($card, $member), [
            'points' => 1,
            'note' => 'Should fail - zero balance',
        ]);

        $response->assertStatus(422);
        expect($response->json('message'))->toContain('Insufficient points');
    });
});

// ---------------------------------------------------------------------------
// Authorization
// ---------------------------------------------------------------------------

describe('Partner deduct points — authorization', function () {

    it('returns 401 for unauthenticated request', function () {
        ['card' => $card, 'member' => $member] = setupDeductionScenario(1000);

        $response = $this->postJson(deductionUrl($card, $member), [
            'points' => 100,
            'note' => 'Should fail - no auth',
        ]);

        $response->assertStatus(401);
    });

    it('returns 404 when Partner B tries to deduct from Partner A card', function () {
        // Set up Partner A with a card and balance
        ['card' => $cardA, 'member' => $member] = setupDeductionScenario(1000);

        // Set up Partner B (different partner)
        $partnerB = Partner::factory()->create(['is_active' => true]);
        $tokenB = $partnerB->createToken('test-token-b')->plainTextToken;

        // Partner B tries to deduct from Partner A's card
        $response = $this->withHeaders([
            'Authorization' => "Bearer {$tokenB}",
        ])->postJson(deductionUrl($cardA, $member), [
            'points' => 100,
            'note' => 'Cross-partner attack',
        ]);

        $response->assertStatus(404);
        expect($response->json('error'))->toBe('Card not found');
    });
});

// ---------------------------------------------------------------------------
// FIFO deduction
// ---------------------------------------------------------------------------

describe('Partner deduct points — FIFO order', function () {

    it('consumes points from oldest transactions first', function () {
        $partner = Partner::factory()->create(['is_active' => true]);
        $token = $partner->createToken('test-token')->plainTextToken;

        $club = Club::factory()->create([
            'created_by' => $partner->id,
            'is_active' => true,
        ]);

        $card = Card::factory()->create([
            'club_id' => $club->id,
            'created_by' => $partner->id,
            'is_active' => true,
            'currency' => 'USD',
            'points_per_currency' => 1,
            'points_expiration_months' => 12,
        ]);

        $member = Member::factory()->create(['is_active' => true]);

        // Create two credit transactions with different dates
        $txnOld = Transaction::create([
            'staff_id' => null,
            'member_id' => $member->id,
            'card_id' => $card->id,
            'partner_name' => $partner->name,
            'partner_email' => $partner->email,
            'staff_name' => 'System',
            'card_title' => $card->getTranslations('head'),
            'currency' => 'USD',
            'points_per_currency' => 1,
            'event' => 'staff_credited_points',
            'points' => 200,
            'points_used' => 0,
            'expires_at' => Carbon::now()->addYear(),
            'created_by' => $partner->id,
            'created_at' => Carbon::now()->subDays(10),
            'updated_at' => Carbon::now()->subDays(10),
        ]);

        $txnNew = Transaction::create([
            'staff_id' => null,
            'member_id' => $member->id,
            'card_id' => $card->id,
            'partner_name' => $partner->name,
            'partner_email' => $partner->email,
            'staff_name' => 'System',
            'card_title' => $card->getTranslations('head'),
            'currency' => 'USD',
            'points_per_currency' => 1,
            'event' => 'staff_credited_points',
            'points' => 300,
            'points_used' => 0,
            'expires_at' => Carbon::now()->addYear(),
            'created_by' => $partner->id,
            'created_at' => Carbon::now()->subDays(5),
            'updated_at' => Carbon::now()->subDays(5),
        ]);

        // Deduct 250 points — should consume all 200 from old + 50 from new
        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(deductionUrl($card, $member), [
            'points' => 250,
            'note' => 'FIFO test',
        ]);

        $response->assertStatus(200);

        $txnOld->refresh();
        $txnNew->refresh();

        expect($txnOld->points_used)->toBe(200); // fully consumed
        expect($txnNew->points_used)->toBe(50);  // partially consumed
    });
});

// ---------------------------------------------------------------------------
// Transaction history visibility
// ---------------------------------------------------------------------------

describe('Partner deduct points — transaction history', function () {

    it('appears in member transaction history', function () {
        ['token' => $token, 'card' => $card, 'member' => $member] = setupDeductionScenario(1000);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(deductionUrl($card, $member), [
            'points' => 150,
            'note' => 'History test',
        ]);

        $response->assertStatus(200);

        $transactions = Transaction::where('member_id', $member->id)
            ->where('card_id', $card->id)
            ->where('event', 'partner_deducted_points')
            ->get();

        expect($transactions)->toHaveCount(1);
        expect($transactions->first()->points)->toBe(-150);
        expect($transactions->first()->note)->toBe('History test');
    });
});

// ---------------------------------------------------------------------------
// Concurrent deductions
// ---------------------------------------------------------------------------

describe('Partner deduct points — concurrent safety', function () {

    it('prevents overdraw from concurrent deductions', function () {
        ['partner' => $partner, 'token' => $token, 'card' => $card, 'member' => $member] = setupDeductionScenario(100);

        // Both try to deduct 100 points (only one should succeed)
        $results = [];
        for ($i = 0; $i < 2; $i++) {
            $results[] = $this->withHeaders([
                'Authorization' => "Bearer {$token}",
            ])->postJson(deductionUrl($card, $member), [
                'points' => 100,
                'note' => "Concurrent deduction attempt {$i}",
            ]);
        }

        $successes = collect($results)->filter(fn ($r) => $r->status() === 200)->count();
        $failures = collect($results)->filter(fn ($r) => $r->status() === 422)->count();

        // With SQLite, sequential execution means first succeeds, second fails
        expect($successes)->toBe(1);
        expect($failures)->toBe(1);

        // Balance should be exactly 0
        $card->refresh();
        $finalBalance = $card->getMemberBalance($member);
        expect($finalBalance)->toBe(0);
    });
});

// ---------------------------------------------------------------------------
// Tier immunity
// ---------------------------------------------------------------------------

describe('Partner deduct points — tier behavior', function () {

    it('does not change tier qualifying points after deduction', function () {
        ['partner' => $partner, 'token' => $token, 'club' => $club, 'card' => $card, 'member' => $member] = setupDeductionScenario(1000);

        // Record qualifying stats before deduction
        $tierService = app(\App\Services\TierService::class);
        $statsBefore = $tierService->getQualifyingStats($member, $club);

        // Deduct 500 points
        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(deductionUrl($card, $member), [
            'points' => 500,
            'note' => 'Tier test deduction',
        ]);

        $response->assertStatus(200);

        // Qualifying stats should be unchanged because tiers only count positive transactions
        $statsAfter = $tierService->getQualifyingStats($member, $club);
        expect($statsAfter['lifetime_points'])->toBe($statsBefore['lifetime_points']);
    });
});

// ---------------------------------------------------------------------------
// Event label integration
// ---------------------------------------------------------------------------

describe('Partner deduct points — event label', function () {

    it('has a translation label in en_US', function () {
        $label = trans('common.partner_deducted_points', [], 'en_US');
        expect($label)->toBe('Points Deducted');
    });

    it('does not fall back to generic Transaction label', function () {
        $key = 'common.partner_deducted_points';
        $label = trans($key);
        // If the key exists, trans() returns the translation, not the key itself
        expect($label)->not->toBe($key);
        expect($label)->not->toBe('Transaction');
    });
});
