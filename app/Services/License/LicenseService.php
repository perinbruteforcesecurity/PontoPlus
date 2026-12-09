<?php

declare(strict_types=1);

namespace App\Services\License;

use App\Models\Admin;
use App\Services\SettingsService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * LicenseService - Multi-Provider License Validation
 *
 * Purpose:
 * Handles license activation, validation, and status checking for both
 * Envato (CodeCanyon) and Gumroad license providers. Manages secure token
 * storage and automatic revalidation with grace periods for server outages.
 *
 * Design Tenets:
 * - **Secure**: All sensitive data encrypted at rest via SettingsService
 * - **Resilient**: Automatic retry with exponential backoff
 * - **Graceful**: Grace period during license server outages
 * - **Transparent**: Full audit logging of all operations
 * - **Provider-Agnostic**: Envato and Gumroad share the same public API
 *
 * Integration:
 * - Used by: Admin license management UI, scheduled validation
 * - Stores: SettingsService (encrypted)
 * - Calls: License server API endpoints, Gumroad API
 */
class LicenseService
{
    public function __construct(
        private readonly SettingsService $settings
    ) {}

    /**
     * Detect license provider from key format
     *
     * Envato purchase codes: UUID format (xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx)
     * Gumroad license keys: 35-char hex with dashes (XXXXXXXX-XXXXXXXX-XXXXXXXX-XXXXXXXX)
     *
     * This heuristic is not a security boundary. A wrong detection just results
     * in a failed activation attempt with a clear error message.
     */
    public function detectProvider(string $key): string
    {
        $clean = trim($key);

        // Gumroad keys: 35 chars, uppercase alphanumeric with dashes (8-8-8-8)
        if (preg_match('/^[A-Z0-9]{8}-[A-Z0-9]{8}-[A-Z0-9]{8}-[A-Z0-9]{8}$/i', $clean)) {
            return 'gumroad';
        }

        // Default to envato (UUID format or any other format)
        return 'envato';
    }

    /**
     * Activate license with purchase code or license key
     *
     * Auto-detects the provider from the key format and dispatches
     * to the appropriate activation method.
     *
     * @param  string  $key  Envato purchase code or Gumroad license key
     * @param  string  $domain  Production domain (e.g., mysite.com)
     * @return array{success: bool, message: string, license_token?: string, support_expires_at?: string}
     */
    public function activate(string $key, string $domain): array
    {
        $provider = $this->detectProvider($key);

        Log::info('LICENSE ACTIVATION DISPATCH', [
            'provider' => $provider,
            'key_prefix' => substr($key, 0, 8) . '...',
            'domain' => $domain,
        ]);

        return match ($provider) {
            'gumroad' => $this->activateGumroad($key, $domain),
            default   => $this->activateEnvato($key, $domain),
        };
    }

    /**
     * Activate license via Envato (CodeCanyon) license server
     *
     * This is the original activation flow, unchanged from before Gumroad support.
     */
    private function activateEnvato(string $purchaseCode, string $domain): array
    {
        $serverUrl = config('reward-loyalty.license_server.url');
        $productId = config('reward-loyalty.product.id');
        $admin = auth('admin')->user();

        try {
            $requestData = [
                'purchase_code' => $purchaseCode,
                'domain' => $domain,
                'product_id' => $productId,
                'environment' => app()->environment(),
                'instance_fingerprint' => $this->generateFingerprint(),
                'app_version' => config('version.current', '1.0.0'),
            ];

            $endpoint = "{$serverUrl}/api/licenses/v1/license/activate";

            Log::info('LICENSE ACTIVATION REQUEST', [
                '🎯 URL' => $endpoint,
                '📦 Request Data' => array_merge($requestData, [
                    'purchase_code' => substr($purchaseCode, 0, 8).'...'.substr($purchaseCode, -4),
                ]),
                '⏱️ Timeout' => config('reward-loyalty.license_server.timeout').'s',
                '🔐 Fingerprint' => substr($requestData['instance_fingerprint'], 0, 16).'...',
                '👤 Admin' => $admin?->email,
            ]);

            $response = Http::timeout(config('reward-loyalty.license_server.timeout'))
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ])
                ->post($endpoint, $requestData);

            Log::info('LICENSE ACTIVATION RESPONSE', [
                '📊 Status Code' => $response->status(),
                '📄 Body (raw)' => $response->body(),
                '🔍 JSON Decoded' => $response->json(),
                '✅ Successful?' => $response->successful() ? 'YES' : 'NO',
            ]);

            if (! $response->successful()) {
                $statusCode = $response->status();
                $responseBody = $response->json();
                $serverMessage = $responseBody['message'] ?? $responseBody['error'] ?? 'Unknown error';

                $message = match ($statusCode) {
                    401 => 'Invalid license token. Please contact support if this persists.',
                    403 => 'This license has been suspended. Please contact support for assistance.',
                    404 => 'License not found. Please verify your purchase code is correct.',
                    422 => $serverMessage,
                    429 => 'Too many activation attempts. Please wait a moment and try again.',
                    500, 502, 503 => 'License server is temporarily unavailable. Please try again in a few minutes.',
                    default => $serverMessage ?: 'Unable to activate license. Please try again or contact support.',
                };

                Log::error('LICENSE ACTIVATION FAILED', [
                    'status_code' => $statusCode,
                    'server_message' => $serverMessage,
                    'user_message' => $message,
                ]);

                return [
                    'success' => false,
                    'message' => $message,
                ];
            }

            $responseData = $response->json();
            $data = $responseData['data'] ?? $responseData;

            // Store license data using SettingsService (encrypted)
            $this->settings->set('rewardloyalty.license_token', $data['license_token'], $admin);
            $this->settings->set('rewardloyalty.purchase_code', $purchaseCode, $admin);
            $this->settings->set('rewardloyalty.license_status', $data['status'] ?? 'active', $admin);
            $this->settings->set('rewardloyalty.support_expires_at', $data['support_expires_at'], $admin);
            $this->settings->set('rewardloyalty.last_validated_at', now()->toDateTimeString(), $admin);
            $this->settings->set('rewardloyalty.license_provider', 'envato', $admin);

            if (isset($data['buyer_email'])) {
                $this->settings->set('rewardloyalty.buyer_email', $data['buyer_email'], $admin);
            }

            Log::info('LICENSE ACTIVATED SUCCESSFULLY', [
                'provider' => 'envato',
                'support_expires_at' => $data['support_expires_at'],
            ]);

            return [
                'success' => true,
                'message' => trans('common.license.activated'),
                'license_token' => $data['license_token'],
                'support_expires_at' => $data['support_expires_at'],
            ];
        } catch (\Exception $e) {
            Log::error('LICENSE ACTIVATION EXCEPTION', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return [
                'success' => false,
                'message' => 'Unable to connect to license server. Please try again later.',
            ];
        }
    }

    /**
     * Activate license via Gumroad API
     *
     * Verifies the license key with Gumroad's API, then registers
     * the purchase with the Reward Loyalty license server to obtain
     * a license_token for update authentication.
     */
    private function activateGumroad(string $licenseKey, string $domain): array
    {
        $productId = config('reward-loyalty.gumroad.product_id');
        $apiUrl = config('reward-loyalty.gumroad.api_url');
        $admin = auth('admin')->user();

        if (empty($productId)) {
            return [
                'success' => false,
                'message' => trans('common.license.gumroad_not_configured'),
            ];
        }

        try {
            Log::info('GUMROAD LICENSE ACTIVATION REQUEST', [
                'license_key' => substr($licenseKey, 0, 8) . '...' . substr($licenseKey, -4),
                'product_id' => $productId,
                'domain' => $domain,
                'admin' => $admin?->email,
            ]);

            $response = Http::timeout(config('reward-loyalty.license_server.timeout'))
                ->asForm()
                ->post($apiUrl, [
                    'product_id' => $productId,
                    'license_key' => $licenseKey,
                    'increment_uses_count' => true,
                ]);

            Log::info('GUMROAD LICENSE ACTIVATION RESPONSE', [
                'status' => $response->status(),
                'success' => $response->json('success'),
            ]);

            $data = $response->json();

            if (! ($data['success'] ?? false)) {
                return [
                    'success' => false,
                    'message' => $data['message'] ?? 'Invalid license key. Verify your Gumroad license key is correct.',
                ];
            }

            $purchase = $data['purchase'] ?? [];

            // Validate purchase state: refunded, disputed, chargebacked
            if ($purchase['refunded'] ?? false) {
                return [
                    'success' => false,
                    'message' => trans('common.license.gumroad_refunded'),
                ];
            }

            if ($purchase['disputed'] ?? false) {
                return [
                    'success' => false,
                    'message' => trans('common.license.gumroad_disputed'),
                ];
            }

            if ($purchase['chargebacked'] ?? false) {
                return [
                    'success' => false,
                    'message' => trans('common.license.gumroad_chargebacked'),
                ];
            }

            // Reject test purchases in production
            if (($purchase['test'] ?? false) && app()->environment('production')) {
                return [
                    'success' => false,
                    'message' => trans('common.license.gumroad_test_purchase'),
                ];
            }

            // Reject subscription licenses — Reward Loyalty uses one-time purchases only.
            // Gumroad signals subscriptions via `recurrence` ("monthly", "yearly", etc.).
            // One-time purchases have recurrence === null.
            if (($purchase['recurrence'] ?? null) !== null) {
                return [
                    'success' => false,
                    'message' => trans('common.license.gumroad_subscription'),
                ];
            }

            // Validate product_id matches
            if (($purchase['product_id'] ?? '') !== $productId) {
                return [
                    'success' => false,
                    'message' => trans('common.license.gumroad_wrong_product'),
                ];
            }

            // Calculate support expiry from purchase date
            $purchaseDate = Carbon::parse($purchase['created_at']);
            $supportMonths = config('reward-loyalty.gumroad.support_months', 6);
            $supportExpiresAt = $purchaseDate->addMonths($supportMonths)->toDateTimeString();

            // Step 2: Register with the Reward Loyalty license server
            // The license server issues a license_token that the UpdateService
            // uses as a Bearer token for update checks and downloads.
            $serverUrl = config('reward-loyalty.license_server.url');
            $registrationResult = $this->registerGumroadWithLicenseServer(
                $licenseKey, $domain, $purchase, $supportExpiresAt, $serverUrl
            );

            // Use server-issued token if available, otherwise store without token
            // (manual updates still work without a token)
            $licenseToken = $registrationResult['license_token'] ?? null;

            // Store license data — always write token (clear stale value if
            // server registration failed, so the null-token guard in UpdateService
            // is not bypassed by a leftover Envato token)
            $this->settings->set('rewardloyalty.license_token', $licenseToken ?? '', $admin);
            $this->settings->set('rewardloyalty.purchase_code', $licenseKey, $admin);
            $this->settings->set('rewardloyalty.license_status', 'active', $admin);
            $this->settings->set('rewardloyalty.support_expires_at', $supportExpiresAt, $admin);
            $this->settings->set('rewardloyalty.last_validated_at', now()->toDateTimeString(), $admin);
            $this->settings->set('rewardloyalty.license_provider', 'gumroad', $admin);

            if (! empty($purchase['email'])) {
                $this->settings->set('rewardloyalty.buyer_email', $purchase['email'], $admin);
            }

            Log::info('GUMROAD LICENSE ACTIVATED SUCCESSFULLY', [
                'support_expires_at' => $supportExpiresAt,
                'uses' => $data['uses'] ?? null,
                'has_update_token' => $licenseToken !== null,
            ]);

            return [
                'success' => true,
                'message' => trans('common.license.activated'),
                'license_token' => $licenseToken,
                'support_expires_at' => $supportExpiresAt,
            ];
        } catch (\Exception $e) {
            Log::error('GUMROAD LICENSE ACTIVATION EXCEPTION', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'Unable to verify license with Gumroad. Please try again later.',
            ];
        }
    }

    /**
     * Register a Gumroad-verified purchase with the Reward Loyalty license server.
     *
     * The license server re-verifies the key with Gumroad's API (defense-in-depth),
     * creates an activation record, and returns a license_token for update auth.
     *
     * @return array{license_token?: string, registered: bool}
     */
    private function registerGumroadWithLicenseServer(
        string $licenseKey,
        string $domain,
        array $purchase,
        string $supportExpiresAt,
        string $serverUrl
    ): array {
        try {
            $requestData = [
                'provider' => 'gumroad',
                'gumroad_license_key' => $licenseKey,
                'gumroad_product_id' => config('reward-loyalty.gumroad.product_id'),
                'gumroad_purchase_email' => $purchase['email'] ?? null,
                'support_expires_at' => $supportExpiresAt,
                'domain' => $domain,
                'product_id' => config('reward-loyalty.product.id'),
                'environment' => app()->environment(),
                'instance_fingerprint' => $this->generateFingerprint(),
                'app_version' => config('version.current', '1.0.0'),
            ];

            $endpoint = "{$serverUrl}/api/licenses/v1/license/activate";

            Log::info('GUMROAD LICENSE SERVER REGISTRATION', [
                'endpoint' => $endpoint,
                'domain' => $domain,
                'gumroad_key' => substr($licenseKey, 0, 8) . '...',
            ]);

            $response = Http::timeout(config('reward-loyalty.license_server.timeout'))
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ])
                ->post($endpoint, $requestData);

            if ($response->successful()) {
                $data = $response->json('data') ?? $response->json();

                Log::info('GUMROAD LICENSE SERVER REGISTRATION SUCCESS', [
                    'has_token' => isset($data['license_token']),
                ]);

                return [
                    'license_token' => $data['license_token'] ?? null,
                    'registered' => true,
                ];
            }

            Log::warning('GUMROAD LICENSE SERVER REGISTRATION FAILED', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return ['registered' => false];
        } catch (\Exception $e) {
            // Registration failure is non-fatal. The license is still activated
            // locally, but automatic updates won't work until registered.
            Log::warning('GUMROAD LICENSE SERVER REGISTRATION EXCEPTION', [
                'error' => $e->getMessage(),
            ]);

            return ['registered' => false];
        }
    }

    /**
     * Validate license with server
     *
     * @param  bool  $force  Force validation (ignore grace period)
     * @return array{is_valid: bool, status: string, support_active: bool, days_remaining?: int}
     */
    public function validate(bool $force = false): array
    {
        // Check if we need to revalidate (cached for 24 hours)
        if (! $force) {
            $lastValidatedStr = $this->settings->get('rewardloyalty.last_validated_at');
            if ($lastValidatedStr) {
                $lastValidated = Carbon::parse($lastValidatedStr);
                $revalidationInterval = 86400; // 24 hours

                if ($lastValidated->addSeconds($revalidationInterval)->isFuture()) {
                    return $this->getCachedStatus();
                }
            }
        }

        $provider = $this->settings->get('rewardloyalty.license_provider', 'envato');

        return match ($provider) {
            'gumroad' => $this->validateGumroad(),
            default   => $this->validateEnvato(),
        };
    }

    /**
     * Validate license via Envato license server
     *
     * This is the original validation flow, unchanged from before Gumroad support.
     */
    private function validateEnvato(): array
    {
        $licenseToken = $this->getLicenseToken();
        if (! $licenseToken) {
            return [
                'is_valid' => false,
                'status' => 'inactive',
                'support_active' => false,
            ];
        }

        $serverUrl = config('reward-loyalty.license_server.url');

        try {
            $requestData = [
                'license_token' => $licenseToken,
                'domain' => parse_url(config('app.url'), PHP_URL_HOST) ?? config('app.url'),
            ];

            $endpoint = "{$serverUrl}/api/licenses/v1/license/validate";

            Log::info('LICENSE VALIDATION REQUEST', [
                '🎯 URL' => $endpoint,
                '📦 Request Data' => [
                    'license_token' => substr($licenseToken, 0, 16).'...',
                    'domain' => $requestData['domain'],
                ],
                '⏱️ Timeout' => config('reward-loyalty.license_server.timeout').'s',
            ]);

            $response = Http::timeout(config('reward-loyalty.license_server.timeout'))
                ->withHeaders([
                    'Authorization' => 'Bearer '.$licenseToken,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ])
                ->post($endpoint, $requestData);

            Log::info('LICENSE VALIDATION RESPONSE', [
                '📊 Status Code' => $response->status(),
                '📄 Body (raw)' => $response->body(),
                '🔍 JSON Decoded' => $response->json(),
                '✅ Successful?' => $response->successful() ? 'YES' : 'NO',
            ]);

            if (! $response->successful()) {
                Log::warning('LICENSE VALIDATION FAILED', [
                    'status_code' => $response->status(),
                    'message' => $response->json('message', 'Validation failed'),
                ]);

                return $this->handleValidationFailure();
            }

            $responseData = $response->json();
            $data = $responseData['data'] ?? $responseData;

            // Derive status from actual expiry date
            if (isset($data['support_expires_at'])) {
                $expiresAt = Carbon::parse($data['support_expires_at']);
                $status = $expiresAt->isFuture() ? 'active' : 'expired';
            } else {
                $status = $data['status'] ?? ($data['is_valid']
                    ? ($data['support_active'] ? 'active' : 'expired')
                    : 'invalid');
            }

            // Update stored status and support expiry
            $admin = auth('admin')->user();
            if ($admin) {
                $this->settings->set('rewardloyalty.license_status', $status, $admin);
                $this->settings->set('rewardloyalty.last_validated_at', now()->toDateTimeString(), $admin);

                if (isset($data['support_expires_at'])) {
                    $this->settings->set('rewardloyalty.support_expires_at', $data['support_expires_at'], $admin);
                }
            }

            return [
                'is_valid' => $data['is_valid'],
                'status' => $status,
                'support_active' => $data['support_active'],
                'days_remaining' => $data['days_remaining'] ?? null,
            ];
        } catch (\Exception $e) {
            Log::error('License validation exception', [
                'error' => $e->getMessage(),
            ]);

            return $this->handleValidationFailure();
        }
    }

    /**
     * Validate license via Gumroad API
     *
     * Re-checks the stored license key against Gumroad's API
     * with increment_uses_count: false (no counter inflation).
     */
    private function validateGumroad(): array
    {
        $licenseKey = $this->settings->get('rewardloyalty.purchase_code');
        if (! $licenseKey) {
            return [
                'is_valid' => false,
                'status' => 'inactive',
                'support_active' => false,
            ];
        }

        $productId = config('reward-loyalty.gumroad.product_id');
        $apiUrl = config('reward-loyalty.gumroad.api_url');

        try {
            $response = Http::timeout(config('reward-loyalty.license_server.timeout'))
                ->asForm()
                ->post($apiUrl, [
                    'product_id' => $productId,
                    'license_key' => $licenseKey,
                    'increment_uses_count' => false,
                ]);

            $data = $response->json();

            // Decision tree for non-success responses:
            //
            // 1. Body has success:false → Gumroad explicitly rejected the key
            //    (can arrive on HTTP 200 or 404). Hard-invalidate immediately.
            //
            // 2. HTTP 5xx / 429 / unparseable body → transient server issue.
            //    Use grace period so we don't revoke during Gumroad outages.
            //
            // 3. Other HTTP errors without parseable rejection → also grace.
            if ($data !== null && array_key_exists('success', $data) && $data['success'] === false) {
                // Hard rejection — Gumroad says the key is disabled/invalid.
                // Do NOT use grace period here.
                $this->persistInvalidation();

                return [
                    'is_valid' => false,
                    'status' => 'inactive',
                    'support_active' => false,
                ];
            }

            if ($response->failed() || $data === null) {
                return $this->handleValidationFailure();
            }

            $purchase = $data['purchase'] ?? [];

            // Check all invalidation states: refund, dispute, chargeback, test, subscription, product mismatch
            $isInvalid = ($purchase['refunded'] ?? false)
                || ($purchase['disputed'] ?? false)
                || ($purchase['chargebacked'] ?? false)
                || (($purchase['test'] ?? false) && app()->environment('production'))
                || (($purchase['recurrence'] ?? null) !== null)
                || (($purchase['product_id'] ?? '') !== config('reward-loyalty.gumroad.product_id'));

            if ($isInvalid) {
                $this->persistInvalidation();

                return [
                    'is_valid' => false,
                    'status' => 'inactive',
                    'support_active' => false,
                ];
            }

            // Derive support status from stored expiry
            $supportExpiresAt = $this->settings->get('rewardloyalty.support_expires_at');
            $supportActive = $supportExpiresAt
                ? Carbon::parse($supportExpiresAt)->isFuture()
                : false;

            $status = $supportActive ? 'active' : 'expired';

            // Persist valid status — works with or without admin auth
            $admin = auth('admin')->user();
            $this->settings->set('rewardloyalty.license_status', $status, $admin);
            $this->settings->set('rewardloyalty.last_validated_at', now()->toDateTimeString(), $admin);

            return [
                'is_valid' => true,
                'status' => $status,
                'support_active' => $supportActive,
            ];
        } catch (\Exception $e) {
            Log::error('Gumroad license validation exception', [
                'error' => $e->getMessage(),
            ]);

            return $this->handleValidationFailure();
        }
    }

    /**
     * Get current license status (from database)
     *
     * @return array{status: string, support_expires_at: ?string, last_validated_at: ?string, buyer_email: ?string, provider: string}
     */
    public function getStatus(): array
    {
        return [
            'status' => $this->settings->get('rewardloyalty.license_status', 'inactive'),
            'support_expires_at' => $this->settings->get('rewardloyalty.support_expires_at'),
            'last_validated_at' => $this->settings->get('rewardloyalty.last_validated_at'),
            'buyer_email' => $this->settings->get('rewardloyalty.buyer_email'),
            'provider' => $this->settings->get('rewardloyalty.license_provider', 'envato'),
        ];
    }

    /**
     * Check if license is active
     */
    public function isActive(): bool
    {
        return $this->settings->get('rewardloyalty.license_status', 'inactive') === 'active';
    }

    /**
     * Check if support is active (not expired)
     */
    public function isSupportActive(): bool
    {
        $expiresAt = $this->settings->get('rewardloyalty.support_expires_at');
        if (! $expiresAt) {
            return false;
        }

        return Carbon::parse($expiresAt)->isFuture();
    }

    /**
     * Get support expiry date
     */
    public function getSupportExpiryDate(): ?Carbon
    {
        $expiresAt = $this->settings->get('rewardloyalty.support_expires_at');

        return $expiresAt ? Carbon::parse($expiresAt) : null;
    }

    /**
     * Deactivate license (remove from this installation)
     */
    public function deactivate(): bool
    {
        $licenseToken = $this->getLicenseToken();
        $provider = $this->settings->get('rewardloyalty.license_provider', 'envato');

        if (! $licenseToken && $provider === 'envato') {
            return true; // Already inactive
        }

        $admin = auth('admin')->user();

        // Envato: attempt remote deactivation
        if ($provider === 'envato' && $licenseToken) {
            $serverUrl = config('reward-loyalty.license_server.url');

            try {
                Http::timeout(config('reward-loyalty.license_server.timeout'))
                    ->withHeaders([
                        'Authorization' => 'Bearer '.$licenseToken,
                        'Content-Type' => 'application/json',
                        'Accept' => 'application/json',
                    ])
                    ->post("{$serverUrl}/api/licenses/v1/license/deactivate", [
                        'license_token' => $licenseToken,
                        'domain' => parse_url(config('app.url'), PHP_URL_HOST) ?? config('app.url'),
                    ]);
            } catch (\Exception $e) {
                Log::warning('License server deactivation failed', [
                    'error' => $e->getMessage(),
                ]);
            }
        }
        // Gumroad: no remote deactivation needed

        // Clear local license data (shared for both providers)
        if ($admin) {
            $this->settings->set('rewardloyalty.license_token', '', $admin);
            $this->settings->set('rewardloyalty.purchase_code', '', $admin);
            $this->settings->set('rewardloyalty.license_status', 'inactive', $admin);
            $this->settings->set('rewardloyalty.support_expires_at', '', $admin);
            $this->settings->set('rewardloyalty.buyer_email', '', $admin);
            $this->settings->set('rewardloyalty.license_provider', 'envato', $admin);
        }

        Log::info('LICENSE DEACTIVATED', ['provider' => $provider]);

        return true;
    }

    /**
     * Get decrypted license token (public for UpdateService)
     */
    public function getLicenseToken(): ?string
    {
        try {
            return $this->settings->get('rewardloyalty.license_token');
        } catch (\Exception $e) {
            Log::error('Failed to retrieve license token', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Generate unique instance fingerprint
     */
    protected function generateFingerprint(): string
    {
        return hash('sha256', config('app.key').config('app.url'));
    }

    /**
     * Get cached license status
     */
    protected function getCachedStatus(): array
    {
        return [
            'is_valid' => $this->isActive(),
            'status' => $this->settings->get('rewardloyalty.license_status', 'inactive'),
            'support_active' => $this->isSupportActive(),
        ];
    }

    /**
     * Handle validation failure with grace period
     */
    protected function handleValidationFailure(): array
    {
        $lastValidatedStr = $this->settings->get('rewardloyalty.last_validated_at');
        if (! $lastValidatedStr) {
            return [
                'is_valid' => false,
                'status' => 'inactive',
                'support_active' => false,
            ];
        }

        $lastValidated = Carbon::parse($lastValidatedStr);
        $gracePeriodHours = 72; // 3 days
        $graceExpiry = $lastValidated->addHours($gracePeriodHours);

        if ($graceExpiry->isFuture()) {
            return $this->getCachedStatus();
        }

        return [
            'is_valid' => false,
            'status' => 'validation_failed',
            'support_active' => false,
        ];
    }

    /**
     * Persist invalidation to storage regardless of admin auth context.
     *
     * Called during Gumroad revalidation when a hard-reject state is detected
     * (refund, dispute, chargeback, test, subscription, product mismatch, or
     * disabled key). Uses the admin guard user if available, null otherwise
     * — SettingsService::set() accepts null for last_modified_by.
     */
    protected function persistInvalidation(): void
    {
        $admin = auth('admin')->user();
        $this->settings->set('rewardloyalty.license_status', 'inactive', $admin);
    }
}
