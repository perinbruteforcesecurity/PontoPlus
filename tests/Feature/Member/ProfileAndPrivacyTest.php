<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2026 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Purpose:
 * Feature tests for member profile fields (birthday, gender, phone)
 * and privacy operations (GDPR export, account deletion). Validates
 * that personal data is correctly saved, validated, exported, and
 * anonymized on deletion.
 *
 * Includes a production-path GET render test that loads the profile tab
 * with the phone component to detect MissingAttributeException under
 * strict Eloquent mode.
 */

use App\Models\Member;
use App\Http\Middleware\CheckIfInstalled;
use App\Http\Middleware\AutoAuthenticateAnonymousMember;
use App\Http\Middleware\CheckMemberRole;
use App\Http\Middleware\SetDefaultLocaleForUrls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Set locale default for URL generation (routes are prefixed with {locale})
    URL::defaults(['locale' => 'en-us']);

    // Bypass infrastructure middleware not needed for unit testing the profile/privacy logic
    $this->withoutMiddleware([
        CheckIfInstalled::class,
        AutoAuthenticateAnonymousMember::class,
        CheckMemberRole::class,
        SetDefaultLocaleForUrls::class,
    ]);
});

// ─────────────────────────────────────────────────────────────────
// Helper: Set up an OTP-verified session for a member guard
// ─────────────────────────────────────────────────────────────────

function setOtpSession(string $token = 'test-otp-token'): string
{
    session(['otp_verified_member_profile_update' => $token]);

    return $token;
}

// ─────────────────────────────────────────────────────────────────
// Profile Render – GET the edit page (production crash path)
// ─────────────────────────────────────────────────────────────────

it('renders the profile edit page without MissingAttributeException', function () {
    $member = Member::factory()->create([
        'phone' => '612345678',
        'phone_prefix' => '31',
        'phone_country' => 'NL',
        'phone_e164' => '+31612345678',
    ]);

    $response = $this->actingAs($member, 'member')
        ->get(route('member.data.edit', ['name' => 'account', 'id' => $member->id]));

    $response->assertOk();
    $response->assertSee('612345678');
});

it('renders the profile edit page with empty phone fields', function () {
    $member = Member::factory()->create();

    $response = $this->actingAs($member, 'member')
        ->get(route('member.data.edit', ['name' => 'account', 'id' => $member->id]));

    $response->assertOk();
});

// ─────────────────────────────────────────────────────────────────
// Profile Update – Saving valid birthday, gender, and phone
// ─────────────────────────────────────────────────────────────────

it('saves birthday and gender when profile is updated', function () {
    $member = Member::factory()->create();
    $token = setOtpSession();

    $this->actingAs($member, 'member')
        ->post(route('member.data.edit.post', ['name' => 'account', 'id' => $member->id]), [
            'name' => $member->name,
            'email' => $member->email,
            'locale' => $member->locale,
            'time_zone' => $member->time_zone,
            'birthday' => '1990-06-15',
            'gender' => 2,
            'otp_verification_token' => $token,
        ]);

    $member->refresh();

    expect($member->birthday->toDateString())->toBe('1990-06-15')
        ->and($member->gender)->toBe(2);
});

it('saves phone fields with server-side E.164 recomposition', function () {
    $member = Member::factory()->create();
    $token = 'test-otp-token';

    $response = $this->actingAs($member, 'member')
        ->withSession(['otp_verified_member_profile_update' => $token])
        ->post(route('member.data.edit.post', ['name' => 'account', 'id' => $member->id]), [
            'name' => $member->name,
            'email' => $member->email,
            'locale' => $member->locale,
            'time_zone' => $member->time_zone,
            'phone' => '612345678',
            'phone_prefix' => '31',
            'phone_country' => 'NL',
            'phone_e164' => 'should-be-ignored',
            'otp_verification_token' => $token,
        ]);

    $response->assertSessionHasNoErrors();

    $member->refresh();

    expect($member->phone)->toBe('612345678')
        ->and($member->phone_prefix)->toBe('31')
        ->and($member->phone_country)->toBe('NL')
        // E.164 is recomposed server-side, not trusted from client
        ->and($member->phone_e164)->toBe('+31612345678');
});

// ─────────────────────────────────────────────────────────────────
// Profile Update – Clearing optional fields
// ─────────────────────────────────────────────────────────────────

it('clears phone sub-fields when phone is emptied', function () {
    $member = Member::factory()->create([
        'phone' => '612345678',
        'phone_prefix' => '31',
        'phone_country' => 'NL',
        'phone_e164' => '+31612345678',
    ]);
    $token = setOtpSession();

    $this->actingAs($member, 'member')
        ->post(route('member.data.edit.post', ['name' => 'account', 'id' => $member->id]), [
            'name' => $member->name,
            'email' => $member->email,
            'locale' => $member->locale,
            'time_zone' => $member->time_zone,
            'phone' => '',
            'phone_prefix' => '31',
            'phone_country' => 'NL',
            'phone_e164' => '+31612345678',
            'otp_verification_token' => $token,
        ]);

    $member->refresh();

    expect($member->phone)->toBeNull()
        ->and($member->phone_prefix)->toBeNull()
        ->and($member->phone_country)->toBeNull()
        ->and($member->phone_e164)->toBeNull();
});

// ─────────────────────────────────────────────────────────────────
// Profile Update – Rejecting malformed phone payloads
// ─────────────────────────────────────────────────────────────────

it('rejects phone input with non-digit characters', function () {
    $member = Member::factory()->create();
    $token = setOtpSession();

    $response = $this->actingAs($member, 'member')
        ->post(route('member.data.edit.post', ['name' => 'account', 'id' => $member->id]), [
            'name' => $member->name,
            'email' => $member->email,
            'locale' => $member->locale,
            'time_zone' => $member->time_zone,
            'phone' => '<script>alert(1)</script>',
            'otp_verification_token' => $token,
        ]);

    // DD validation should reject via regex rule
    $response->assertSessionHasErrors('phone');
});

it('strips non-digits from phone prefix and recomposes E.164 server-side', function () {
    $member = Member::factory()->create();
    $token = setOtpSession();

    $this->actingAs($member, 'member')
        ->post(route('member.data.edit.post', ['name' => 'account', 'id' => $member->id]), [
            'name' => $member->name,
            'email' => $member->email,
            'locale' => $member->locale,
            'time_zone' => $member->time_zone,
            'phone' => '2015551234',
            'phone_prefix' => '+1', // Has non-digit + which is stripped to '1'
            'phone_country' => 'US',
            'phone_e164' => 'anything',
            'otp_verification_token' => $token,
        ]);

    $member->refresh();

    // Prefix should be stripped to digits only
    expect($member->phone_prefix)->toBe('1')
        ->and($member->phone_e164)->toBe('+12015551234');
});

it('rejects invalid country code in phone_country', function () {
    $member = Member::factory()->create();
    $token = setOtpSession();

    $response = $this->actingAs($member, 'member')
        ->post(route('member.data.edit.post', ['name' => 'account', 'id' => $member->id]), [
            'name' => $member->name,
            'email' => $member->email,
            'locale' => $member->locale,
            'time_zone' => $member->time_zone,
            'phone' => '612345678',
            'phone_prefix' => '31',
            'phone_country' => 'INVALID',
            'phone_e164' => '+31612345678',
            'otp_verification_token' => $token,
        ]);

    // Invalid country code is rejected, not silently nulled
    $response->assertSessionHasErrors('phone_country');
});

it('rejects missing phone prefix when phone is provided', function () {
    $member = Member::factory()->create();
    $token = setOtpSession();

    $response = $this->actingAs($member, 'member')
        ->post(route('member.data.edit.post', ['name' => 'account', 'id' => $member->id]), [
            'name' => $member->name,
            'email' => $member->email,
            'locale' => $member->locale,
            'time_zone' => $member->time_zone,
            'phone' => '612345678',
            // No phone_prefix or phone_country
            'otp_verification_token' => $token,
        ]);

    // Prefix is required when phone is provided
    $response->assertSessionHasErrors('phone_prefix');
});

it('rejects phone numbers that exceed E.164 limit', function () {
    $member = Member::factory()->create();
    $token = setOtpSession();

    $response = $this->actingAs($member, 'member')
        ->post(route('member.data.edit.post', ['name' => 'account', 'id' => $member->id]), [
            'name' => $member->name,
            'email' => $member->email,
            'locale' => $member->locale,
            'time_zone' => $member->time_zone,
            'phone' => '12345678901234', // 14 digits
            'phone_prefix' => '44',      // 2 digits = 16 total > 15
            'phone_country' => 'GB',
            'otp_verification_token' => $token,
        ]);

    // E.164 limit exceeded: 2 + 14 = 16 digits > 15
    $response->assertSessionHasErrors('phone');
});

// ─────────────────────────────────────────────────────────────────
// Profile Update – Gender validation
// ─────────────────────────────────────────────────────────────────

it('rejects gender value outside the allowed set', function () {
    $member = Member::factory()->create();
    $token = setOtpSession();

    $response = $this->actingAs($member, 'member')
        ->post(route('member.data.edit.post', ['name' => 'account', 'id' => $member->id]), [
            'name' => $member->name,
            'email' => $member->email,
            'locale' => $member->locale,
            'time_zone' => $member->time_zone,
            'gender' => 99,
            'otp_verification_token' => $token,
        ]);

    $response->assertSessionHasErrors('gender');
});

// ─────────────────────────────────────────────────────────────────
// Privacy – GDPR Data Export
// ─────────────────────────────────────────────────────────────────

it('includes birthday, gender, and phone fields in GDPR export', function () {
    $member = Member::factory()->create([
        'birthday' => '1985-03-22',
        'gender' => 1,
        'phone' => '612345678',
        'phone_prefix' => '31',
        'phone_country' => 'NL',
        'phone_e164' => '+31612345678',
    ]);

    $response = $this->actingAs($member, 'member')
        ->postJson(route('member.privacy.download'));

    $response->assertOk();

    $data = $response->json();

    expect($data['profile'])->toHaveKeys([
        'birthday',
        'gender',
        'phone',
        'phone_prefix',
        'phone_country',
        'phone_e164',
    ])
        ->and($data['profile']['birthday'])->toBe('1985-03-22')
        ->and($data['profile']['gender'])->toBe(1)
        ->and($data['profile']['phone'])->toBe('612345678')
        ->and($data['profile']['phone_prefix'])->toBe('31')
        ->and($data['profile']['phone_country'])->toBe('NL')
        ->and($data['profile']['phone_e164'])->toBe('+31612345678');
});

it('exports null values for unset optional profile fields', function () {
    $member = Member::factory()->create();

    $response = $this->actingAs($member, 'member')
        ->postJson(route('member.privacy.download'));

    $response->assertOk();

    $data = $response->json();

    expect($data['profile']['birthday'])->toBeNull()
        ->and($data['profile']['gender'])->toBe(0)
        ->and($data['profile']['phone'])->toBeNull()
        ->and($data['profile']['phone_e164'])->toBeNull();
});

// ─────────────────────────────────────────────────────────────────
// Privacy – Account Deletion (Anonymization)
// ─────────────────────────────────────────────────────────────────

it('clears all personal data including gender on account deletion', function () {
    $member = Member::factory()->create([
        'birthday' => '1985-03-22',
        'gender' => 2,
        'phone' => '612345678',
        'phone_prefix' => '31',
        'phone_country' => 'NL',
        'phone_e164' => '+31612345678',
    ]);
    $token = setOtpSession();

    $response = $this->actingAs($member, 'member')
        ->withSession(['otp_verified_member_profile_update' => $token])
        ->postJson(route('member.privacy.delete-account'), [
            'otp_token' => $token,
        ]);

    $response->assertOk()
        ->assertJsonPath('success', true);

    $member->refresh();

    expect($member->name)->toBe('[Deleted]')
        ->and($member->birthday)->toBeNull()
        ->and($member->gender)->toBe(0)
        ->and($member->phone)->toBeNull()
        ->and($member->phone_prefix)->toBeNull()
        ->and($member->phone_country)->toBeNull()
        ->and($member->phone_e164)->toBeNull()
        ->and((bool) $member->is_active)->toBeFalse()
        ->and($member->deleted_at)->not->toBeNull();
});
