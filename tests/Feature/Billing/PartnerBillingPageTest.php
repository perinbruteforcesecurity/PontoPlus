<?php

declare(strict_types=1);

/**
 * Partner Billing Page Tests
 *
 * Tests the partner billing page route, data shape, and rendering
 * across manual and Stripe billing modes.
 */

use App\Models\Admin;
use App\Models\Partner;
use App\Services\Billing\BillingManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->partner = Partner::factory()->create([
        'plan' => 'tier1',
        'role' => 1,
    ]);
    $this->billingUrl = route('partner.billing', ['locale' => 'en-us']);
});

describe('Partner billing page', function () {

    it('is accessible to authenticated partners', function () {
        $this->actingAs($this->partner, 'partner')
            ->get($this->billingUrl)
            ->assertStatus(200);
    });

    it('returns redirect for unauthenticated requests', function () {
        $this->get($this->billingUrl)->assertRedirect();
    });

    it('passes summary with expected shape', function () {
        $response = $this->actingAs($this->partner, 'partner')
            ->get($this->billingUrl);

        $summary = $response->viewData('summary');

        expect($summary)->toHaveKeys(['plan', 'status', 'is_restricted', 'features', 'limits'])
            ->and($summary['plan'])->toHaveKeys(['key', 'name', 'description', 'is_free'])
            ->and($summary['features'])->toBeArray()
            ->and($summary['limits'])->toBeArray();
    });

    it('passes billing configuration flags', function () {
        $this->actingAs($this->partner, 'partner')
            ->get($this->billingUrl)
            ->assertViewHas('billingEnabled')
            ->assertViewHas('billingConfigured')
            ->assertViewHas('providerName');
    });

    it('passes plans collection', function () {
        $response = $this->actingAs($this->partner, 'partner')
            ->get($this->billingUrl);

        $plans = $response->viewData('plans');
        expect($plans)->toBeInstanceOf(\Illuminate\Support\Collection::class)
            ->and($plans->count())->toBeGreaterThanOrEqual(1);
    });
});

describe('Manual billing mode', function () {

    it('reports manual mode when billing disabled', function () {
        config(['default.billing_provider' => null]);
        app()->singleton(BillingManager::class);

        $response = $this->actingAs($this->partner, 'partner')
            ->get($this->billingUrl);

        $response->assertViewHas('billingEnabled', false)
            ->assertViewHas('portalUrl', null)
            ->assertViewHas('canUpgrade', false);
    });

    it('does not render plan comparison cards in manual mode', function () {
        config(['default.billing_provider' => null]);
        app()->singleton(BillingManager::class);

        $this->actingAs($this->partner, 'partner')
            ->get($this->billingUrl)
            ->assertDontSee(trans('common.billing_available_plans'));
    });
});

describe('Stripe billing mode', function () {

    it('shows stripe provider when configured', function () {
        config([
            'default.billing_provider' => 'stripe',
            'cashier.key' => 'pk_test_xxx',
            'cashier.secret' => 'sk_test_xxx',
            'cashier.webhook.secret' => 'whsec_test_xxx',
        ]);
        app()->singleton(BillingManager::class);

        $response = $this->actingAs($this->partner, 'partner')
            ->get($this->billingUrl);

        $response->assertViewHas('billingEnabled', true)
            ->assertViewHas('billingConfigured', true)
            ->assertViewHas('providerName', 'stripe');
    });

    it('reports legacy for partner without stripe_id', function () {
        // Admin-created partner (legacy) — has created_by set
        $admin = Admin::create([
            'id' => Str::uuid()->toString(),
            'name' => 'Test Admin',
            'email' => 'billing-admin'.Str::random(5).'@test.com',
            'password' => bcrypt('password'),
            'role' => 1,
            'locale' => 'en_US',
            'time_zone' => 'UTC',
            'currency' => 'USD',
            'is_active' => true,
        ]);
        $legacyPartner = Partner::factory()->create([
            'plan' => 'tier1',
            'role' => 1,
            'created_by' => $admin->id,
        ]);

        config([
            'default.billing_provider' => 'stripe',
            'cashier.key' => 'pk_test_xxx',
            'cashier.secret' => 'sk_test_xxx',
            'cashier.webhook.secret' => 'whsec_test_xxx',
        ]);
        app()->singleton(BillingManager::class);

        $summary = $this->actingAs($legacyPartner, 'partner')
            ->get($this->billingUrl)
            ->viewData('summary');

        expect($summary['status'])->toBe('legacy');
    });

    it('allows upgrade for self-registered partners without stripe_id', function () {
        config([
            'default.billing_provider' => 'stripe',
            'cashier.key' => 'pk_test_xxx',
            'cashier.secret' => 'sk_test_xxx',
            'cashier.webhook.secret' => 'whsec_test_xxx',
        ]);
        app()->singleton(BillingManager::class);

        // $this->partner has created_by = null (self-registered)
        $this->actingAs($this->partner, 'partner')
            ->get($this->billingUrl)
            ->assertViewHas('canUpgrade', true);
    });

    it('blocks upgrade for legacy admin-created partners without stripe_id', function () {
        $admin = Admin::create([
            'id' => Str::uuid()->toString(),
            'name' => 'Test Admin',
            'email' => 'billing-admin'.Str::random(5).'@test.com',
            'password' => bcrypt('password'),
            'role' => 1,
            'locale' => 'en_US',
            'time_zone' => 'UTC',
            'currency' => 'USD',
            'is_active' => true,
        ]);
        $legacyPartner = Partner::factory()->create([
            'plan' => 'tier1',
            'role' => 1,
            'created_by' => $admin->id,
        ]);

        config([
            'default.billing_provider' => 'stripe',
            'cashier.key' => 'pk_test_xxx',
            'cashier.secret' => 'sk_test_xxx',
            'cashier.webhook.secret' => 'whsec_test_xxx',
        ]);
        app()->singleton(BillingManager::class);

        $this->actingAs($legacyPartner, 'partner')
            ->get($this->billingUrl)
            ->assertViewHas('canUpgrade', false);
    });
});

describe('Feature and limit data', function () {

    it('includes all feature gates', function () {
        $features = $this->actingAs($this->partner, 'partner')
            ->get($this->billingUrl)
            ->viewData('summary')['features'];

        expect($features)->toHaveKeys([
            'loyalty_cards', 'stamp_cards', 'vouchers',
            'voucher_batches', 'email_campaigns', 'activity_log', 'agent_api',
        ]);
    });

    it('includes all resource limits with correct shape', function () {
        $limits = $this->actingAs($this->partner, 'partner')
            ->get($this->billingUrl)
            ->viewData('summary')['limits'];

        expect($limits)->toHaveKeys([
            'cards', 'stamp_cards', 'vouchers', 'staff', 'rewards', 'clubs', 'agent_keys',
        ]);

        foreach ($limits as $limit) {
            expect($limit)->toHaveKeys(['limit', 'usage', 'remaining', 'unlimited', 'exceeded']);
        }
    });

    it('shows tier1 as free plan', function () {
        $plan = $this->actingAs($this->partner, 'partner')
            ->get($this->billingUrl)
            ->viewData('summary')['plan'];

        expect($plan['key'])->toBe('tier1')
            ->and($plan['is_free'])->toBeTrue();
    });

    it('shows tier3 as paid plan', function () {
        $partner = Partner::factory()->create(['plan' => 'tier3', 'role' => 1]);

        $plan = $this->actingAs($partner, 'partner')
            ->get(route('partner.billing', ['locale' => 'en-us']))
            ->viewData('summary')['plan'];

        expect($plan['key'])->toBe('tier3')
            ->and($plan['is_free'])->toBeFalse();
    });
});

describe('Checkout route', function () {

    it('rejects checkout when billing is not enabled', function () {
        config(['default.billing_provider' => null]);
        app()->singleton(BillingManager::class);

        $this->actingAs($this->partner, 'partner')
            ->post(route('partner.billing.checkout', ['locale' => 'en-us']), ['plan' => 'tier2'])
            ->assertRedirect()
            ->assertSessionHas('error');
    });

    it('rejects checkout for invalid plan key', function () {
        config([
            'default.billing_provider' => 'stripe',
            'cashier.key' => 'pk_test_xxx',
            'cashier.secret' => 'sk_test_xxx',
            'cashier.webhook.secret' => 'whsec_test_xxx',
        ]);
        app()->singleton(BillingManager::class);

        $this->actingAs($this->partner, 'partner')
            ->post(route('partner.billing.checkout', ['locale' => 'en-us']), ['plan' => 'nonexistent'])
            ->assertRedirect()
            ->assertSessionHas('error', trans('common.billing_invalid_plan'));
    });

    it('rejects checkout to same plan', function () {
        config([
            'default.billing_provider' => 'stripe',
            'cashier.key' => 'pk_test_xxx',
            'cashier.secret' => 'sk_test_xxx',
            'cashier.webhook.secret' => 'whsec_test_xxx',
        ]);
        app()->singleton(BillingManager::class);

        $this->actingAs($this->partner, 'partner')
            ->post(route('partner.billing.checkout', ['locale' => 'en-us']), ['plan' => 'tier1'])
            ->assertRedirect()
            ->assertSessionHas('error');
    });

    it('rejects lower-tier checkout for new subscribers', function () {
        // Partner on tier3 trying to go to tier1 without an active subscription
        $partner = Partner::factory()->create(['plan' => 'tier3', 'role' => 1]);

        config([
            'default.billing_provider' => 'stripe',
            'cashier.key' => 'pk_test_xxx',
            'cashier.secret' => 'sk_test_xxx',
            'cashier.webhook.secret' => 'whsec_test_xxx',
        ]);
        app()->singleton(BillingManager::class);

        $this->actingAs($partner, 'partner')
            ->post(route('partner.billing.checkout', ['locale' => 'en-us']), ['plan' => 'tier1'])
            ->assertRedirect()
            ->assertSessionHas('error');
    });

    it('rejects unauthenticated checkout requests', function () {
        $this->post(route('partner.billing.checkout', ['locale' => 'en-us']), ['plan' => 'tier2'])
            ->assertRedirect();
    });

    it('redirects new subscriber to checkout URL for upgrade', function () {
        // Self-registered partner — no stripe_id yet (Cashier creates during checkout)
        $mockProvider = Mockery::mock(\App\Contracts\BillingProvider::class);
        $mockProvider->shouldReceive('hasSubscription')->andReturn(false);
        $mockProvider->shouldReceive('checkoutUrl')
            ->once()
            ->withArgs(function ($partner, $plan, $interval, $returnUrl) {
                // Verify locale-aware return URL is passed
                return $plan === 'tier2'
                    && $interval === 'monthly'
                    && str_contains($returnUrl, 'en-us/partner/billing');
            })
            ->andReturn('https://checkout.stripe.com/test-session');

        $mockManager = Mockery::mock(BillingManager::class);
        $mockManager->shouldReceive('isEnabled')->andReturn(true);
        $mockManager->shouldReceive('isConfigured')->andReturn(true);
        $mockManager->shouldReceive('provider')->andReturn($mockProvider);

        app()->instance(BillingManager::class, $mockManager);

        // Uses $this->partner which has stripe_id = null, proving new partners can checkout
        $this->actingAs($this->partner, 'partner')
            ->post(route('partner.billing.checkout', ['locale' => 'en-us']), ['plan' => 'tier2'])
            ->assertRedirect('https://checkout.stripe.com/test-session');
    });

    it('redirects existing subscriber to portal for plan change', function () {
        $partner = Partner::factory()->create([
            'plan' => 'tier1',
            'role' => 1,
            'stripe_id' => 'cus_test_existing',
        ]);

        $mockProvider = Mockery::mock(\App\Contracts\BillingProvider::class);
        $mockProvider->shouldReceive('hasSubscription')->andReturn(true);
        $mockProvider->shouldReceive('billingPortalUrl')
            ->once()
            ->withArgs(function ($partner, $returnUrl) {
                return str_contains($returnUrl, 'en-us/partner/billing');
            })
            ->andReturn('https://billing.stripe.com/portal-session');

        $mockManager = Mockery::mock(BillingManager::class);
        $mockManager->shouldReceive('isEnabled')->andReturn(true);
        $mockManager->shouldReceive('isConfigured')->andReturn(true);
        $mockManager->shouldReceive('provider')->andReturn($mockProvider);

        app()->instance(BillingManager::class, $mockManager);

        $this->actingAs($partner, 'partner')
            ->post(route('partner.billing.checkout', ['locale' => 'en-us']), ['plan' => 'tier2'])
            ->assertRedirect('https://billing.stripe.com/portal-session');
    });

    it('redirects existing subscriber to portal for downgrade', function () {
        // Partner on tier3 requesting tier1 (downgrade) with active subscription
        $partner = Partner::factory()->create(['plan' => 'tier3', 'role' => 1, 'stripe_id' => 'cus_test_downgrade']);

        $mockProvider = Mockery::mock(\App\Contracts\BillingProvider::class);
        $mockProvider->shouldReceive('hasSubscription')->andReturn(true);
        $mockProvider->shouldReceive('billingPortalUrl')
            ->once()
            ->andReturn('https://billing.stripe.com/portal-downgrade');

        $mockManager = Mockery::mock(BillingManager::class);
        $mockManager->shouldReceive('isEnabled')->andReturn(true);
        $mockManager->shouldReceive('isConfigured')->andReturn(true);
        $mockManager->shouldReceive('provider')->andReturn($mockProvider);

        app()->instance(BillingManager::class, $mockManager);

        $this->actingAs($partner, 'partner')
            ->post(route('partner.billing.checkout', ['locale' => 'en-us']), ['plan' => 'tier1'])
            ->assertRedirect('https://billing.stripe.com/portal-downgrade');
    });
});

describe('Billing page view data', function () {

    it('passes hasSubscription flag', function () {
        config(['default.billing_provider' => null]);
        app()->singleton(BillingManager::class);

        $this->actingAs($this->partner, 'partner')
            ->get($this->billingUrl)
            ->assertViewHas('hasSubscription', false);
    });

    it('renders upgrade buttons in Stripe mode for self-registered partners', function () {
        config([
            'default.billing_provider' => 'stripe',
            'cashier.key' => 'pk_test_xxx',
            'cashier.secret' => 'sk_test_xxx',
            'cashier.webhook.secret' => 'whsec_test_xxx',
        ]);
        app()->singleton(BillingManager::class);

        // $this->partner has created_by = null (self-registered)
        $response = $this->actingAs($this->partner, 'partner')
            ->get($this->billingUrl);

        $response->assertSee(trans('common.billing_available_plans'));
        $response->assertSee(trans('common.billing_upgrade'));
        $response->assertViewHas('canUpgrade', true);
    });

    it('does not render upgrade buttons for legacy admin-created partners', function () {
        $admin = Admin::create([
            'id' => Str::uuid()->toString(),
            'name' => 'Test Admin',
            'email' => 'billing-admin'.Str::random(5).'@test.com',
            'password' => bcrypt('password'),
            'role' => 1,
            'locale' => 'en_US',
            'time_zone' => 'UTC',
            'currency' => 'USD',
            'is_active' => true,
        ]);
        $legacyPartner = Partner::factory()->create([
            'plan' => 'tier1',
            'role' => 1,
            'created_by' => $admin->id,
        ]);

        config([
            'default.billing_provider' => 'stripe',
            'cashier.key' => 'pk_test_xxx',
            'cashier.secret' => 'sk_test_xxx',
            'cashier.webhook.secret' => 'whsec_test_xxx',
        ]);
        app()->singleton(BillingManager::class);

        $response = $this->actingAs($legacyPartner, 'partner')
            ->get($this->billingUrl);

        $response->assertSee(trans('common.billing_available_plans'));
        $response->assertDontSee(trans('common.billing_upgrade'));
        $response->assertSee(trans('common.billing_contact_admin'));
        $response->assertViewHas('canUpgrade', false);
    });

    it('does not render upgrade buttons when billing is disabled', function () {
        config(['default.billing_provider' => null]);
        app()->singleton(BillingManager::class);

        $response = $this->actingAs($this->partner, 'partner')
            ->get($this->billingUrl);

        $response->assertDontSee(trans('common.billing_upgrade'));
        $response->assertViewHas('canUpgrade', false);
    });

    it('renders form actions with hyphenated locale, not underscore format', function () {
        config([
            'default.billing_provider' => 'stripe',
            'cashier.key' => 'pk_test_xxx',
            'cashier.secret' => 'sk_test_xxx',
            'cashier.webhook.secret' => 'whsec_test_xxx',
        ]);
        app()->singleton(BillingManager::class);

        $response = $this->actingAs($this->partner, 'partner')
            ->get($this->billingUrl);

        $response->assertSee('en-us/partner/billing/checkout', false);
        $response->assertDontSee('en_US/partner/billing/checkout', false);
    });

    it('allows self-registered partners without stripe_id to see upgrade buttons', function () {
        $partner = Partner::factory()->create([
            'plan' => 'tier1',
            'role' => 1,
            'stripe_id' => null,
            'created_by' => null,
        ]);

        config([
            'default.billing_provider' => 'stripe',
            'cashier.key' => 'pk_test_xxx',
            'cashier.secret' => 'sk_test_xxx',
            'cashier.webhook.secret' => 'whsec_test_xxx',
        ]);
        app()->singleton(BillingManager::class);

        $response = $this->actingAs($partner, 'partner')
            ->get($this->billingUrl);

        $response->assertSee(trans('common.billing_available_plans'));
        $response->assertSee(trans('common.billing_upgrade'));
        $response->assertViewHas('canUpgrade', true);
    });

    it('rejects checkout POST for legacy admin-created partners', function () {
        $admin = Admin::create([
            'id' => Str::uuid()->toString(),
            'name' => 'Test Admin',
            'email' => 'billing-admin'.Str::random(5).'@test.com',
            'password' => bcrypt('password'),
            'role' => 1,
            'locale' => 'en_US',
            'time_zone' => 'UTC',
            'currency' => 'USD',
            'is_active' => true,
        ]);
        $legacyPartner = Partner::factory()->create([
            'plan' => 'tier1',
            'role' => 1,
            'created_by' => $admin->id,
        ]);

        config([
            'default.billing_provider' => 'stripe',
            'cashier.key' => 'pk_test_xxx',
            'cashier.secret' => 'sk_test_xxx',
            'cashier.webhook.secret' => 'whsec_test_xxx',
        ]);
        app()->singleton(BillingManager::class);

        $this->actingAs($legacyPartner, 'partner')
            ->post(route('partner.billing.checkout', ['locale' => 'en-us']), ['plan' => 'tier2'])
            ->assertRedirect()
            ->assertSessionHas('error', trans('common.billing_contact_admin'));
    });
});
