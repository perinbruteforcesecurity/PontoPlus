<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Tests for PartnerTransactionController staffId validation.
 *
 * Covers the staffId validation contract: UUID strings must be accepted,
 * numeric-only values must be rejected. Uses Sanctum token auth matching
 * the partner_api guard.
 */

use App\Models\Partner;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Create an authenticated partner and return the Sanctum token.
 */
function createPartnerWithToken(): array
{
    $partner = Partner::factory()->create([
        'is_active' => true,
    ]);

    $token = $partner->createToken('test-token')->plainTextToken;

    return [$partner, $token];
}

/**
 * Build the transaction URL for a given endpoint type.
 */
function partnerTransactionUrl(string $type, string $cardUID = '123-456-789-012', string $memberUID = '987-654-321-098'): string
{
    return "/api/en-us/v1/partner/cards/{$cardUID}/{$memberUID}/transactions/{$type}";
}

// ---------------------------------------------------------------------------
// Purchase endpoint — staffId validation
// ---------------------------------------------------------------------------

describe('Partner purchase endpoint — staffId validation', function () {

    it('accepts a UUID staffId without validation error', function () {
        [$partner, $token] = createPartnerWithToken();

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(partnerTransactionUrl('purchases'), [
            'purchase_amount' => 25.50,
            'staffId' => '019b8d48-97df-7177-8aa0-57f2107a8eb4',
        ]);

        // Should not get a 422 for staffId — may get 404 (card/staff not found) which is fine
        expect($response->status())->not->toBe(422);
    });

    it('rejects a numeric-only staffId', function () {
        [$partner, $token] = createPartnerWithToken();

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(partnerTransactionUrl('purchases'), [
            'purchase_amount' => 25.50,
            'staffId' => '50510833641460081',
        ]);

        $response->assertStatus(422);
        $response->assertJsonStructure(['errors' => ['staffId']]);
    });

    it('rejects a missing staffId', function () {
        [$partner, $token] = createPartnerWithToken();

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(partnerTransactionUrl('purchases'), [
            'purchase_amount' => 25.50,
        ]);

        $response->assertStatus(422);
        $response->assertJsonStructure(['errors' => ['staffId']]);
    });
});

// ---------------------------------------------------------------------------
// Points endpoint — staffId validation
// ---------------------------------------------------------------------------

describe('Partner points endpoint — staffId validation', function () {

    it('accepts a UUID staffId without validation error', function () {
        [$partner, $token] = createPartnerWithToken();

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(partnerTransactionUrl('points'), [
            'points' => 100,
            'staffId' => '019b8d48-97df-7177-8aa0-57f2107a8eb4',
        ]);

        // Should not get a 422 for staffId
        expect($response->status())->not->toBe(422);
    });

    it('rejects a numeric-only staffId', function () {
        [$partner, $token] = createPartnerWithToken();

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(partnerTransactionUrl('points'), [
            'points' => 100,
            'staffId' => '50510833641460081',
        ]);

        $response->assertStatus(422);
        $response->assertJsonStructure(['errors' => ['staffId']]);
    });

    it('rejects a missing staffId', function () {
        [$partner, $token] = createPartnerWithToken();

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
        ])->postJson(partnerTransactionUrl('points'), [
            'points' => 100,
        ]);

        $response->assertStatus(422);
        $response->assertJsonStructure(['errors' => ['staffId']]);
    });
});
