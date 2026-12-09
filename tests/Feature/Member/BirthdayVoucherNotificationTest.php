<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Purpose:
 * Tests for the birthday voucher email: partner-branded sender and reply-to,
 * localized congratulations copy, and the consent rules of the
 * SafeMemberNotification trait.
 */

use App\Models\Club;
use App\Models\Member;
use App\Models\Partner;
use App\Models\Voucher;
use App\Notifications\Member\BirthdayVoucherNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->partner = Partner::factory()->createOne([
        'role' => 1,
        'business_name' => 'Joe\'s Coffee',
        'business_email' => 'hello@joescoffee.example',
    ]);

    $this->club = Club::factory()->createOne(['created_by' => $this->partner->id]);

    $this->voucher = Voucher::factory()->createOne([
        'club_id' => $this->club->id,
        'created_by' => $this->partner->id,
        'code' => 'BDAY-TEST1234',
        'source' => 'birthday',
        'valid_until' => now()->addDays(14),
    ]);

    $this->member = Member::factory()->createOne();
});

it('builds a partner-branded birthday email', function () {
    $mail = (new BirthdayVoucherNotification($this->voucher))->toMail($this->member);

    expect($mail->subject)->toContain('Joe\'s Coffee')
        ->and($mail->from[1] ?? null)->toBe('Joe\'s Coffee')
        ->and(collect($mail->replyTo)->flatten()->all())->toContain('hello@joescoffee.example')
        ->and($mail->actionUrl)->toContain($this->voucher->id);

    $body = implode(' ', array_map(
        fn ($line) => (string) $line,
        array_merge($mail->introLines, $mail->outroLines)
    ));

    expect($body)->toContain('BDAY-TEST1234');
});

it('emails registered members but only stores in-app for anonymous or opted-out members', function () {
    $notification = new BirthdayVoucherNotification($this->voucher);

    expect($notification->via($this->member))->toBe(['database', 'mail']);

    $optedOut = Member::factory()->createOne(['accepts_emails' => false]);
    expect($notification->via($optedOut))->toBe(['database']);

    $anonymous = Member::factory()->createOne(['email' => null]);
    expect($notification->via($anonymous))->toBe(['database']);
});
