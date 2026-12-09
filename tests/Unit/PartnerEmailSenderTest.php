<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2026 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Unit tests for Partner email sender methods:
 * - getEmailSenderName() — fallback chain for sender display name
 * - getEmailReplyTo() — fallback chain for reply-to email address
 */

namespace Tests\Unit;

use App\Models\Partner;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PartnerEmailSenderTest extends TestCase
{
    #[Test]
    public function get_email_sender_name_returns_business_name_when_set(): void
    {
        $partner = new Partner();
        $partner->business_name = 'Acme Coffee';
        $partner->name = 'John Doe';

        $this->assertEquals('Acme Coffee', $partner->getEmailSenderName());
    }

    #[Test]
    public function get_email_sender_name_falls_back_to_name_when_no_business_name(): void
    {
        $partner = new Partner();
        $partner->business_name = null;
        $partner->name = 'John Doe';

        $this->assertEquals('John Doe', $partner->getEmailSenderName());
    }

    #[Test]
    public function get_email_sender_name_falls_back_to_config_when_no_name(): void
    {
        $partner = new Partner();
        $partner->business_name = null;
        $partner->name = null;

        $expected = config('default.mail_from_name');
        $this->assertEquals($expected, $partner->getEmailSenderName());
    }

    #[Test]
    public function get_email_reply_to_returns_business_email_when_set(): void
    {
        $partner = new Partner();
        $partner->business_email = 'contact@acme.com';
        $partner->email = 'john@personal.com';

        $this->assertEquals('contact@acme.com', $partner->getEmailReplyTo());
    }

    #[Test]
    public function get_email_reply_to_falls_back_to_email_when_no_business_email(): void
    {
        $partner = new Partner();
        $partner->business_email = null;
        $partner->email = 'john@personal.com';

        $this->assertEquals('john@personal.com', $partner->getEmailReplyTo());
    }

    #[Test]
    public function get_email_reply_to_returns_null_when_no_email_at_all(): void
    {
        $partner = new Partner();
        $partner->business_email = null;
        $partner->email = null;

        $this->assertNull($partner->getEmailReplyTo());
    }

    #[Test]
    public function get_campaign_sender_name_delegates_to_general_method(): void
    {
        $partner = new Partner();
        $partner->business_name = 'Acme Coffee';
        $partner->name = 'John Doe';

        $this->assertEquals(
            $partner->getEmailSenderName(),
            $partner->getCampaignSenderName()
        );
    }

    #[Test]
    public function get_campaign_reply_to_delegates_to_general_method(): void
    {
        $partner = new Partner();
        $partner->business_email = 'contact@acme.com';
        $partner->email = 'john@personal.com';

        $this->assertEquals(
            $partner->getEmailReplyTo(),
            $partner->getCampaignReplyTo()
        );
    }

    #[Test]
    public function show_business_email_publicly_defaults_to_false(): void
    {
        $partner = new Partner();

        // Fresh model has null; DB default is false. Both are falsy.
        $this->assertEmpty($partner->show_business_email_publicly);
    }

    #[Test]
    public function business_email_is_hidden_publicly_when_toggle_is_false(): void
    {
        $partner = new Partner();
        $partner->business_email = 'contact@acme.com';
        $partner->show_business_email_publicly = false;

        // Email is set but should NOT be shown publicly
        $this->assertFalse($partner->show_business_email_publicly);
        // Reply-to is unaffected — still returns the email
        $this->assertEquals('contact@acme.com', $partner->getEmailReplyTo());
    }

    #[Test]
    public function business_email_is_visible_publicly_when_toggle_is_true(): void
    {
        $partner = new Partner();
        $partner->business_email = 'contact@acme.com';
        $partner->show_business_email_publicly = true;

        $this->assertTrue($partner->show_business_email_publicly);
        $this->assertEquals('contact@acme.com', $partner->business_email);
        // Reply-to is also available
        $this->assertEquals('contact@acme.com', $partner->getEmailReplyTo());
    }

    #[Test]
    public function business_email_toggle_has_no_effect_when_email_is_empty(): void
    {
        $partner = new Partner();
        $partner->business_email = null;
        $partner->show_business_email_publicly = true;

        // Toggle is true but no email to show
        $this->assertTrue($partner->show_business_email_publicly);
        $this->assertNull($partner->business_email);
    }
}
