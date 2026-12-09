<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Purpose:
 * Feature tests for BirthdayRewardService - the idempotent sweep that clones
 * a club's configured birthday voucher into personal, single-use vouchers
 * for eligible members and notifies them.
 */

use App\Models\Card;
use App\Models\Club;
use App\Models\Member;
use App\Models\Partner;
use App\Models\Staff;
use App\Models\Transaction;
use App\Models\Voucher;
use App\Notifications\Member\BirthdayVoucherNotification;
use App\Services\BirthdayRewardService;
use App\Services\VoucherService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    // Pin "now" as a UTC instant (12:00 in the club's America/New_York zone).
    // setTestNow must use UTC: Carbon adopts the testNow timezone as default
    // for timezone-less parses, which would skew Eloquent datetime cast reads.
    Carbon::setTestNow(Carbon::parse('2026-06-10 16:00:00', 'UTC'));

    $this->partner = Partner::factory()->createOne([
        'role' => 1,
        'meta' => ['vouchers_permission' => true],
    ]);

    $this->club = Club::factory()->createOne([
        'created_by' => $this->partner->id,
        'time_zone' => 'America/New_York',
    ]);

    $this->template = Voucher::factory()->createOne([
        'club_id' => $this->club->id,
        'created_by' => $this->partner->id,
        'name' => 'Birthday Template',
        'is_active' => true,
        'is_public' => true,
        'meta' => ['google_wallet_enabled' => true],
    ]);

    $this->club->update(['meta' => [
        'birthday_voucher_id' => $this->template->id,
        'birthday_voucher_validity_days' => 14,
    ]]);

    $this->card = Card::factory()->createOne([
        'club_id' => $this->club->id,
        'created_by' => $this->partner->id,
        'currency' => 'USD',
    ]);

    $this->staff = Staff::factory()->createOne([
        'club_id' => $this->club->id,
        'created_by' => $this->partner->id,
    ]);

    $this->service = app(BirthdayRewardService::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

/** Create a registered, active member with the given birthday. */
function bdayMember(string $birthday, array $overrides = []): Member
{
    return Member::factory()->createOne(array_merge([
        'birthday' => $birthday,
        'currency' => 'USD',
    ], $overrides));
}

/** Join the club's card and record a staff interaction (makes the member visible to the partner). */
function bdayJoinAndInteract(Member $member, Card $card, Staff $staff, Partner $partner): void
{
    $member->cards()->attach($card->id);

    Transaction::query()->create([
        'id' => (string) Str::uuid(),
        'staff_id' => $staff->id,
        'member_id' => $member->id,
        'card_id' => $card->id,
        'partner_name' => $partner->name,
        'partner_email' => $partner->email,
        'staff_name' => $staff->name,
        'staff_email' => $staff->email,
        'card_title' => ['en' => $card->name],
        'currency' => 'USD',
        'purchase_amount' => 0,
        'points' => 10,
        'points_used' => 0,
        'event' => 'points_earned_purchase',
        'expires_at' => now()->addYear(),
        'meta' => [],
        'created_by' => $partner->id,
    ]);
}

it('issues a personal single-use voucher on the member\'s birthday', function () {
    $member = bdayMember('1990-06-10');
    bdayJoinAndInteract($member, $this->card, $this->staff, $this->partner);

    $result = $this->service->runDue();

    $clone = Voucher::query()
        ->where('source', 'birthday')
        ->where('target_member_id', $member->id)
        ->first();

    expect($result['issued'])->toBe(1)
        ->and($clone)->not->toBeNull()
        ->and($clone->club_id)->toBe($this->club->id)
        ->and($clone->is_public)->toBeFalse()
        ->and($clone->is_single_use)->toBeTrue()
        ->and($clone->max_uses_total)->toBe(1)
        ->and($clone->max_uses_per_member)->toBe(1)
        ->and($clone->times_used)->toBe(0)
        ->and($clone->code)->not->toBe($this->template->code)
        ->and($clone->source_id)->toBe($this->template->id)
        ->and($clone->meta['birthday']['date'])->toBe('2026-06-10')
        ->and($clone->meta['google_wallet_enabled'] ?? null)->toBeTrue();

    // Validity: 14 days counted from (and including) the birthday, club-local.
    expect($clone->valid_from->copy()->setTimezone('America/New_York')->toDateString())->toBe('2026-06-10')
        ->and($clone->valid_until->copy()->setTimezone('America/New_York')->toDateString())->toBe('2026-06-23');

    Notification::assertSentTo($member, BirthdayVoucherNotification::class);
});

it('is idempotent across repeated runs', function () {
    $member = bdayMember('1990-06-10');
    bdayJoinAndInteract($member, $this->card, $this->staff, $this->partner);

    $first = $this->service->runDue();
    $second = $this->service->runDue();

    expect($first['issued'])->toBe(1)
        ->and($second['issued'])->toBe(0)
        ->and(Voucher::query()->where('source', 'birthday')->count())->toBe(1);
});

it('catches yesterday\'s missed birthdays via the lookback window', function () {
    $member = bdayMember('1990-06-09');
    bdayJoinAndInteract($member, $this->card, $this->staff, $this->partner);

    $result = $this->service->runDue();

    $clone = Voucher::query()->where('target_member_id', $member->id)->first();

    expect($result['issued'])->toBe(1)
        ->and($clone->meta['birthday']['date'])->toBe('2026-06-09')
        ->and($clone->valid_from->copy()->setTimezone('America/New_York')->toDateString())->toBe('2026-06-09');
});

it('does not issue to members who never interacted with the partner', function () {
    $member = bdayMember('1990-06-10');
    $member->cards()->attach($this->card->id); // joined, but no staff interaction

    $result = $this->service->runDue();

    expect($result['issued'])->toBe(0)
        ->and(Voucher::query()->where('source', 'birthday')->count())->toBe(0);
});

it('does not issue to inactive, anonymous, or non-birthday members', function (array $overrides, string $birthday) {
    $member = bdayMember($birthday, $overrides);
    bdayJoinAndInteract($member, $this->card, $this->staff, $this->partner);

    expect($this->service->runDue()['issued'])->toBe(0);
})->with([
    'inactive member' => [['is_active' => false], '1990-06-10'],
    'anonymous member' => [['email' => null], '1990-06-10'],
    'birthday next month' => [[], '1990-07-10'],
]);

it('does not issue from clubs the member has no relationship with', function () {
    $otherClub = Club::factory()->createOne([
        'created_by' => $this->partner->id,
        'time_zone' => 'America/New_York',
    ]);
    $otherTemplate = Voucher::factory()->createOne([
        'club_id' => $otherClub->id,
        'created_by' => $this->partner->id,
    ]);
    $otherClub->update(['meta' => ['birthday_voucher_id' => $otherTemplate->id]]);

    $member = bdayMember('1990-06-10');
    bdayJoinAndInteract($member, $this->card, $this->staff, $this->partner);

    $result = $this->service->runDue();

    expect($result['issued'])->toBe(1)
        ->and(Voucher::query()->where('source', 'birthday')->where('club_id', $otherClub->id)->count())->toBe(0);
});

it('skips a club whose template voucher is inactive', function () {
    $this->template->update(['is_active' => false]);

    $member = bdayMember('1990-06-10');
    bdayJoinAndInteract($member, $this->card, $this->staff, $this->partner);

    $result = $this->service->runDue();

    expect($result['issued'])->toBe(0)
        ->and($result['skipped_clubs'])->toBe(1);
});

it('skips a club whose template voucher no longer exists', function () {
    $member = bdayMember('1990-06-10');
    bdayJoinAndInteract($member, $this->card, $this->staff, $this->partner);

    $this->template->delete();

    $result = $this->service->runDue();

    expect($result['issued'])->toBe(0)
        ->and($result['skipped_clubs'])->toBe(1);
});

it('skips clubs of partners without the vouchers feature', function () {
    $this->partner->update(['meta' => ['vouchers_permission' => false]]);

    $member = bdayMember('1990-06-10');
    bdayJoinAndInteract($member, $this->card, $this->staff, $this->partner);

    $result = $this->service->runDue();

    expect($result['issued'])->toBe(0)
        ->and($result['skipped_clubs'])->toBe(1);
});

it('celebrates Feb 29 birthdays on Feb 28 in non-leap years', function () {
    Carbon::setTestNow(Carbon::parse('2026-02-28 17:00:00', 'UTC')); // 12:00 in America/New_York (EST)

    $member = bdayMember('2000-02-29');
    bdayJoinAndInteract($member, $this->card, $this->staff, $this->partner);

    $result = $this->service->runDue();

    $clone = Voucher::query()->where('target_member_id', $member->id)->first();

    expect($result['issued'])->toBe(1)
        ->and($clone->meta['birthday']['date'])->toBe('2026-02-28');
});

it('celebrates Feb 29 birthdays on Feb 29 in leap years', function () {
    Carbon::setTestNow(Carbon::parse('2028-02-29 17:00:00', 'UTC')); // 12:00 in America/New_York (EST)

    $member = bdayMember('2000-02-29');
    bdayJoinAndInteract($member, $this->card, $this->staff, $this->partner);

    $result = $this->service->runDue();

    $clone = Voucher::query()->where('target_member_id', $member->id)->first();

    expect($result['issued'])->toBe(1)
        ->and($clone->meta['birthday']['date'])->toBe('2028-02-29');
});

it('issues the voucher even when the member declines emails', function () {
    $member = bdayMember('1990-06-10', ['accepts_emails' => false]);
    bdayJoinAndInteract($member, $this->card, $this->staff, $this->partner);

    $result = $this->service->runDue();

    expect($result['issued'])->toBe(1)
        ->and(Voucher::query()->where('target_member_id', $member->id)->count())->toBe(1);
});

it('makes the clone visible only to the targeted member', function () {
    $member = bdayMember('1990-06-10');
    bdayJoinAndInteract($member, $this->card, $this->staff, $this->partner);

    $bystander = bdayMember('1991-01-01');
    bdayJoinAndInteract($bystander, $this->card, $this->staff, $this->partner);

    $this->service->runDue();

    $voucherService = app(VoucherService::class);

    $memberVouchers = $voucherService->getAvailableVouchersForMember($member, $this->club)->pluck('source');
    $bystanderVouchers = $voucherService->getAvailableVouchersForMember($bystander, $this->club)->pluck('source');

    expect($memberVouchers)->toContain('birthday')
        ->and($bystanderVouchers)->not->toContain('birthday');
});
