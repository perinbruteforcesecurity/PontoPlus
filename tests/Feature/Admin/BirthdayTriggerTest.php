<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Purpose:
 * Tests for the birthday sweep triggers: the web-traffic fallback (fires only
 * when the cron heartbeat is absent and today is unswept), the manual Health
 * Center run, and the Health Center status panel. The sweep itself must never
 * depend on cron or a queue worker.
 */

use App\Models\Admin;
use App\Models\Card;
use App\Models\Club;
use App\Models\Member;
use App\Models\Partner;
use App\Models\Staff;
use App\Models\Transaction;
use App\Models\Voucher;
use App\Services\BirthdayRewardService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Carbon::setTestNow(Carbon::parse('2026-06-10 16:00:00', 'UTC')); // 12:00 club-local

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
        'is_active' => true,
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

    $member = Member::factory()->createOne([
        'birthday' => '1990-06-10',
        'currency' => 'USD',
    ]);
    $member->cards()->attach($this->card->id);

    Transaction::query()->create([
        'id' => (string) Str::uuid(),
        'staff_id' => $this->staff->id,
        'member_id' => $member->id,
        'card_id' => $this->card->id,
        'partner_name' => $this->partner->name,
        'partner_email' => $this->partner->email,
        'staff_name' => $this->staff->name,
        'staff_email' => $this->staff->email,
        'card_title' => ['en' => $this->card->name],
        'currency' => 'USD',
        'purchase_amount' => 0,
        'points' => 10,
        'points_used' => 0,
        'event' => 'points_earned_purchase',
        'expires_at' => now()->addYear(),
        'meta' => [],
        'created_by' => $this->partner->id,
    ]);

    $this->member = $member;

    cache()->flush();
});

afterEach(function () {
    Carbon::setTestNow();
});

function bdayTriggerAdmin(): Admin
{
    return Admin::create([
        'id' => Str::uuid()->toString(),
        'name' => 'Sweep Admin',
        'email' => 'admin'.Str::random(6).'@test.com',
        'password' => bcrypt('password'),
        'role' => 1,
        'locale' => 'en_US',
        'time_zone' => 'UTC',
        'currency' => 'USD',
        'is_active' => true,
    ]);
}

function bdayCloneCount(): int
{
    return Voucher::query()->where('source', 'birthday')->count();
}

describe('web-traffic fallback gate', function () {
    it('runs the sweep when the cron heartbeat is absent and today is unswept', function () {
        $result = app(BirthdayRewardService::class)->maybeRunFallback();

        expect($result)->not->toBeNull()
            ->and($result['issued'])->toBe(1)
            ->and(bdayCloneCount())->toBe(1);
    });

    it('stays silent while the cron heartbeat exists', function () {
        cache()->put('health:scheduler_last_run', now(), now()->addMinutes(10));

        $result = app(BirthdayRewardService::class)->maybeRunFallback();

        expect($result)->toBeNull()
            ->and(bdayCloneCount())->toBe(0);
    });

    it('stays silent when today was already swept', function () {
        app(BirthdayRewardService::class)->runDue();

        $result = app(BirthdayRewardService::class)->maybeRunFallback();

        expect($result)->toBeNull()
            ->and(bdayCloneCount())->toBe(1);
    });
});

describe('web-traffic fallback middleware', function () {
    it('triggers the sweep after an authenticated partner request', function () {
        actingAs($this->partner, 'partner')
            ->get('/en-us/partner/manage/clubs')
            ->assertOk();

        expect(bdayCloneCount())->toBe(1);
    });

    it('does not trigger for guest traffic', function () {
        $this->get('/en-us')->assertOk();

        expect(bdayCloneCount())->toBe(0);
    });

    it('does not trigger while cron is healthy', function () {
        cache()->put('health:scheduler_last_run', now(), now()->addMinutes(10));

        actingAs($this->partner, 'partner')
            ->get('/en-us/partner/manage/clubs')
            ->assertOk();

        expect(bdayCloneCount())->toBe(0);
    });
});

describe('Health Center manual run', function () {
    it('lets a super admin run the sweep and reports the result', function () {
        $admin = bdayTriggerAdmin();

        actingAs($admin, 'admin')
            ->post(route('admin.health.birthday-sweep', ['locale' => 'en-us']))
            ->assertRedirect()
            ->assertSessionHas('toast');

        expect(bdayCloneCount())->toBe(1);
    });

    it('denies non-admin users', function () {
        // Mark cron healthy so the traffic fallback stays silent and the only
        // way a voucher could appear is through the (denied) manual route.
        cache()->put('health:scheduler_last_run', now(), now()->addMinutes(10));

        actingAs($this->partner, 'partner')
            ->post(route('admin.health.birthday-sweep', ['locale' => 'en-us']))
            ->assertRedirect(); // bounced to admin login, sweep untouched

        expect(bdayCloneCount())->toBe(0);
    });

    it('shows the sweep panel on the Health Center page', function () {
        cache()->put(BirthdayRewardService::LAST_SWEEP_CACHE_KEY, [
            'date' => now()->toDateString(),
            'finished_at' => now()->toIso8601String(),
            'issued' => 3,
            'skipped_clubs' => 0,
        ], now()->addHours(48));

        $admin = bdayTriggerAdmin();

        actingAs($admin, 'admin')
            ->get(route('admin.health.index', ['locale' => 'en-us']))
            ->assertOk()
            ->assertSee(trans('common.birthday_sweep_title'))
            ->assertSee(trans('common.birthday_sweep_run_now'));
    });
});
