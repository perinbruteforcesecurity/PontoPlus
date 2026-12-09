<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Purpose:
 * Configures the birthday reward on every demo club that has an active
 * voucher, then runs the sweep once so the demo wallet shows a freshly
 * issued birthday voucher immediately after every reset (Emma's birthday
 * is seeded as "today" in MemberSeeder).
 *
 * Must run AFTER the transaction seeders: eligibility requires members to
 * have interacted with the partner, which those seeders create.
 */

namespace Database\Seeders;

use App\Models\Club;
use App\Services\BirthdayRewardService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Notification;

class BirthdaySeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Enable the birthday reward on every active demo club that has a
        // voucher to offer. Skipped clubs simply don't issue anything.
        Club::query()
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->each(function (Club $club): void {
                $template = $club->activeVouchers()->first();

                if (! $template) {
                    return;
                }

                $club->update(['meta' => array_merge($club->meta ?? [], [
                    'birthday_voucher_id' => $template->id,
                    'birthday_voucher_validity_days' => 14,
                ])]);
            });

        // Issue today's birthday vouchers so the wallet shows the moment.
        // Notifications are faked: demo resets must never email the fake
        // member addresses through a real mailer.
        Notification::fake();

        app(BirthdayRewardService::class)->runDue();
    }
}
