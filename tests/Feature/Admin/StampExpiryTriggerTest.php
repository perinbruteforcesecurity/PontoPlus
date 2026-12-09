<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Purpose:
 * Tests for the stamp expiration triggers. The scheduled task must process
 * expired stamps inline — never through the queue — so it works with
 * QUEUE_CONNECTION=sync and is not silently discarded on the null driver.
 * Also covers the web-traffic fallback (fires only when the cron heartbeat
 * is absent and today is unprocessed) and the manual Health Center run.
 */

use App\Models\Admin;
use App\Models\Club;
use App\Models\Member;
use App\Models\Partner;
use App\Models\Staff;
use App\Models\StampCard;
use App\Models\StampCardMember;
use App\Models\StampTransaction;
use App\Services\StampService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Carbon::setTestNow(Carbon::parse('2026-06-10 12:00:00', 'UTC'));

    $this->partner = Partner::factory()->createOne(['role' => 1]);

    $this->club = Club::factory()->createOne(['created_by' => $this->partner->id]);

    $this->stampCard = StampCard::factory()->withExpiration(30)->create([
        'club_id' => $this->club->id,
        'created_by' => $this->partner->id,
        'is_active' => true,
        'is_visible_by_default' => true,
    ]);

    $this->member = Member::factory()->create();
    $this->staff = Staff::factory()->createOne([
        'club_id' => $this->club->id,
        'created_by' => $this->partner->id,
    ]);

    app(StampService::class)->addStamp(
        card: $this->stampCard,
        member: $this->member,
        staff: $this->staff,
        stamps: 3,
    );

    // Backdate the expiry so the enrollment is due for processing.
    $this->enrollment = StampCardMember::query()
        ->where('stamp_card_id', $this->stampCard->id)
        ->where('member_id', $this->member->id)
        ->firstOrFail();
    $this->enrollment->forceFill(['next_stamp_expires_at' => now()->subDay()])->save();

    cache()->flush();
});

afterEach(function () {
    Carbon::setTestNow();
});

function stampTriggerAdmin(): Admin
{
    return Admin::create([
        'id' => Str::uuid()->toString(),
        'name' => 'Expiry Admin',
        'email' => 'admin'.Str::random(6).'@test.com',
        'password' => bcrypt('password'),
        'role' => 1,
        'locale' => 'en_US',
        'time_zone' => 'UTC',
        'currency' => 'USD',
        'is_active' => true,
    ]);
}

/**
 * Run the scheduled stamp-expiration task exactly as the scheduler would.
 */
function runScheduledStampExpiry(): void
{
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => $event->description === 'Process expired stamp cards');

    expect($event)->not->toBeNull();

    $event->run(app());
}

function expiredStampTransactionCount(): int
{
    return StampTransaction::query()
        ->where('event', StampTransaction::EVENT_STAMPS_EXPIRED)
        ->count();
}

describe('scheduled task', function () {
    it('processes expired stamps with QUEUE_CONNECTION=sync', function () {
        config(['queue.default' => 'sync']);

        runScheduledStampExpiry();

        expect($this->enrollment->fresh()->current_stamps)->toBe(0)
            ->and(expiredStampTransactionCount())->toBe(1);
    });

    it('is not lost on the null queue driver', function () {
        config(['queue.default' => 'null']);

        runScheduledStampExpiry();

        expect($this->enrollment->fresh()->current_stamps)->toBe(0)
            ->and(expiredStampTransactionCount())->toBe(1);
    });
});

describe('web-traffic fallback gate', function () {
    it('processes expired stamps when the cron heartbeat is absent and today is unprocessed', function () {
        $result = app(StampService::class)->maybeRunExpiryFallback();

        expect($result)->toBe(1)
            ->and($this->enrollment->fresh()->current_stamps)->toBe(0);
    });

    it('stays silent while the cron heartbeat exists', function () {
        cache()->put('health:scheduler_last_run', now(), now()->addMinutes(10));

        $result = app(StampService::class)->maybeRunExpiryFallback();

        expect($result)->toBeNull()
            ->and($this->enrollment->fresh()->current_stamps)->toBe(3);
    });

    it('stays silent when today was already processed', function () {
        app(StampService::class)->processExpiredStamps();

        // Re-prime the enrollment so only the once-per-day gate can stop the
        // second run from expiring it again.
        $this->enrollment->refresh()->forceFill([
            'current_stamps' => 3,
            'next_stamp_expires_at' => now()->subHour(),
        ])->save();

        $result = app(StampService::class)->maybeRunExpiryFallback();

        expect($result)->toBeNull()
            ->and($this->enrollment->fresh()->current_stamps)->toBe(3);
    });
});

describe('web-traffic fallback middleware', function () {
    it('triggers expiry processing after an authenticated partner request', function () {
        actingAs($this->partner, 'partner')
            ->get('/en-us/partner/manage/clubs')
            ->assertOk();

        expect($this->enrollment->fresh()->current_stamps)->toBe(0);
    });

    it('does not trigger for guest traffic', function () {
        $this->get('/en-us')->assertOk();

        expect($this->enrollment->fresh()->current_stamps)->toBe(3);
    });

    it('does not trigger while cron is healthy', function () {
        cache()->put('health:scheduler_last_run', now(), now()->addMinutes(10));

        actingAs($this->partner, 'partner')
            ->get('/en-us/partner/manage/clubs')
            ->assertOk();

        expect($this->enrollment->fresh()->current_stamps)->toBe(3);
    });
});

describe('Health Center manual run', function () {
    it('lets a super admin run expiry processing and reports the result', function () {
        $admin = stampTriggerAdmin();

        actingAs($admin, 'admin')
            ->post(route('admin.health.stamp-expiry', ['locale' => 'en-us']))
            ->assertRedirect()
            ->assertSessionHas('toast');

        expect($this->enrollment->fresh()->current_stamps)->toBe(0)
            ->and(expiredStampTransactionCount())->toBe(1);
    });

    it('denies non-admin users', function () {
        // Mark cron healthy so the traffic fallback stays silent and the only
        // way stamps could expire is through the (denied) manual route.
        cache()->put('health:scheduler_last_run', now(), now()->addMinutes(10));

        actingAs($this->partner, 'partner')
            ->post(route('admin.health.stamp-expiry', ['locale' => 'en-us']))
            ->assertRedirect(); // bounced to admin login, processing untouched

        expect($this->enrollment->fresh()->current_stamps)->toBe(3);
    });

    it('shows the expiry panel on the Health Center page', function () {
        cache()->put(StampService::LAST_EXPIRY_RUN_CACHE_KEY, [
            'date' => now()->toDateString(),
            'finished_at' => now()->toIso8601String(),
            'expired' => 2,
        ], now()->addHours(48));

        $admin = stampTriggerAdmin();

        actingAs($admin, 'admin')
            ->get(route('admin.health.index', ['locale' => 'en-us']))
            ->assertOk()
            ->assertSee(trans('common.stamp_expiry_title'))
            ->assertSee(trans('common.stamp_expiry_run_now'));
    });
});
