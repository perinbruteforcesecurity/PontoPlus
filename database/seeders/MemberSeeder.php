<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Seeds demo member accounts. Members are global (shared wallet) — they
 * are not partner-scoped. Enrollment with specific partners happens through
 * transactions in the TransactionsAndAnalyticsSeeder.
 */

namespace Database\Seeders;

use App\Models\Member;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

class MemberSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Primary demo member — logs in via demo credentials
        // Her birthday is always "today" so the demo wallet shows a freshly
        // issued birthday voucher right after every reset (see BirthdaySeeder).
        Member::create([
            'name' => 'Emma',
            'email' => 'member@example.com',
            'password' => bcrypt(env('APP_DEMO_PASSWORD', 'welcome3210')),
            'role' => 1,
            'email_verified_at' => Carbon::now('UTC'),
            'is_active' => true,
            'accepts_emails' => true,
            'birthday' => Carbon::now('UTC')->subYears(31),
            'is_undeletable' => env('APP_IS_UNEDITABLE', true),
            'is_uneditable' => env('APP_IS_UNEDITABLE', true),
            'created_at' => Carbon::now('UTC'),
            'locale' => config('app.locale'),
            'currency' => config('default.currency'),
            'time_zone' => config('default.time_zone'),
        ]);

        // Additional demo members for realistic data
        // 12 random members — enough for multi-partner transaction diversity.
        // Birthdays: one yesterday (shows the sweep's lookback window), most
        // spread across the year, a few without one (a realistic profile mix).
        for ($i = 0; $i < 12; $i++) {
            $created_at = fake()->dateTimeBetween('-78 week', '-6 week');

            $birthday = match (true) {
                $i === 0 => Carbon::now('UTC')->subDay()->subYears(fake()->numberBetween(21, 55)),
                $i < 9 => Carbon::instance(fake()->dateTimeBetween('-55 years', '-21 years')),
                default => null,
            };

            Member::create([
                'name' => fake()->name(),
                'email' => fake()->unique()->safeEmail(),
                'password' => bcrypt(env('APP_DEMO_PASSWORD', 'welcome3210')),
                'role' => 1,
                'email_verified_at' => $created_at,
                'is_active' => true,
                'accepts_emails' => true,
                'birthday' => $birthday,
                'is_undeletable' => env('APP_IS_UNEDITABLE', true),
                'is_uneditable' => env('APP_IS_UNEDITABLE', true),
                'created_at' => $created_at,
                'locale' => config('app.locale'),
                'currency' => config('default.currency'),
                'time_zone' => config('default.time_zone'),
            ]);
        }
    }
}
