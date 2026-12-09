<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Google Wallet JWT Tests
 *
 * Verifies JWT payload structure: ID-only references, correct keys per type,
 * and RS256 signature requirement.
 */

use App\Services\GoogleWalletService;

// ═══════════════════════════════════════════════════════════════════════════
// JWT PAYLOAD STRUCTURE
// ═══════════════════════════════════════════════════════════════════════════

it('buildJwtPayload uses loyaltyObjects key for loyalty type', function () {
    $reflection = new ReflectionClass(GoogleWalletService::class);
    $method = $reflection->getMethod('buildJwtPayload');
    $method->setAccessible(true);

    $service = $reflection->newInstanceWithoutConstructor();

    $payload = $method->invoke($service, 'test-object-id', 'loyalty');

    expect($payload)->toHaveKey('loyaltyObjects');
    expect($payload['loyaltyObjects'])->toBeArray();
    expect($payload['loyaltyObjects'][0])->toHaveKey('id');
    expect($payload['loyaltyObjects'][0]['id'])->toBe('test-object-id');
});

it('buildJwtPayload uses genericObjects key for stamp type', function () {
    $reflection = new ReflectionClass(GoogleWalletService::class);
    $method = $reflection->getMethod('buildJwtPayload');
    $method->setAccessible(true);

    $service = $reflection->newInstanceWithoutConstructor();

    $payload = $method->invoke($service, 'test-object-id', 'stamp');

    expect($payload)->toHaveKey('genericObjects');
    expect($payload['genericObjects'][0]['id'])->toBe('test-object-id');
});

it('buildJwtPayload uses offerObjects key for offer type', function () {
    $reflection = new ReflectionClass(GoogleWalletService::class);
    $method = $reflection->getMethod('buildJwtPayload');
    $method->setAccessible(true);

    $service = $reflection->newInstanceWithoutConstructor();

    $payload = $method->invoke($service, 'test-object-id', 'offer');

    expect($payload)->toHaveKey('offerObjects');
    expect($payload['offerObjects'][0]['id'])->toBe('test-object-id');
});

it('buildJwtPayload uses ID-only references (no full object data)', function () {
    $reflection = new ReflectionClass(GoogleWalletService::class);
    $method = $reflection->getMethod('buildJwtPayload');
    $method->setAccessible(true);

    $service = $reflection->newInstanceWithoutConstructor();

    $payload = $method->invoke($service, 'test-object-id', 'loyalty');

    // Each object in the array should ONLY have 'id' — no classId, no state, no data
    $objectRef = $payload['loyaltyObjects'][0];
    expect(array_keys($objectRef))->toBe(['id']);
});

// ═══════════════════════════════════════════════════════════════════════════
// JWT URL LENGTH REGRESSION GUARDS
//
// Google recommends save URLs stay under ~1800 characters. These tests
// exist to fail loudly if a future change embeds class/object definitions
// into the JWT instead of keeping it ID-only.
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Helper: create a GoogleWalletService with stubbed credentials for JWT signing.
 * Uses an ephemeral RSA-256 key so no real Google credentials are needed.
 */
function createJwtTestService(): GoogleWalletService
{
    $rsaKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($rsaKey, $privateKeyPem);

    $reflection = new ReflectionClass(GoogleWalletService::class);
    $service = $reflection->newInstanceWithoutConstructor();

    // Stub the private 'credentials' property
    $credsProp = $reflection->getProperty('credentials');
    $credsProp->setAccessible(true);
    $credsProp->setValue($service, [
        'client_email' => 'test@test-project.iam.gserviceaccount.com',
        'private_key'  => $privateKeyPem,
    ]);

    // Stub the private 'issuerId' property
    $issuerProp = $reflection->getProperty('issuerId');
    $issuerProp->setAccessible(true);
    $issuerProp->setValue($service, '1234567890');

    // Set origins config (used in JWT payload)
    config(['integrations.google_wallet.origins' => ['https://example.com']]);

    return $service;
}

it('generates a save URL under 1800 characters with a normal object ID', function () {
    $service = createJwtTestService();

    $url = $service->generateSaveUrl('1234567890.abcd1234.loyalty.efgh56789012.ijkl12345678', 'loyalty');

    expect(strlen($url))->toBeLessThan(1800);
    expect($url)->toStartWith('https://pay.google.com/gp/v/save/');
});

it('generates a save URL under 1800 characters with maximum-length IDs', function () {
    $service = createJwtTestService();

    // Build a maximum-length object ID per the documented convention:
    // {issuerId}.{partner8}.{type}.{model12}.{member12}
    $maxIssuerId = '1234567890';    // typical issuer ID
    $maxPartner  = 'abcdefgh';      // 8-char partner UUID prefix
    $maxType     = 'loyalty';       // longest type name
    $maxModel    = 'abcdef123456';  // 12-char model UUID prefix
    $maxMember   = 'ghijkl789012';  // 12-char member UUID prefix

    $objectId = "{$maxIssuerId}.{$maxPartner}.{$maxType}.{$maxModel}.{$maxMember}";

    $url = $service->generateSaveUrl($objectId, 'loyalty');

    expect(strlen($url))->toBeLessThan(1800);
    expect($url)->toStartWith('https://pay.google.com/gp/v/save/');
});
