<?php

use App\Services\License\LicenseService;
use App\Services\License\UpdateService;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Http;

/*
|--------------------------------------------------------------------------
| License Service Tests — Gumroad Provider
|--------------------------------------------------------------------------
|
| Tests for the multi-provider license system: provider detection,
| Gumroad activation with all invalidation states, Gumroad revalidation,
| and the UpdateService null-token guard.
|
*/

// ---------------------------------------------------------------------------
// Provider Detection
// ---------------------------------------------------------------------------

it('detects envato uuid purchase codes', function () {
    $service = app(LicenseService::class);

    expect($service->detectProvider('12345678-abcd-1234-efgh-123456789012'))->toBe('envato');
    expect($service->detectProvider('a1b2c3d4-e5f6-7890-abcd-ef1234567890'))->toBe('envato');
});

it('detects gumroad license keys', function () {
    $service = app(LicenseService::class);

    expect($service->detectProvider('ABCD1234-EFGH5678-IJKL9012-MNOP3456'))->toBe('gumroad');
    expect($service->detectProvider('12345678-ABCDEF01-23456789-ABCDEF01'))->toBe('gumroad');
});

it('detects gumroad keys case-insensitively', function () {
    $service = app(LicenseService::class);

    expect($service->detectProvider('abcd1234-efgh5678-ijkl9012-mnop3456'))->toBe('gumroad');
});

it('defaults to envato for unrecognized formats', function () {
    $service = app(LicenseService::class);

    expect($service->detectProvider('some-random-string'))->toBe('envato');
    expect($service->detectProvider('short'))->toBe('envato');
    expect($service->detectProvider(''))->toBe('envato');
});

// ---------------------------------------------------------------------------
// Gumroad Activation — Success
// ---------------------------------------------------------------------------

it('activates a valid gumroad license', function () {
    config()->set('reward-loyalty.gumroad.product_id', 'test-product-id');
    config()->set('reward-loyalty.gumroad.api_url', 'https://api.gumroad.com/v2/licenses/verify');
    config()->set('reward-loyalty.gumroad.support_months', 6);

    Http::fake([
        'api.gumroad.com/*' => Http::response([
            'success' => true,
            'uses' => 1,
            'purchase' => [
                'seller_id' => 'seller123',
                'product_id' => 'test-product-id',
                'product_name' => 'Reward Loyalty',
                'license_key' => 'AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD',
                'email' => 'buyer@example.com',
                'price' => 8900,
                'recurrence' => null,
                'refunded' => false,
                'disputed' => false,
                'chargebacked' => false,
                'test' => false,
                'created_at' => '2026-01-15T00:00:00Z',
            ],
        ], 200),
        // License server registration — simulate success
        'rewardloyalty.co/*' => Http::response([
            'data' => [
                'license_token' => 'jwt-token-from-server',
            ],
        ], 200),
    ]);

    // Mock admin auth
    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    $service = app(LicenseService::class);
    $result = $service->activate('AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', 'mysite.com');

    expect($result['success'])->toBeTrue();
    expect($result['message'])->toBe(trans('common.license.activated'));
    expect($result['support_expires_at'])->not->toBeNull();
});

// ---------------------------------------------------------------------------
// Gumroad Activation — Rejection States
// ---------------------------------------------------------------------------

it('rejects refunded gumroad license', function () {
    config()->set('reward-loyalty.gumroad.product_id', 'test-product-id');

    Http::fake([
        'api.gumroad.com/*' => Http::response([
            'success' => true,
            'purchase' => [
                'product_id' => 'test-product-id',
                'refunded' => true,
                'disputed' => false,
                'chargebacked' => false,
                'test' => false,
                'recurrence' => null,
            ],
        ], 200),
    ]);

    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    $service = app(LicenseService::class);
    $result = $service->activate('AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', 'mysite.com');

    expect($result['success'])->toBeFalse();
    expect($result['message'])->toBe(trans('common.license.gumroad_refunded'));
});

it('rejects disputed gumroad license', function () {
    config()->set('reward-loyalty.gumroad.product_id', 'test-product-id');

    Http::fake([
        'api.gumroad.com/*' => Http::response([
            'success' => true,
            'purchase' => [
                'product_id' => 'test-product-id',
                'refunded' => false,
                'disputed' => true,
                'chargebacked' => false,
                'test' => false,
                'recurrence' => null,
            ],
        ], 200),
    ]);

    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    $service = app(LicenseService::class);
    $result = $service->activate('AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', 'mysite.com');

    expect($result['success'])->toBeFalse();
    expect($result['message'])->toBe(trans('common.license.gumroad_disputed'));
});

it('rejects chargebacked gumroad license', function () {
    config()->set('reward-loyalty.gumroad.product_id', 'test-product-id');

    Http::fake([
        'api.gumroad.com/*' => Http::response([
            'success' => true,
            'purchase' => [
                'product_id' => 'test-product-id',
                'refunded' => false,
                'disputed' => false,
                'chargebacked' => true,
                'test' => false,
                'recurrence' => null,
            ],
        ], 200),
    ]);

    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    $service = app(LicenseService::class);
    $result = $service->activate('AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', 'mysite.com');

    expect($result['success'])->toBeFalse();
    expect($result['message'])->toBe(trans('common.license.gumroad_chargebacked'));
});

it('rejects test gumroad purchase in production', function () {
    config()->set('reward-loyalty.gumroad.product_id', 'test-product-id');
    app()->detectEnvironment(fn () => 'production');

    Http::fake([
        'api.gumroad.com/*' => Http::response([
            'success' => true,
            'purchase' => [
                'product_id' => 'test-product-id',
                'refunded' => false,
                'disputed' => false,
                'chargebacked' => false,
                'test' => true,
                'recurrence' => null,
            ],
        ], 200),
    ]);

    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    $service = app(LicenseService::class);
    $result = $service->activate('AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', 'mysite.com');

    expect($result['success'])->toBeFalse();
    expect($result['message'])->toBe(trans('common.license.gumroad_test_purchase'));

    // Reset environment
    app()->detectEnvironment(fn () => 'testing');
});

it('rejects subscription gumroad license', function () {
    config()->set('reward-loyalty.gumroad.product_id', 'test-product-id');

    Http::fake([
        'api.gumroad.com/*' => Http::response([
            'success' => true,
            'purchase' => [
                'product_id' => 'test-product-id',
                'refunded' => false,
                'disputed' => false,
                'chargebacked' => false,
                'test' => false,
                'recurrence' => 'monthly',
            ],
        ], 200),
    ]);

    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    $service = app(LicenseService::class);
    $result = $service->activate('AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', 'mysite.com');

    expect($result['success'])->toBeFalse();
    expect($result['message'])->toBe(trans('common.license.gumroad_subscription'));
});

it('rejects gumroad license with wrong product id', function () {
    config()->set('reward-loyalty.gumroad.product_id', 'correct-product-id');

    Http::fake([
        'api.gumroad.com/*' => Http::response([
            'success' => true,
            'purchase' => [
                'product_id' => 'wrong-product-id',
                'refunded' => false,
                'disputed' => false,
                'chargebacked' => false,
                'test' => false,
                'recurrence' => null,
            ],
        ], 200),
    ]);

    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    $service = app(LicenseService::class);
    $result = $service->activate('AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', 'mysite.com');

    expect($result['success'])->toBeFalse();
    expect($result['message'])->toBe(trans('common.license.gumroad_wrong_product'));
});

it('rejects gumroad activation when not configured', function () {
    config()->set('reward-loyalty.gumroad.product_id', '');

    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    $service = app(LicenseService::class);
    $result = $service->activate('AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', 'mysite.com');

    expect($result['success'])->toBeFalse();
    expect($result['message'])->toBe(trans('common.license.gumroad_not_configured'));
});

it('rejects invalid gumroad license key', function () {
    config()->set('reward-loyalty.gumroad.product_id', 'test-product-id');

    Http::fake([
        'api.gumroad.com/*' => Http::response([
            'success' => false,
            'message' => 'That license does not exist for the provided product.',
        ], 404),
    ]);

    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    $service = app(LicenseService::class);
    $result = $service->activate('AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', 'mysite.com');

    expect($result['success'])->toBeFalse();
});

// ---------------------------------------------------------------------------
// Gumroad Activation — Server Registration
// ---------------------------------------------------------------------------

it('succeeds locally even when license server registration fails', function () {
    config()->set('reward-loyalty.gumroad.product_id', 'test-product-id');
    config()->set('reward-loyalty.gumroad.support_months', 6);

    Http::fake([
        'api.gumroad.com/*' => Http::response([
            'success' => true,
            'uses' => 1,
            'purchase' => [
                'product_id' => 'test-product-id',
                'email' => 'buyer@example.com',
                'recurrence' => null,
                'refunded' => false,
                'disputed' => false,
                'chargebacked' => false,
                'test' => false,
                'created_at' => '2026-01-15T00:00:00Z',
            ],
        ], 200),
        // License server is down
        'rewardloyalty.co/*' => Http::response(null, 500),
    ]);

    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    $service = app(LicenseService::class);
    $result = $service->activate('AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', 'mysite.com');

    // Activation succeeds locally even without server registration
    expect($result['success'])->toBeTrue();
    // No token issued since server failed
    expect($result['license_token'])->toBeNull();

    // Stored token must be empty — verifies stale token clearing
    $settings = app(SettingsService::class);
    $storedToken = $settings->get('rewardloyalty.license_token');
    expect($storedToken)->toBeIn([null, '']);
});

it('clears stale envato token when gumroad registration fails', function () {
    config()->set('reward-loyalty.gumroad.product_id', 'test-product-id');
    config()->set('reward-loyalty.gumroad.support_months', 6);

    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    // Pre-seed a stale Envato token (as if previously activated via Envato)
    $settings = app(SettingsService::class);
    $settings->set('rewardloyalty.license_token', 'stale-envato-jwt-token', $admin);

    Http::fake([
        'api.gumroad.com/*' => Http::response([
            'success' => true,
            'uses' => 1,
            'purchase' => [
                'product_id' => 'test-product-id',
                'email' => 'buyer@example.com',
                'recurrence' => null,
                'refunded' => false,
                'disputed' => false,
                'chargebacked' => false,
                'test' => false,
                'created_at' => '2026-01-15T00:00:00Z',
            ],
        ], 200),
        // License server registration fails
        'rewardloyalty.co/*' => Http::response(null, 500),
    ]);

    $service = app(LicenseService::class);
    $result = $service->activate('AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', 'mysite.com');

    expect($result['success'])->toBeTrue();

    // The stale Envato token must be cleared, not left behind
    $storedToken = $settings->get('rewardloyalty.license_token');
    expect($storedToken)->toBeIn([null, '']);
    expect($storedToken)->not->toBe('stale-envato-jwt-token');
});

// ---------------------------------------------------------------------------
// Gumroad Validation — Revalidation Checks
// ---------------------------------------------------------------------------

it('validates a valid gumroad license', function () {
    config()->set('reward-loyalty.gumroad.product_id', 'test-product-id');
    config()->set('reward-loyalty.gumroad.api_url', 'https://api.gumroad.com/v2/licenses/verify');

    Http::fake([
        'api.gumroad.com/*' => Http::response([
            'success' => true,
            'purchase' => [
                'product_id' => 'test-product-id',
                'refunded' => false,
                'disputed' => false,
                'chargebacked' => false,
                'test' => false,
                'recurrence' => null,
            ],
        ], 200),
    ]);

    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    // Mock settings to simulate a Gumroad-activated license
    $settings = app(SettingsService::class);
    $settings->set('rewardloyalty.license_provider', 'gumroad', $admin);
    $settings->set('rewardloyalty.purchase_code', 'AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', $admin);
    $settings->set('rewardloyalty.license_status', 'active', $admin);
    $settings->set('rewardloyalty.support_expires_at', now()->addMonths(3)->toDateTimeString(), $admin);
    $settings->set('rewardloyalty.last_validated_at', now()->subDays(2)->toDateTimeString(), $admin);

    $service = app(LicenseService::class);
    $result = $service->validate(force: true);

    expect($result['is_valid'])->toBeTrue();
    expect($result['status'])->toBe('active');
    expect($result['support_active'])->toBeTrue();

    // Cleanup
    $settings->set('rewardloyalty.license_provider', 'envato', $admin);
    $settings->set('rewardloyalty.purchase_code', '', $admin);
    $settings->set('rewardloyalty.license_status', 'inactive', $admin);
    $settings->set('rewardloyalty.support_expires_at', '', $admin);
    $settings->set('rewardloyalty.last_validated_at', '', $admin);
});

it('invalidates gumroad license on revalidation when refunded', function () {
    config()->set('reward-loyalty.gumroad.product_id', 'test-product-id');
    config()->set('reward-loyalty.gumroad.api_url', 'https://api.gumroad.com/v2/licenses/verify');

    Http::fake([
        'api.gumroad.com/*' => Http::response([
            'success' => true,
            'purchase' => [
                'product_id' => 'test-product-id',
                'refunded' => true,
                'disputed' => false,
                'chargebacked' => false,
                'test' => false,
                'recurrence' => null,
            ],
        ], 200),
    ]);

    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    $settings = app(SettingsService::class);
    $settings->set('rewardloyalty.license_provider', 'gumroad', $admin);
    $settings->set('rewardloyalty.purchase_code', 'AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', $admin);
    $settings->set('rewardloyalty.license_status', 'active', $admin);
    $settings->set('rewardloyalty.last_validated_at', now()->subDays(2)->toDateTimeString(), $admin);

    $service = app(LicenseService::class);
    $result = $service->validate(force: true);

    expect($result['is_valid'])->toBeFalse();
    expect($result['status'])->toBe('inactive');

    // Verify stored status was persisted
    expect($settings->get('rewardloyalty.license_status'))->toBe('inactive');

    // Cleanup
    $settings->set('rewardloyalty.license_provider', 'envato', $admin);
    $settings->set('rewardloyalty.purchase_code', '', $admin);
    $settings->set('rewardloyalty.license_status', 'inactive', $admin);
    $settings->set('rewardloyalty.last_validated_at', '', $admin);
});

it('invalidates gumroad license when subscription conversion detected', function () {
    config()->set('reward-loyalty.gumroad.product_id', 'test-product-id');
    config()->set('reward-loyalty.gumroad.api_url', 'https://api.gumroad.com/v2/licenses/verify');

    Http::fake([
        'api.gumroad.com/*' => Http::response([
            'success' => true,
            'purchase' => [
                'product_id' => 'test-product-id',
                'refunded' => false,
                'disputed' => false,
                'chargebacked' => false,
                'test' => false,
                'recurrence' => 'monthly', // Was null at activation, now converted
            ],
        ], 200),
    ]);

    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    $settings = app(SettingsService::class);
    $settings->set('rewardloyalty.license_provider', 'gumroad', $admin);
    $settings->set('rewardloyalty.purchase_code', 'AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', $admin);
    $settings->set('rewardloyalty.license_status', 'active', $admin);
    $settings->set('rewardloyalty.last_validated_at', now()->subDays(2)->toDateTimeString(), $admin);

    $service = app(LicenseService::class);
    $result = $service->validate(force: true);

    expect($result['is_valid'])->toBeFalse();
    expect($result['status'])->toBe('inactive');

    // Cleanup
    $settings->set('rewardloyalty.license_provider', 'envato', $admin);
    $settings->set('rewardloyalty.purchase_code', '', $admin);
    $settings->set('rewardloyalty.license_status', 'inactive', $admin);
    $settings->set('rewardloyalty.last_validated_at', '', $admin);
});

it('hard-rejects disabled gumroad key without grace period', function () {
    config()->set('reward-loyalty.gumroad.product_id', 'test-product-id');
    config()->set('reward-loyalty.gumroad.api_url', 'https://api.gumroad.com/v2/licenses/verify');

    // Gumroad returns success: false (disabled/revoked key)
    Http::fake([
        'api.gumroad.com/*' => Http::response([
            'success' => false,
            'message' => 'That license has been disabled.',
        ], 200),
    ]);

    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    $settings = app(SettingsService::class);
    $settings->set('rewardloyalty.license_provider', 'gumroad', $admin);
    $settings->set('rewardloyalty.purchase_code', 'AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', $admin);
    $settings->set('rewardloyalty.license_status', 'active', $admin);
    // Set last_validated_at to recent so grace period would normally apply
    $settings->set('rewardloyalty.last_validated_at', now()->subHours(1)->toDateTimeString(), $admin);

    $service = app(LicenseService::class);
    $result = $service->validate(force: true);

    // Must be a hard rejection, NOT grace-period cached active
    expect($result['is_valid'])->toBeFalse();
    expect($result['status'])->toBe('inactive');
    expect($result['support_active'])->toBeFalse();

    // Must persist inactive in storage
    expect($settings->get('rewardloyalty.license_status'))->toBe('inactive');

    // Cleanup
    $settings->set('rewardloyalty.license_provider', 'envato', $admin);
    $settings->set('rewardloyalty.purchase_code', '', $admin);
    $settings->set('rewardloyalty.license_status', 'inactive', $admin);
    $settings->set('rewardloyalty.last_validated_at', '', $admin);
});

it('hard-rejects gumroad 404 with success false', function () {
    config()->set('reward-loyalty.gumroad.product_id', 'test-product-id');
    config()->set('reward-loyalty.gumroad.api_url', 'https://api.gumroad.com/v2/licenses/verify');

    // Gumroad returns 404 with explicit rejection JSON
    Http::fake([
        'api.gumroad.com/*' => Http::response([
            'success' => false,
            'message' => 'That license does not exist for the provided product.',
        ], 404),
    ]);

    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    $settings = app(SettingsService::class);
    $settings->set('rewardloyalty.license_provider', 'gumroad', $admin);
    $settings->set('rewardloyalty.purchase_code', 'AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', $admin);
    $settings->set('rewardloyalty.license_status', 'active', $admin);
    $settings->set('rewardloyalty.last_validated_at', now()->subHours(1)->toDateTimeString(), $admin);

    $service = app(LicenseService::class);
    $result = $service->validate(force: true);

    // Must hard-invalidate — NOT use grace period
    expect($result['is_valid'])->toBeFalse();
    expect($result['status'])->toBe('inactive');
    expect($settings->get('rewardloyalty.license_status'))->toBe('inactive');

    // Cleanup
    $settings->set('rewardloyalty.license_provider', 'envato', $admin);
    $settings->set('rewardloyalty.purchase_code', '', $admin);
    $settings->set('rewardloyalty.license_status', 'inactive', $admin);
    $settings->set('rewardloyalty.last_validated_at', '', $admin);
});

it('uses grace period for gumroad 500 server error', function () {
    config()->set('reward-loyalty.gumroad.product_id', 'test-product-id');
    config()->set('reward-loyalty.gumroad.api_url', 'https://api.gumroad.com/v2/licenses/verify');

    // Gumroad is down — returns 500
    Http::fake([
        'api.gumroad.com/*' => Http::response('Internal Server Error', 500),
    ]);

    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    $settings = app(SettingsService::class);
    $settings->set('rewardloyalty.license_provider', 'gumroad', $admin);
    $settings->set('rewardloyalty.purchase_code', 'AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', $admin);
    $settings->set('rewardloyalty.license_status', 'active', $admin);
    // Validated recently — grace period should keep it active
    $settings->set('rewardloyalty.last_validated_at', now()->subHours(1)->toDateTimeString(), $admin);

    $service = app(LicenseService::class);
    $result = $service->validate(force: true);

    // Must use grace period — NOT hard-invalidate
    expect($result['is_valid'])->toBeTrue();
    expect($settings->get('rewardloyalty.license_status'))->toBe('active');

    // Cleanup
    $settings->set('rewardloyalty.license_provider', 'envato', $admin);
    $settings->set('rewardloyalty.purchase_code', '', $admin);
    $settings->set('rewardloyalty.license_status', 'inactive', $admin);
    $settings->set('rewardloyalty.last_validated_at', '', $admin);
});

it('uses grace period for gumroad 429 rate limit', function () {
    config()->set('reward-loyalty.gumroad.product_id', 'test-product-id');
    config()->set('reward-loyalty.gumroad.api_url', 'https://api.gumroad.com/v2/licenses/verify');

    // Gumroad rate-limits — returns 429
    Http::fake([
        'api.gumroad.com/*' => Http::response('Too Many Requests', 429),
    ]);

    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    $settings = app(SettingsService::class);
    $settings->set('rewardloyalty.license_provider', 'gumroad', $admin);
    $settings->set('rewardloyalty.purchase_code', 'AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', $admin);
    $settings->set('rewardloyalty.license_status', 'active', $admin);
    $settings->set('rewardloyalty.last_validated_at', now()->subHours(1)->toDateTimeString(), $admin);

    $service = app(LicenseService::class);
    $result = $service->validate(force: true);

    // Must use grace period — NOT hard-invalidate
    expect($result['is_valid'])->toBeTrue();
    expect($settings->get('rewardloyalty.license_status'))->toBe('active');

    // Cleanup
    $settings->set('rewardloyalty.license_provider', 'envato', $admin);
    $settings->set('rewardloyalty.purchase_code', '', $admin);
    $settings->set('rewardloyalty.license_status', 'inactive', $admin);
    $settings->set('rewardloyalty.last_validated_at', '', $admin);
});

it('persists invalidation during background revalidation without admin auth', function () {
    config()->set('reward-loyalty.gumroad.product_id', 'test-product-id');
    config()->set('reward-loyalty.gumroad.api_url', 'https://api.gumroad.com/v2/licenses/verify');

    // Gumroad says refunded
    Http::fake([
        'api.gumroad.com/*' => Http::response([
            'success' => true,
            'purchase' => [
                'product_id' => 'test-product-id',
                'refunded' => true,
                'disputed' => false,
                'chargebacked' => false,
                'test' => false,
                'recurrence' => null,
            ],
        ], 200),
    ]);

    // Set up license state with admin, then clear admin auth
    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    $settings = app(SettingsService::class);
    $settings->set('rewardloyalty.license_provider', 'gumroad', $admin);
    $settings->set('rewardloyalty.purchase_code', 'AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', $admin);
    $settings->set('rewardloyalty.license_status', 'active', $admin);
    $settings->set('rewardloyalty.last_validated_at', now()->subDays(2)->toDateTimeString(), $admin);

    // Clear admin auth to simulate scheduled/background context
    \Illuminate\Support\Facades\Auth::guard('admin')->logout();

    $service = app(LicenseService::class);
    $result = $service->validate(force: true);

    expect($result['is_valid'])->toBeFalse();
    expect($result['status'])->toBe('inactive');

    // Critical: status must be persisted even without admin auth
    expect($settings->get('rewardloyalty.license_status'))->toBe('inactive');

    // Cleanup (re-auth to cleanup)
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);
    $settings->set('rewardloyalty.license_provider', 'envato', $admin);
    $settings->set('rewardloyalty.purchase_code', '', $admin);
    $settings->set('rewardloyalty.license_status', 'inactive', $admin);
    $settings->set('rewardloyalty.last_validated_at', '', $admin);
});

// ---------------------------------------------------------------------------
// UpdateService — Null-Token Guard
// ---------------------------------------------------------------------------

it('returns registration error when license token is null', function () {
    $settings = app(SettingsService::class);
    $licenseService = app(LicenseService::class);
    $updateService = app(UpdateService::class);

    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    // Simulate active license but no token (Gumroad without server registration)
    $settings->set('rewardloyalty.license_status', 'active', $admin);
    $settings->set('rewardloyalty.license_token', '', $admin);
    $settings->set('rewardloyalty.support_expires_at', now()->addMonths(3)->toDateTimeString(), $admin);

    $result = $updateService->checkForUpdates();

    expect($result)->toHaveKey('error');
    expect($result['error'])->toBe(trans('common.license.updates_require_registration'));
    expect($result['has_update'])->toBeFalse();

    // Cleanup
    $settings->set('rewardloyalty.license_status', 'inactive', $admin);
    $settings->set('rewardloyalty.license_token', '', $admin);
    $settings->set('rewardloyalty.support_expires_at', '', $admin);
});

// ---------------------------------------------------------------------------
// getStatus includes provider
// ---------------------------------------------------------------------------

it('includes provider in getStatus response', function () {
    $service = app(LicenseService::class);
    $status = $service->getStatus();

    expect($status)->toHaveKey('provider');
    expect($status['provider'])->toBeIn(['envato', 'gumroad', null]);
});

// ---------------------------------------------------------------------------
// Default config works without overrides
// ---------------------------------------------------------------------------

it('activates gumroad license using default config product_id', function () {
    // Do NOT override product_id — use the default from config/reward-loyalty.php
    $defaultProductId = config('reward-loyalty.gumroad.product_id');
    expect($defaultProductId)->not->toBeEmpty('Default gumroad.product_id must not be empty');

    Http::fake([
        'api.gumroad.com/*' => Http::response([
            'success' => true,
            'purchase' => [
                'product_id' => $defaultProductId,
                'license_key' => 'AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD',
                'refunded' => false,
                'disputed' => false,
                'chargebacked' => false,
                'test' => false,
                'created_at' => now()->subMonths(1)->toIso8601String(),
            ],
        ], 200),
        'rewardloyalty.co/*' => Http::response([
            'token' => 'jwt-test-token',
        ], 200),
    ]);

    $admin = new \App\Models\Admin();
    $admin->id = 1;
    $admin->email = 'admin@test.com';
    \Illuminate\Support\Facades\Auth::guard('admin')->setUser($admin);

    $service = app(LicenseService::class);
    $result = $service->activate('AAAAAAAA-BBBBBBBB-CCCCCCCC-DDDDDDDD', 'test.com');

    expect($result['success'])->toBeTrue();

    // Cleanup
    $settings = app(SettingsService::class);
    $settings->set('rewardloyalty.license_provider', 'envato', $admin);
    $settings->set('rewardloyalty.purchase_code', '', $admin);
    $settings->set('rewardloyalty.license_status', 'inactive', $admin);
    $settings->set('rewardloyalty.license_token', '', $admin);
    $settings->set('rewardloyalty.support_expires_at', '', $admin);
});
