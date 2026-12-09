<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2026 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Feature tests for the public business card component.
 * Verifies that the business email mailto: button respects
 * the show_business_email_publicly toggle.
 */

namespace Tests\Feature;

use App\Models\Partner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BusinessCardEmailVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private function createPartnerWithBusinessProfile(array $overrides = []): Partner
    {
        return Partner::factory()->create(array_merge([
            'business_name' => 'Test Coffee Shop',
            'business_email' => 'hello@testcoffee.com',
            'show_business_email_publicly' => false,
        ], $overrides));
    }

    #[Test]
    public function business_card_hides_email_when_toggle_is_off(): void
    {
        $partner = $this->createPartnerWithBusinessProfile([
            'business_email' => 'hello@testcoffee.com',
            'show_business_email_publicly' => false,
        ]);

        $rendered = $this->blade(
            '<x-member.business-card :partner="$partner" />',
            ['partner' => $partner]
        );

        $rendered->assertDontSee('mailto:hello@testcoffee.com');
    }

    #[Test]
    public function business_card_shows_email_when_toggle_is_on(): void
    {
        $partner = $this->createPartnerWithBusinessProfile([
            'business_email' => 'hello@testcoffee.com',
            'show_business_email_publicly' => true,
        ]);

        $rendered = $this->blade(
            '<x-member.business-card :partner="$partner" />',
            ['partner' => $partner]
        );

        $rendered->assertSee('mailto:hello@testcoffee.com');
    }

    #[Test]
    public function business_card_hides_email_when_toggle_on_but_no_email(): void
    {
        $partner = $this->createPartnerWithBusinessProfile([
            'business_email' => null,
            'show_business_email_publicly' => true,
        ]);

        $rendered = $this->blade(
            '<x-member.business-card :partner="$partner" />',
            ['partner' => $partner]
        );

        $rendered->assertDontSee('mailto:');
    }
}
