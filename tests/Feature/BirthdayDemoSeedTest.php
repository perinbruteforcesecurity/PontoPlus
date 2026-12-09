<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Purpose:
 * Demo-integrity test: after a full demo seed (what demo:reset runs), the
 * primary demo member has her birthday today and a freshly issued personal
 * birthday voucher in her wallet — the sales-floor "delight moment".
 */

use App\Models\Member;
use App\Models\Voucher;
use App\Services\GoogleWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

afterEach(function () {
    // DatabaseSeeder sets this static to prevent wallet API calls during demo
    // seeding; reset it so later tests in the same process are unaffected.
    GoogleWalletService::$suspended = false;
});

it('seeds a birthday voucher into the demo member\'s wallet', function () {
    config(['default.app_demo' => true]);

    $this->seed();

    $emma = Member::query()->where('email', 'member@example.com')->firstOrFail();

    expect($emma->birthday?->format('m-d'))->toBe(now()->format('m-d'));

    $voucher = Voucher::query()
        ->where('source', 'birthday')
        ->where('target_member_id', $emma->id)
        ->first();

    expect($voucher)->not->toBeNull()
        ->and($voucher->is_single_use)->toBeTrue()
        ->and($voucher->is_public)->toBeFalse();
});
