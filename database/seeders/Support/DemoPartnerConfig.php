<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Single source of truth for demo partner → business type mapping.
 * Used by CardSeeder, StampCardSeeder, VoucherSeeder, and RewardSeeder
 * to ensure each partner only gets content matching their business.
 *
 * Card/stamp/voucher key indices are deterministic ("best picks")
 * so screenshots and demo data are stable across resets.
 *
 * `visible_on_homepage` controls which partners' items appear on the
 * public homepage. This is explicit — not dependent on query order —
 * so demo screenshots are stable regardless of database engine or
 * insertion timing.
 */

namespace Database\Seeders\Support;

final class DemoPartnerConfig
{
    /**
     * Map partner emails to their business content type, curated content
     * picks, and homepage visibility.
     *
     * `type`               — Business vertical (subdirectory under database/data/demo/)
     * `card_keys`          — Indices into {type}/cards/{locale}.json (array for multiple)
     * `stamp_keys`         — Indices into {type}/stamp-cards/{locale}.json (array for multiple)
     * `voucher_keys`       — Indices into {type}/vouchers/{locale}.json (array for multiple, empty = skip)
     * `visible_on_homepage` — Whether this partner's cards/stamps/vouchers appear on the homepage
     *
     * @return array<string, array{type: string, card_keys: int[], stamp_keys: int[], voucher_keys: int[], visible_on_homepage: bool}>
     */
    public static function partnerConfigs(): array
    {
        return [
            // The Daily Grind — 3 of each on homepage for demo staff login
            'partner@example.com' => [
                'type' => 'cafes',
                'card_keys' => [0, 3, 1],       // Barista Club, Workday Fuel, Morning Boost
                'stamp_keys' => [0, 2, 4],       // Latte Love, Pastry Pairing, Saturday Double Stamps
                'voucher_keys' => [2, 1, 4],     // Pastry Perk, Welcome Gift, Happy Hour
                'visible_on_homepage' => true,
            ],
            // Basil & Thyme Kitchen — Gourmet Club + Breakfast Club + Dessert Delight
            // Hidden from homepage so all visible cards belong to partner@example.com
            // (the partner that demo staff@example.com is scoped to).
            'partner2@example.com' => [
                'type' => 'restaurants',
                'card_keys' => [3],
                'stamp_keys' => [18],
                'voucher_keys' => [3],
                'visible_on_homepage' => false,
            ],
            // Glow Studio — Glamour Club + Style Card + First Visit Special
            // Hidden from homepage (same reason as partner2).
            'partner3@example.com' => [
                'type' => 'beauty',
                'card_keys' => [3],
                'stamp_keys' => [2],
                'voucher_keys' => [2],
                'visible_on_homepage' => false,
            ],
            // Ironclad Fitness — Elite Fitness Club + Workout Warriors + Personal Training
            // Hidden from homepage to achieve 3-of-each grid balance.
            // Cards still exist and are accessible via direct link.
            'partner4@example.com' => [
                'type' => 'fitness',
                'card_keys' => [3],
                'stamp_keys' => [4],
                'voucher_keys' => [1],
                'visible_on_homepage' => false,
            ],
        ];
    }

    /**
     * Get the business content type for a partner by email.
     */
    public static function businessTypeFor(string $email): string
    {
        return (self::partnerConfigs()[$email] ?? [])['type'] ?? 'restaurants';
    }

    /**
     * Get the curated card content keys for a partner.
     *
     * @return int[]
     */
    public static function cardKeysFor(string $email): array
    {
        return (self::partnerConfigs()[$email] ?? [])['card_keys'] ?? [0];
    }

    /**
     * Get the curated stamp card content keys for a partner.
     *
     * @return int[]
     */
    public static function stampKeysFor(string $email): array
    {
        return (self::partnerConfigs()[$email] ?? [])['stamp_keys'] ?? [0];
    }

    /**
     * Get the curated voucher content keys for a partner.
     *
     * @return int[]
     */
    public static function voucherKeysFor(string $email): array
    {
        return (self::partnerConfigs()[$email] ?? [])['voucher_keys'] ?? [];
    }

    /**
     * Whether this partner's items should be visible on the homepage.
     *
     * Explicit flag — not dependent on query order or partner index.
     */
    public static function isVisibleOnHomepage(string $email): bool
    {
        return (self::partnerConfigs()[$email] ?? [])['visible_on_homepage'] ?? false;
    }
}
