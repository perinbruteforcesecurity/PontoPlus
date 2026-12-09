<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Purpose:
 * Feature tests for the staff-specific access-denied experience.
 * Verifies that authenticated staff members who lack access to a card
 * resource see a tailored 403 page (not 401), and that authorized
 * staff still function normally.
 *
 * Coverage:
 * - Loyalty cards: earn, code generate
 * - Stamp cards: view transactions, add stamps, claim reward (GET + POST)
 * - Vouchers: transactions, redeem prefill, redeem POST
 * - Staff API: voucher redemption
 * - 404 for missing resources: loyalty, stamp, voucher
 * - Authorized access regression: all card types
 */

use App\Models\Card;
use App\Models\Club;
use App\Models\Member;
use App\Models\Partner;
use App\Models\Reward;
use App\Models\Staff;
use App\Models\StampCard;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// ─────────────────────────────────────────────────────────────────────────
// SHARED SETUP
// ─────────────────────────────────────────────────────────────────────────

beforeEach(function () {
    // Authorized context: staff belongs to clubA
    $this->partner = Partner::factory()->create();
    $this->clubA = Club::factory()->create();
    $this->staffA = Staff::factory()->create([
        'club_id' => $this->clubA->id,
        'created_by' => $this->partner->id,
    ]);
    $this->member = Member::factory()->create();

    // Unauthorized context: a different club
    $this->clubB = Club::factory()->create();
    $this->staffB = Staff::factory()->create([
        'club_id' => $this->clubB->id,
        'created_by' => $this->partner->id,
    ]);

    // Loyalty card belonging to clubA + partner
    $this->loyaltyCard = Card::factory()->create([
        'club_id' => $this->clubA->id,
        'created_by' => $this->partner->id,
        'is_active' => true,
    ]);

    // Stamp card belonging to clubA
    $this->stampCard = StampCard::factory()->create([
        'club_id' => $this->clubA->id,
        'stamps_required' => 10,
        'is_active' => true,
    ]);

    // Voucher belonging to clubA
    $this->voucher = Voucher::factory()->create([
        'club_id' => $this->clubA->id,
    ]);

    // Default locale for route generation
    $this->locale = 'en-us';
});

// ═══════════════════════════════════════════════════════════════════════
// LOYALTY CARD — UNAUTHORIZED STAFF → 403 TAILORED PAGE
// ═══════════════════════════════════════════════════════════════════════

it('returns 403 with staff access denied view when staff lacks loyalty card access (earn)', function () {
    $this->actingAs($this->staffB, 'staff');

    $response = $this->get(route('staff.earn.points', [
        'locale' => $this->locale,
        'member_identifier' => $this->member->unique_identifier,
        'card_identifier' => $this->loyaltyCard->unique_identifier,
    ]));

    $response->assertStatus(403);
    $response->assertViewIs('staff.errors.access-denied');
});

it('returns 403 JSON when staff lacks loyalty card access (API)', function () {
    $this->actingAs($this->staffB, 'staff');

    $response = $this->getJson(route('staff.earn.points', [
        'locale' => $this->locale,
        'member_identifier' => $this->member->unique_identifier,
        'card_identifier' => $this->loyaltyCard->unique_identifier,
    ]));

    $response->assertStatus(403);
    $response->assertJsonStructure(['message']);
});

it('returns 403 with staff access denied view when staff lacks loyalty card access (code generate)', function () {
    $this->actingAs($this->staffB, 'staff');

    $response = $this->get(route('staff.code.generate', [
        'locale' => $this->locale,
        'card_identifier' => $this->loyaltyCard->unique_identifier,
    ]));

    $response->assertStatus(403);
    $response->assertViewIs('staff.errors.access-denied');
});

// ═══════════════════════════════════════════════════════════════════════
// STAMP CARD — UNAUTHORIZED STAFF → 403 TAILORED PAGE
// ═══════════════════════════════════════════════════════════════════════

it('returns 403 with staff access denied view when staff lacks stamp card access (view)', function () {
    $this->actingAs($this->staffB, 'staff');

    $response = $this->get(route('staff.stamp.transactions', [
        'locale' => $this->locale,
        'member_identifier' => $this->member->unique_identifier,
        'stamp_card_id' => $this->stampCard->id,
    ]));

    $response->assertStatus(403);
    $response->assertViewIs('staff.errors.access-denied');
});

it('returns 403 with staff access denied view when staff lacks stamp card access (add)', function () {
    $this->actingAs($this->staffB, 'staff');

    $response = $this->get(route('staff.stamps.add.show', [
        'locale' => $this->locale,
        'member_identifier' => $this->member->unique_identifier,
        'stamp_card_id' => $this->stampCard->id,
    ]));

    $response->assertStatus(403);
    $response->assertViewIs('staff.errors.access-denied');
});

it('returns 403 with staff access denied view when staff lacks stamp card access (claim)', function () {
    $this->actingAs($this->staffB, 'staff');

    $response = $this->get(route('staff.stamps.claim.show', [
        'locale' => $this->locale,
        'member_identifier' => $this->member->unique_identifier,
        'stamp_card_id' => $this->stampCard->id,
    ]));

    $response->assertStatus(403);
    $response->assertViewIs('staff.errors.access-denied');
});

it('returns 403 when staff posts stamps for unauthorized stamp card', function () {
    $this->actingAs($this->staffB, 'staff');

    $this->withoutExceptionHandling()
        ->expectException(\App\Exceptions\StaffAccessDeniedException::class);

    $this->post(route('staff.stamps.add', ['locale' => $this->locale]), [
        'member_identifier' => $this->member->unique_identifier,
        'stamp_card_id' => $this->stampCard->id,
        'stamps' => 1,
    ]);
});

// ═══════════════════════════════════════════════════════════════════════
// VOUCHER — UNAUTHORIZED STAFF → 403 TAILORED PAGE
// ═══════════════════════════════════════════════════════════════════════

it('returns 403 with staff access denied view when staff lacks voucher access (transactions)', function () {
    $this->actingAs($this->staffB, 'staff');

    $response = $this->get(route('staff.voucher.transactions', [
        'locale' => $this->locale,
        'member_identifier' => $this->member->unique_identifier,
        'voucher_id' => $this->voucher->id,
    ]));

    $response->assertStatus(403);
    $response->assertViewIs('staff.errors.access-denied');
});

it('returns 403 with staff access denied view when staff lacks voucher access (redeem prefill)', function () {
    $this->actingAs($this->staffB, 'staff');

    $response = $this->get(route('staff.vouchers.redeem.show', [
        'locale' => $this->locale,
        'member_identifier' => $this->member->unique_identifier,
        'voucher_id' => $this->voucher->id,
    ]));

    $response->assertStatus(403);
    $response->assertViewIs('staff.errors.access-denied');
});

it('returns 403 when staff POSTs voucher redemption for unauthorized voucher', function () {
    $this->actingAs($this->staffB, 'staff');

    $response = $this->post(route('staff.vouchers.redeem.post', [
        'locale' => $this->locale,
    ]), [
        'voucher_id' => $this->voucher->id,
        'member_id' => $this->member->id,
    ]);

    $response->assertStatus(403);
    $response->assertViewIs('staff.errors.access-denied');
});

it('returns 403 JSON when staff POSTs voucher redemption via AJAX for unauthorized voucher', function () {
    $this->actingAs($this->staffB, 'staff');

    $response = $this->postJson(route('staff.vouchers.redeem.post', [
        'locale' => $this->locale,
    ]), [
        'voucher_id' => $this->voucher->id,
        'member_id' => $this->member->id,
    ]);

    $response->assertStatus(403);
    $response->assertJsonStructure(['message']);
});

it('voucher validate AJAX scopes to staff club and rejects out-of-club code', function () {
    $this->actingAs($this->staffB, 'staff');

    // Create a voucher in clubA — staffB is in clubB, so this code should not resolve
    $response = $this->postJson(route('staff.vouchers.validate', ['locale' => $this->locale]), [
        'code' => $this->voucher->code,
        'member_id' => $this->member->id,
    ]);

    $response->assertOk();
    $response->assertJson(['valid' => false]);
    // The service returns error_code 'invalid_code' because the voucher
    // is scoped to staffB's club (clubB) and this voucher belongs to clubA
    $response->assertJsonPath('error_code', 'invalid_code');
});

it('voucher validate AJAX finds code within staff own club', function () {
    $this->actingAs($this->staffA, 'staff');

    $response = $this->postJson(route('staff.vouchers.validate', ['locale' => $this->locale]), [
        'code' => $this->voucher->code,
        'member_id' => $this->member->id,
    ]);

    $response->assertOk();
    // Should find the voucher since staffA is in clubA, same as the voucher
    $response->assertJsonMissing(['error_code' => 'invalid_code']);
});

it('voucher validate AJAX ignores client-supplied club_id', function () {
    $this->actingAs($this->staffB, 'staff');

    // Even if client sends club_id matching the voucher's club, server
    // should derive from staff and reject
    $response = $this->postJson(route('staff.vouchers.validate', ['locale' => $this->locale]), [
        'code' => $this->voucher->code,
        'member_id' => $this->member->id,
        'club_id' => $this->clubA->id,  // Trying to impersonate clubA
    ]);

    $response->assertOk();
    $response->assertJson(['valid' => false]);
    $response->assertJsonPath('error_code', 'invalid_code');
});

// ═══════════════════════════════════════════════════════════════════════
// STAFF API — UNAUTHORIZED VOUCHER REDEMPTION → 403 JSON
// ═══════════════════════════════════════════════════════════════════════

it('returns 403 JSON via Staff API route when redeeming out-of-club voucher', function () {
    // Create a Sanctum token for staffB to use the staff_api guard
    $token = $this->staffB->createToken('test-token')->plainTextToken;

    $response = $this->withHeaders([
        'Authorization' => "Bearer {$token}",
    ])->postJson("/api/{$this->locale}/v1/staff/vouchers/{$this->voucher->id}/redeem", [
        'member_id' => (string) $this->member->id,
    ]);

    $response->assertStatus(403);
    $response->assertJsonStructure(['message']);
});

// ═══════════════════════════════════════════════════════════════════════
// AUTHORIZED STAFF — SHOULD STILL WORK (200 / redirect)
// ═══════════════════════════════════════════════════════════════════════

it('allows authorized staff to access loyalty card earn page', function () {
    $this->actingAs($this->staffA, 'staff');

    $response = $this->get(route('staff.earn.points', [
        'locale' => $this->locale,
        'member_identifier' => $this->member->unique_identifier,
        'card_identifier' => $this->loyaltyCard->unique_identifier,
    ]));

    $response->assertSuccessful();
});

it('allows authorized staff to access stamp card pages', function () {
    $this->actingAs($this->staffA, 'staff');

    $response = $this->get(route('staff.stamp.transactions', [
        'locale' => $this->locale,
        'member_identifier' => $this->member->unique_identifier,
        'stamp_card_id' => $this->stampCard->id,
    ]));

    $response->assertSuccessful();
});

it('allows authorized staff to access voucher transaction pages', function () {
    $this->actingAs($this->staffA, 'staff');

    $response = $this->get(route('staff.voucher.transactions', [
        'locale' => $this->locale,
        'member_identifier' => $this->member->unique_identifier,
        'voucher_id' => $this->voucher->id,
    ]));

    $response->assertSuccessful();
});

it('allows authorized staff to access voucher redeem prefill page', function () {
    $this->actingAs($this->staffA, 'staff');

    $response = $this->get(route('staff.vouchers.redeem.show', [
        'locale' => $this->locale,
        'member_identifier' => $this->member->unique_identifier,
        'voucher_id' => $this->voucher->id,
    ]));

    $response->assertSuccessful();
});

it('allows authorized staff to access code generation page', function () {
    $this->actingAs($this->staffA, 'staff');

    $response = $this->get(route('staff.code.generate', [
        'locale' => $this->locale,
        'card_identifier' => $this->loyaltyCard->unique_identifier,
    ]));

    $response->assertSuccessful();
});

// ═══════════════════════════════════════════════════════════════════════
// 404 STILL WORKS — Non-existent resources return 404
// ═══════════════════════════════════════════════════════════════════════

it('returns 404 for non-existent loyalty card', function () {
    $this->actingAs($this->staffA, 'staff');

    $response = $this->get(route('staff.earn.points', [
        'locale' => $this->locale,
        'member_identifier' => $this->member->unique_identifier,
        'card_identifier' => 'non-existent-card-id',
    ]));

    $response->assertStatus(404);
});

it('returns 404 for non-existent code generation card', function () {
    $this->actingAs($this->staffA, 'staff');

    $response = $this->get(route('staff.code.generate', [
        'locale' => $this->locale,
        'card_identifier' => 'non-existent-card-id',
    ]));

    $response->assertStatus(404);
});

it('returns 404 for non-existent stamp card', function () {
    $this->actingAs($this->staffA, 'staff');

    $response = $this->get(route('staff.stamp.transactions', [
        'locale' => $this->locale,
        'member_identifier' => $this->member->unique_identifier,
        'stamp_card_id' => 'non-existent-stamp-card-id',
    ]));

    $response->assertStatus(404);
});

it('returns 404 for non-existent stamp card (add stamps page)', function () {
    $this->actingAs($this->staffA, 'staff');

    $response = $this->get(route('staff.stamps.add.show', [
        'locale' => $this->locale,
        'member_identifier' => $this->member->unique_identifier,
        'stamp_card_id' => 'non-existent-stamp-card-id',
    ]));

    $response->assertStatus(404);
});

it('returns 404 for non-existent stamp card (claim page)', function () {
    $this->actingAs($this->staffA, 'staff');

    $response = $this->get(route('staff.stamps.claim.show', [
        'locale' => $this->locale,
        'member_identifier' => $this->member->unique_identifier,
        'stamp_card_id' => 'non-existent-stamp-card-id',
    ]));

    $response->assertStatus(404);
});

it('returns 404 for non-existent member on stamp card page', function () {
    $this->actingAs($this->staffA, 'staff');

    $response = $this->get(route('staff.stamp.transactions', [
        'locale' => $this->locale,
        'member_identifier' => 'non-existent-member',
        'stamp_card_id' => $this->stampCard->id,
    ]));

    $response->assertStatus(404);
});

it('returns 404 for non-existent voucher transaction page', function () {
    $this->actingAs($this->staffA, 'staff');

    $response = $this->get(route('staff.voucher.transactions', [
        'locale' => $this->locale,
        'member_identifier' => $this->member->unique_identifier,
        'voucher_id' => 'non-existent-voucher-id',
    ]));

    $response->assertStatus(404);
});

it('returns 404 for non-existent voucher redeem prefill page', function () {
    $this->actingAs($this->staffA, 'staff');

    $response = $this->get(route('staff.vouchers.redeem.show', [
        'locale' => $this->locale,
        'member_identifier' => $this->member->unique_identifier,
        'voucher_id' => 'non-existent-voucher-id',
    ]));

    $response->assertStatus(404);
});
