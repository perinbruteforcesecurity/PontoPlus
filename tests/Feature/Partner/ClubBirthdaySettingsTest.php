<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Purpose:
 * Feature tests for the per-club birthday reward settings on the partner
 * club form. Selecting a voucher enables the birthday reward; clearing the
 * selection disables it. Settings live in clubs.meta (JSON path fields).
 */

use App\Models\Club;
use App\Models\Partner;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->partner = Partner::factory()->createOne([
        'role' => 1,
        'meta' => ['vouchers_permission' => true],
    ]);

    $this->club = Club::factory()->createOne([
        'created_by' => $this->partner->id,
    ]);

    $this->voucher = Voucher::factory()->createOne([
        'club_id' => $this->club->id,
        'created_by' => $this->partner->id,
        'name' => 'Birthday Treat Voucher',
        'is_active' => true,
    ]);
});

function editClubUrl(Club $club): string
{
    return '/en-us/partner/manage/clubs/edit/'.$club->id;
}

function validClubPayload(Club $club, array $overrides = []): array
{
    return array_merge([
        'name' => $club->name,
        'is_active' => 1,
    ], $overrides);
}

it('shows the birthday voucher select with the club\'s active vouchers', function () {
    $inactiveVoucher = Voucher::factory()->createOne([
        'club_id' => $this->club->id,
        'created_by' => $this->partner->id,
        'name' => 'Inactive Old Voucher',
        'is_active' => false,
    ]);

    $otherClub = Club::factory()->createOne(['created_by' => $this->partner->id]);
    $otherClubVoucher = Voucher::factory()->createOne([
        'club_id' => $otherClub->id,
        'created_by' => $this->partner->id,
        'name' => 'Other Club Voucher',
    ]);

    actingAs($this->partner, 'partner')
        ->get(editClubUrl($this->club))
        ->assertOk()
        ->assertSee('meta.birthday_voucher_id')
        ->assertSee('Birthday Treat Voucher')
        ->assertDontSee('Inactive Old Voucher')
        ->assertDontSee('Other Club Voucher');
});

it('saves the birthday voucher and validity days into club meta', function () {
    actingAs($this->partner, 'partner')
        ->post(editClubUrl($this->club), validClubPayload($this->club, [
            'meta_birthday_voucher_id' => $this->voucher->id,
            'meta_birthday_voucher_validity_days' => 30,
        ]))
        ->assertOk();

    $meta = $this->club->refresh()->meta;

    expect($meta['birthday_voucher_id'])->toBe($this->voucher->id)
        ->and((int) $meta['birthday_voucher_validity_days'])->toBe(30);
});

it('disables the birthday reward when the voucher selection is cleared', function () {
    $this->club->update([
        'meta' => [
            'birthday_voucher_id' => $this->voucher->id,
            'birthday_voucher_validity_days' => 30,
        ],
    ]);

    actingAs($this->partner, 'partner')
        ->post(editClubUrl($this->club), validClubPayload($this->club, [
            'meta_birthday_voucher_id' => '',
            'meta_birthday_voucher_validity_days' => 30,
        ]))
        ->assertOk();

    expect($this->club->refresh()->meta['birthday_voucher_id'] ?? '')->toBe('');
});

it('rejects a voucher that belongs to another club of the same partner', function () {
    $otherClub = Club::factory()->createOne(['created_by' => $this->partner->id]);
    $otherClubVoucher = Voucher::factory()->createOne([
        'club_id' => $otherClub->id,
        'created_by' => $this->partner->id,
    ]);

    actingAs($this->partner, 'partner')
        ->post(editClubUrl($this->club), validClubPayload($this->club, [
            'meta_birthday_voucher_id' => $otherClubVoucher->id,
        ]))
        ->assertSessionHasErrors('meta.birthday_voucher_id');

    expect($this->club->refresh()->meta['birthday_voucher_id'] ?? null)->toBeNull();
});

it('rejects a voucher that belongs to another partner', function () {
    $otherPartner = Partner::factory()->createOne(['role' => 1]);
    $otherPartnerClub = Club::factory()->createOne(['created_by' => $otherPartner->id]);
    $foreignVoucher = Voucher::factory()->createOne([
        'club_id' => $otherPartnerClub->id,
        'created_by' => $otherPartner->id,
    ]);

    actingAs($this->partner, 'partner')
        ->post(editClubUrl($this->club), validClubPayload($this->club, [
            'meta_birthday_voucher_id' => $foreignVoucher->id,
        ]))
        ->assertSessionHasErrors('meta.birthday_voucher_id');

    expect($this->club->refresh()->meta['birthday_voucher_id'] ?? null)->toBeNull();
});

it('rejects validity days outside the allowed range', function () {
    actingAs($this->partner, 'partner')
        ->post(editClubUrl($this->club), validClubPayload($this->club, [
            'meta_birthday_voucher_id' => $this->voucher->id,
            'meta_birthday_voucher_validity_days' => 91,
        ]))
        ->assertSessionHasErrors('meta.birthday_voucher_validity_days');

    actingAs($this->partner, 'partner')
        ->post(editClubUrl($this->club), validClubPayload($this->club, [
            'meta_birthday_voucher_id' => $this->voucher->id,
            'meta_birthday_voucher_validity_days' => 0,
        ]))
        ->assertSessionHasErrors('meta.birthday_voucher_validity_days');
});

it('applies the default validity days when left empty', function () {
    actingAs($this->partner, 'partner')
        ->post(editClubUrl($this->club), validClubPayload($this->club, [
            'meta_birthday_voucher_id' => $this->voucher->id,
            'meta_birthday_voucher_validity_days' => '',
        ]))
        ->assertOk();

    expect((int) ($this->club->refresh()->meta['birthday_voucher_validity_days'] ?? 0))->toBe(14);
});

it('hides birthday settings from partners without the vouchers feature', function () {
    $this->partner->update(['meta' => ['vouchers_permission' => false]]);

    actingAs($this->partner, 'partner')
        ->get(editClubUrl($this->club))
        ->assertOk()
        ->assertDontSee('meta.birthday_voucher_id');
});

it('hides auto-issued birthday vouchers from the partner voucher list', function () {
    Voucher::factory()->createOne([
        'club_id' => $this->club->id,
        'created_by' => $this->partner->id,
        'name' => 'Hidden Birthday Clone',
        'source' => 'birthday',
    ]);

    actingAs($this->partner, 'partner')
        ->get('/en-us/partner/manage/vouchers')
        ->assertOk()
        ->assertSee('Birthday Treat Voucher')
        ->assertDontSee('Hidden Birthday Clone');
});

it('ignores posted birthday settings for partners without the vouchers feature', function () {
    $this->partner->update(['meta' => ['vouchers_permission' => false]]);

    actingAs($this->partner, 'partner')
        ->post(editClubUrl($this->club), validClubPayload($this->club, [
            'meta_birthday_voucher_id' => $this->voucher->id,
            'meta_birthday_voucher_validity_days' => 30,
        ]))
        ->assertOk();

    expect($this->club->refresh()->meta['birthday_voucher_id'] ?? null)->toBeNull();
});
