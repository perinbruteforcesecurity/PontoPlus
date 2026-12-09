<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Google Wallet Pass Integration Service
 *
 * Central service for all Google Wallet pass operations. Handles class/object
 * CRUD, JWT generation for save URLs, and connection testing. All REST API
 * calls are made via the official Google API client library.
 *
 * Architecture:
 * - Classes represent the pass template (card design, program name, colors)
 * - Objects represent a per-member instance (balance, stamps, barcode)
 * - Save URLs use ID-only JWTs signed locally (zero HTTP calls during render)
 * - All provisioning happens on lifecycle events (enrollment, enablement)
 *
 * @see config/integrations.php → google_wallet
 * @see .ai/3000-RewardLoyalty-Google-Wallet.md
 */

namespace App\Services;

use App\Jobs\ProvisionGoogleWalletPass;
use App\Models\Card;
use App\Models\Member;
use App\Models\StampCard;
use App\Models\Voucher;
use Firebase\JWT\JWT;
use Google\Client as GoogleClient;
use Google\Service\Walletobjects;
use Google\Service\Walletobjects\Barcode;
use Google\Service\Walletobjects\GenericClass;
use Google\Service\Walletobjects\GenericObject;
use Google\Service\Walletobjects\Image;
use Google\Service\Walletobjects\ImageUri;
use Google\Service\Walletobjects\LocalizedString;
use Google\Service\Walletobjects\LoyaltyClass;
use Google\Service\Walletobjects\LoyaltyObject;
use Google\Service\Walletobjects\LoyaltyPoints;
use Google\Service\Walletobjects\LoyaltyPointsBalance;
use Google\Service\Walletobjects\OfferClass;
use Google\Service\Walletobjects\OfferObject;
use Google\Service\Walletobjects\TextModuleData;
use Google\Service\Walletobjects\TimeInterval;
use Google\Service\Walletobjects\TranslatedString;
use Google\Service\Walletobjects\Uri;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class GoogleWalletService
{
    /**
     * When true, dispatchProvisionIfEnabled() returns immediately.
     * Used during seeding to prevent hundreds of synchronous API calls.
     */
    public static bool $suspended = false;

    private Walletobjects $walletClient;

    private string $issuerId;

    private array $credentials;

    public function __construct()
    {
        $this->issuerId = config('integrations.google_wallet.issuer_id');

        // Load credentials from JSON string or file path
        $credentialsJson = config('integrations.google_wallet.credentials_json');
        $credentialsPath = config('integrations.google_wallet.credentials_path');

        if ($credentialsJson) {
            $this->credentials = json_decode($credentialsJson, true);
        } elseif ($credentialsPath) {
            $fullPath = base_path($credentialsPath);
            if (! file_exists($fullPath)) {
                throw new \RuntimeException("Google Wallet credentials file not found: {$fullPath}");
            }
            $this->credentials = json_decode(file_get_contents($fullPath), true);
        } else {
            throw new \RuntimeException('Google Wallet credentials not configured.');
        }

        $client = new GoogleClient();
        $client->setAuthConfig($this->credentials);
        $client->addScope('https://www.googleapis.com/auth/wallet_object.issuer');

        $this->walletClient = new Walletobjects($client);
    }

    /**
     * Set a bounded HTTP timeout on the underlying Google API client.
     *
     * Used by the member-facing save() controller to enforce a tight
     * time budget (~3 seconds) for synchronous provisioning. Does NOT
     * affect queued jobs — they create their own service instance via
     * the container and use the default (unlimited) timeout.
     *
     * @return $this
     */
    public function withHttpTimeout(int $connectTimeout, int $readTimeout): static
    {
        /** @var \Google\Client $googleClient */
        $googleClient = $this->walletClient->getClient();
        $googleClient->setHttpClient(
            new \GuzzleHttp\Client([
                'connect_timeout' => $connectTimeout,
                'timeout'         => $readTimeout,
            ])
        );

        return $this;
    }

    // ─── Loyalty Card (LoyaltyClass / LoyaltyObject) ────────────────────

    /**
     * Create or update a Google Wallet LoyaltyClass from a Card.
     *
     * @return string The class ID
     */
    public function createOrUpdateLoyaltyClass(Card $card): string
    {
        $classId = $this->buildClassId($card, 'loyalty');

        $classData = [
            'id' => $classId,
            'issuerName' => $card->partner->name ?? config('default.app_name'),
            'programName' => $card->getTranslation('title', app()->getLocale()),
            'programLogo' => $this->buildImageUri($card->getFirstMediaUrl('logo', 'md'))
                ?? $this->buildDefaultLogo($card->bg_color ?? '#1a1a2e'),
            'hexBackgroundColor' => $card->bg_color ?? '#1a1a2e',
            'reviewStatus' => config('integrations.google_wallet.defaults.review_status'),
            'homepageUri' => new Uri([
                'uri' => config('integrations.google_wallet.defaults.homepage_url'),
                'description' => config('default.app_name'),
            ]),
        ];

        // heroImage is optional, only include when a background image exists
        $heroImage = $this->buildImageUri($card->getFirstMediaUrl('background', 'md'));
        if ($heroImage) {
            $classData['heroImage'] = $heroImage;
        }

        $loyaltyClass = new LoyaltyClass($classData);

        try {
            $this->walletClient->loyaltyclass->get($classId);
            $this->walletClient->loyaltyclass->update($classId, $loyaltyClass);
        } catch (\Google\Service\Exception $e) {
            if ($e->getCode() === 404) {
                $this->walletClient->loyaltyclass->insert($loyaltyClass);
            } else {
                throw $e;
            }
        }

        return $classId;
    }

    /**
     * Create or update a Google Wallet LoyaltyObject for a member.
     *
     * @return string The object ID
     */
    public function createOrUpdateLoyaltyObject(Card $card, Member $member): string
    {
        $classId = $this->buildClassId($card, 'loyalty');
        $objectId = $this->buildObjectId($card, $member, 'loyalty');

        $balance = $card->getMemberBalance($member);

        $loyaltyObject = new LoyaltyObject([
            'id' => $objectId,
            'classId' => $classId,
            'state' => 'ACTIVE',
            'accountId' => $member->unique_identifier ?? $member->member_number ?? substr($member->id, 0, 12),
            'accountName' => $member->name ?? $member->email ?? 'Member',
            'loyaltyPoints' => new LoyaltyPoints([
                'label' => trans('common.points'),
                'balance' => new LoyaltyPointsBalance([
                    'int' => $balance,
                ]),
            ]),
            'barcode' => new Barcode([
                'type' => 'QR_CODE',
                'value' => route('staff.earn.points', [
                    'member_identifier' => $member->unique_identifier ?? $member->member_number ?? $member->id,
                    'card_identifier' => $card->unique_identifier ?? $card->id,
                ]),
                'alternateText' => $member->unique_identifier ?? $member->member_number ?? '',
            ]),
        ]);

        try {
            $this->walletClient->loyaltyobject->get($objectId);
            $this->walletClient->loyaltyobject->patch($objectId, $loyaltyObject);
        } catch (\Google\Service\Exception $e) {
            if ($e->getCode() === 404) {
                $this->walletClient->loyaltyobject->insert($loyaltyObject);
            } else {
                throw $e;
            }
        }

        return $objectId;
    }

    // ─── Stamp Card (GenericClass / GenericObject) ──────────────────────

    /**
     * Create or update a Google Wallet GenericClass from a StampCard.
     *
     * GenericClass only has shared template fields. Visual fields (header,
     * logo, cardTitle, hexBackgroundColor) are set on GenericObject.
     *
     * @return string The class ID
     */
    public function createOrUpdateGenericClass(StampCard $stampCard): string
    {
        $classId = $this->buildClassId($stampCard, 'stamp');

        $genericClass = new GenericClass([
            'id' => $classId,
            'multipleDevicesAndHoldersAllowedStatus' => 'ONE_USER_ALL_DEVICES',
        ]);

        try {
            $this->walletClient->genericclass->get($classId);
            $this->walletClient->genericclass->update($classId, $genericClass);
        } catch (\Google\Service\Exception $e) {
            if ($e->getCode() === 404) {
                $this->walletClient->genericclass->insert($genericClass);
            } else {
                throw $e;
            }
        }

        return $classId;
    }

    /**
     * Create or update a Google Wallet GenericObject for a member's stamp card.
     *
     * @return string The object ID
     */
    public function createOrUpdateGenericObject(StampCard $stampCard, Member $member): string
    {
        $classId = $this->buildClassId($stampCard, 'stamp');
        $objectId = $this->buildObjectId($stampCard, $member, 'stamp');

        $progress = $stampCard->getMemberProgress($member);
        $currentStamps = $progress?->current_stamps ?? 0;
        $stampsRequired = $stampCard->stamps_required;

        $objectData = [
            'id' => $objectId,
            'classId' => $classId,
            'genericType' => 'GENERIC_TYPE_UNSPECIFIED',
            'state' => 'ACTIVE',
            'cardTitle' => new LocalizedString([
                'defaultValue' => new TranslatedString([
                    'value' => $stampCard->partner->name ?? config('default.app_name'),
                    'language' => app()->getLocale(),
                ]),
            ]),
            'header' => new LocalizedString([
                'defaultValue' => new TranslatedString([
                    'value' => $stampCard->getTranslation('title', app()->getLocale()),
                    'language' => app()->getLocale(),
                ]),
            ]),
            'subheader' => new LocalizedString([
                'defaultValue' => new TranslatedString([
                    'value' => $stampCard->partner->name ?? '',
                    'language' => app()->getLocale(),
                ]),
            ]),
            'hexBackgroundColor' => $stampCard->bg_color ?? '#1a1a2e',
            'textModulesData' => [
                new TextModuleData([
                    'header' => trans('common.progress'),
                    'body' => "{$currentStamps} / {$stampsRequired}",
                    'id' => 'stamps_progress',
                ]),
                new TextModuleData([
                    'header' => trans('common.reward'),
                    'body' => $stampCard->getTranslation('reward_title', app()->getLocale()) ?? '',
                    'id' => 'reward_info',
                ]),
            ],
            'barcode' => new Barcode([
                'type' => 'QR_CODE',
                'value' => route('staff.stamps.claim.show', [
                    'member_identifier' => $member->unique_identifier ?? $member->member_number ?? $member->id,
                    'stamp_card_id' => $stampCard->id,
                ]),
            ]),
        ];

        // Logo: use the stamp card's uploaded logo, or fall back to the default
        $objectData['logo'] = $this->buildImageUri($stampCard->getFirstMediaUrl('logo', 'md'))
            ?? $this->buildDefaultLogo($stampCard->bg_color ?? '#1a1a2e');

        $genericObject = new GenericObject($objectData);

        try {
            $this->walletClient->genericobject->get($objectId);
            $this->walletClient->genericobject->patch($objectId, $genericObject);
        } catch (\Google\Service\Exception $e) {
            if ($e->getCode() === 404) {
                $this->walletClient->genericobject->insert($genericObject);
            } else {
                throw $e;
            }
        }

        return $objectId;
    }

    // ─── Voucher (OfferClass / OfferObject) ─────────────────────────────

    /**
     * Create or update a Google Wallet OfferClass from a Voucher.
     *
     * @return string The class ID
     */
    public function createOrUpdateOfferClass(Voucher $voucher): string
    {
        $classId = $this->buildClassId($voucher, 'offer');

        $classData = [
            'id' => $classId,
            'issuerName' => $voucher->creator?->name ?? config('default.app_name'),
            'title' => $voucher->getTranslation('title', app()->getLocale()) ?? $voucher->code,
            'provider' => $voucher->creator?->name ?? config('default.app_name'),
            'redemptionChannel' => 'INSTORE',
            'hexBackgroundColor' => $voucher->bg_color ?? '#1a1a2e',
            'reviewStatus' => config('integrations.google_wallet.defaults.review_status'),
            'homepageUri' => new Uri([
                'uri' => config('integrations.google_wallet.defaults.homepage_url'),
            ]),
        ];

        // titleImage: use the voucher's logo, or the partner's logo, or a default
        $titleImage = $this->buildImageUri($voucher->getFirstMediaUrl('logo', 'md'))
            ?? $this->buildImageUri($voucher->creator?->getFirstMediaUrl('logo', 'md'))
            ?? $this->buildDefaultLogo($voucher->bg_color ?? '#1a1a2e');
        $classData['titleImage'] = $titleImage;

        // heroImage is optional, only include when a background image exists
        $heroImage = $this->buildImageUri($voucher->getFirstMediaUrl('background', 'md'));
        if ($heroImage) {
            $classData['heroImage'] = $heroImage;
        }

        $offerClass = new OfferClass($classData);

        try {
            $this->walletClient->offerclass->get($classId);
            $this->walletClient->offerclass->update($classId, $offerClass);
        } catch (\Google\Service\Exception $e) {
            if ($e->getCode() === 404) {
                $this->walletClient->offerclass->insert($offerClass);
            } else {
                throw $e;
            }
        }

        return $classId;
    }

    /**
     * Create or update a Google Wallet OfferObject for a member's voucher.
     *
     * State resolution per spec (.ai/3000 §State Matrix):
     * - COMPLETED: member has any completed redemption for this voucher
     * - EXPIRED:   voucher is expired or exhausted at the voucher level
     * - ACTIVE:    all other cases
     *
     * @return string The object ID
     */
    public function createOrUpdateOfferObject(Voucher $voucher, Member $member): string
    {
        $classId = $this->buildClassId($voucher, 'offer');
        $objectId = $this->buildObjectId($voucher, $member, 'offer');

        // Determine per-member state per spec: "Voucher redeemed → state → COMPLETED"
        $state = 'ACTIVE';
        if ($voucher->is_expired || $voucher->is_exhausted) {
            $state = 'EXPIRED';
        } else {
            // Any completed redemption by this member → COMPLETED
            $hasRedemption = \App\Models\VoucherRedemption::where('voucher_id', $voucher->id)
                ->where('member_id', $member->id)
                ->where('status', 'completed')
                ->exists();

            if ($hasRedemption) {
                $state = 'COMPLETED';
            }
        }

        $offerObject = new OfferObject([
            'id' => $objectId,
            'classId' => $classId,
            'state' => $state,
            'barcode' => new Barcode([
                'type' => 'QR_CODE',
                'value' => route('staff.vouchers.redeem.show', [
                    'member_identifier' => $member->unique_identifier ?? $member->member_number ?? $member->id,
                    'voucher_id' => $voucher->id,
                ]),
                'alternateText' => $voucher->code,
            ]),
            'validTimeInterval' => new TimeInterval([
                'start' => new Walletobjects\DateTime([
                    'date' => ($voucher->valid_from ?? $voucher->created_at)->toIso8601String(),
                ]),
                'end' => $voucher->valid_until
                    ? new Walletobjects\DateTime([
                        'date' => $voucher->valid_until->toIso8601String(),
                    ])
                    : null,
            ]),
        ]);

        try {
            $this->walletClient->offerobject->get($objectId);
            $this->walletClient->offerobject->patch($objectId, $offerObject);
        } catch (\Google\Service\Exception $e) {
            if ($e->getCode() === 404) {
                $this->walletClient->offerobject->insert($offerObject);
            } else {
                throw $e;
            }
        }

        return $objectId;
    }

    // ─── JWT Generation (Save URL) ──────────────────────────────────────

    /**
     * Generate a signed "Add to Google Wallet" URL.
     *
     * This method is safe to call during page render — it performs NO HTTP
     * requests. It signs a JWT locally using the service account private key.
     *
     * The class and object must already exist in Google's systems (pre-created
     * by provisioning jobs on enrollment/enablement). The JWT only references
     * the object by ID to stay within the 1800-char URL limit.
     *
     * @param  string  $objectId  The pre-created pass object ID
     * @param  string  $type  'loyalty', 'stamp', or 'offer'
     * @return string The full save URL (https://pay.google.com/gp/v/save/...)
     */
    public function generateSaveUrl(string $objectId, string $type): string
    {
        $payload = [
            'iss' => $this->credentials['client_email'],
            'aud' => 'google',
            'typ' => 'savetowallet',
            'iat' => time(),
            'payload' => $this->buildJwtPayload($objectId, $type),
            'origins' => config('integrations.google_wallet.origins'),
        ];

        $jwt = JWT::encode(
            $payload,
            $this->credentials['private_key'],
            'RS256'
        );

        return "https://pay.google.com/gp/v/save/{$jwt}";
    }

    // ─── Revocation ─────────────────────────────────────────────────────

    /**
     * Revoke (deactivate) a pass object by setting its state to INACTIVE.
     */
    public function revokeObject(string $objectId): void
    {
        // Try each object type — we don't know which type it is from the ID alone,
        // but the objectId encodes the type. Parse it.
        $type = $this->parseTypeFromObjectId($objectId);

        try {
            match ($type) {
                'loyalty' => $this->walletClient->loyaltyobject->patch(
                    $objectId,
                    new LoyaltyObject(['state' => 'INACTIVE'])
                ),
                'stamp' => $this->walletClient->genericobject->patch(
                    $objectId,
                    new GenericObject(['state' => 'INACTIVE'])
                ),
                'offer' => $this->walletClient->offerobject->patch(
                    $objectId,
                    new OfferObject(['state' => 'INACTIVE'])
                ),
            };
        } catch (\Google\Service\Exception $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
            // 404 = already deleted/doesn't exist — safe to ignore
        }
    }

    // ─── Connection Test ────────────────────────────────────────────────

    /**
     * Test the Google Wallet API connection.
     *
     * @return array{success: bool, message: string, issuer_id?: string, service_account?: string}
     */
    public function testConnection(): array
    {
        try {
            $this->walletClient->loyaltyclass->listLoyaltyclass([
                'issuerId' => $this->issuerId,
                'maxResults' => 1,
            ]);

            return [
                'success' => true,
                'message' => 'Connected successfully',
                'issuer_id' => $this->issuerId,
                'service_account' => $this->credentials['client_email'] ?? '',
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    // ─── ID Builders (Public — used by controllers + jobs) ──────────────

    /**
     * Build a deterministic class ID.
     *
     * Format: {ISSUER_ID}.{PARTNER_UUID_8}.{TYPE}.{MODEL_UUID_12}
     */
    public function buildClassId(Model $model, string $type): string
    {
        $partnerId = substr(
            $model->created_by ?? $model->partner?->id ?? 'unknown',
            0, 8
        );
        $modelId = substr($model->id ?? '', 0, 12);

        return "{$this->issuerId}.{$partnerId}.{$type}.{$modelId}";
    }

    /**
     * Build a deterministic object ID.
     *
     * Format: {CLASS_ID}.{MEMBER_UUID_12}
     */
    public function buildObjectId(Model $model, Member $member, string $type): string
    {
        $classId = $this->buildClassId($model, $type);
        $memberId = substr($member->id, 0, 12);

        return "{$classId}.{$memberId}";
    }

    // ─── Static Dispatch Helper ─────────────────────────────────────────

    /**
     * Dispatch a ProvisionGoogleWalletPass job if all gates are open.
     *
     * Call this inline after any enrollment (syncWithoutDetaching / attach).
     * Checks the triple-gate (system flag, partner permission, card toggle)
     * before dispatching. Safe to call unconditionally — returns immediately
     * if any gate is closed.
     */
    public static function dispatchProvisionIfEnabled(Model $model, Member $member, string $type): void
    {
        if (static::$suspended) {
            return;
        }
        if (! config('default.feature_google_wallet')) {
            return;
        }
        if (! ($model->meta['google_wallet_enabled'] ?? false)) {
            return;
        }

        // Resolve partner — Card/StampCard use partner(), Voucher uses creator().
        // Use loadMissing() to avoid lazy loading violations in strict mode.
        $partner = null;
        if (method_exists($model, 'partner')) {
            $model->loadMissing('partner');
            $partner = $model->partner;
        }
        if (! $partner && method_exists($model, 'creator')) {
            $model->loadMissing('creator');
            $partner = $model->creator;
        }
        if (! ($partner?->meta['google_wallet_permission'] ?? false)) {
            return;
        }

        ProvisionGoogleWalletPass::dispatch($type, $model->id, $member->id)
            ->onQueue('google-wallet');
    }

    // ─── Private Helpers ────────────────────────────────────────────────

    private function buildJwtPayload(string $objectId, string $type): array
    {
        $key = match ($type) {
            'loyalty' => 'loyaltyObjects',
            'stamp'   => 'genericObjects',
            'offer'   => 'offerObjects',
        };

        // ID-only reference — compact JWT, well within 1800-char limit
        return [
            $key => [
                ['id' => $objectId],
            ],
        ];
    }

    private function buildImageUri(?string $url): ?Image
    {
        if (! $url || $url === '') {
            return null;
        }

        // Google requires a full absolute URL. Media library may return
        // relative paths like /files/80/conversions/2-md.jpg. Prepend
        // the app URL when the path doesn't start with http.
        if (! str_starts_with($url, 'http')) {
            $url = rtrim(config('app.url'), '/') . '/' . ltrim($url, '/');
        }

        return new Image([
            'sourceUri' => new ImageUri([
                'uri' => $url,
            ]),
        ]);
    }

    /**
     * Build a default logo image when no logo is uploaded.
     *
     * Google Wallet requires programLogo for LoyaltyClass. When a card
     * has no custom logo, this returns the platform's default logo
     * (a 256x256 resized copy of the PWA icon).
     */
    private function buildDefaultLogo(string $hexColor): Image
    {
        return new Image([
            'sourceUri' => new ImageUri([
                'uri' => asset('images/integrations/google-wallet/default-logo.png'),
            ]),
        ]);
    }

    /**
     * Parse the pass type from an object ID.
     *
     * Object ID format: {ISSUER}.{PARTNER8}.{TYPE}.{MODEL12}.{MEMBER12}
     */
    private function parseTypeFromObjectId(string $objectId): string
    {
        $parts = explode('.', $objectId);

        // Type is at index 2 (0=issuer, 1=partner, 2=type, 3=model, 4=member)
        $type = $parts[2] ?? 'loyalty';

        return match ($type) {
            'loyalty', 'stamp', 'offer' => $type,
            default => 'loyalty',
        };
    }
}
