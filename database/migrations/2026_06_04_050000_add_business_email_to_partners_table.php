<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2026 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Add Business Email to Partners Table
 *
 * Adds a public-facing contact email for the partner's business profile.
 * Used as the reply-to address on all partner-related member emails
 * (loyalty cards, stamp cards, vouchers, tiers, campaigns).
 *
 * Falls back to the partner's account email if not set.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partners', function (Blueprint $table) {
            // Public-facing business contact email
            // Used as reply-to on member emails; falls back to account email if null
            $table->string('business_email', 255)->nullable()->after('website');
        });
    }

    public function down(): void
    {
        Schema::table('partners', function (Blueprint $table) {
            $table->dropColumn('business_email');
        });
    }
};
