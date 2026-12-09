<?php

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Third-Party Platform Integrations Configuration
 *
 * This configuration file centralizes settings for external e-commerce platform
 * integrations (Shopify, WooCommerce, etc.). These integrations enable automatic
 * point issuance on purchases, discount code generation for rewards, and real-time
 * sync between loyalty programs and online stores.
 *
 * Architecture Overview:
 * ─────────────────────────────────────────────────────────────────────────────────
 * - Each platform has its own configuration namespace (shopify, woocommerce, etc.)
 * - Credentials are loaded from environment variables for security
 * - Per-integration secrets are stored in the database (ClubIntegration model)
 * - Global secrets here are FALLBACK only — prefer per-integration secrets
 *
 * Security Model:
 * ─────────────────────────────────────────────────────────────────────────────────
 * - OAuth tokens stored encrypted in database (not here)
 * - Webhook secrets are per-integration (stored on ClubIntegration record)
 * - Global webhook secret is legacy/fallback only
 * - API keys never committed to version control
 *
 * @see App\Models\ClubIntegration
 * @see App\Services\Integrations\ShopifyService (future)
 */

return [

    /*
    |──────────────────────────────────────────────────────────────────────────────
    | Shopify Integration
    |──────────────────────────────────────────────────────────────────────────────
    |
    | Shopify is the primary supported e-commerce platform. This integration
    | enables:
    |
    | - Automatic point issuance when customers complete purchases
    | - Discount code generation when members redeem rewards
    | - Customer identification via email matching
    | - Real-time webhook processing for order events
    |
    | Required Shopify App Scopes:
    | - read_customers: Match Shopify customers to loyalty members
    | - read_orders: Process purchase events for point calculation
    | - write_discounts: Create discount codes for reward redemption
    |
    */

    'shopify' => [

        /*
        |──────────────────────────────────────────────────────────────────────────
        | API Version
        |──────────────────────────────────────────────────────────────────────────
        |
        | Shopify API version to use. We target the latest stable version.
        | Update this when migrating to newer API versions.
        |
        | @see https://shopify.dev/docs/api/usage/versioning
        |
        */
        'api_version' => env('SHOPIFY_API_VERSION', '2025-10'),

        /*
        |──────────────────────────────────────────────────────────────────────────
        | OAuth Scopes
        |──────────────────────────────────────────────────────────────────────────
        |
        | Permissions requested during OAuth flow. These determine what data
        | and actions are available to the integration.
        |
        | Current scopes:
        | - read_customers: Access customer data for member matching
        | - read_orders: Access order data for point calculations
        | - write_discounts: Create/manage discount codes for rewards
        |
        */
        'scopes' => env('SHOPIFY_SCOPES', 'read_customers,read_orders,write_discounts'),

        /*
        |──────────────────────────────────────────────────────────────────────────
        | OAuth Application Credentials
        |──────────────────────────────────────────────────────────────────────────
        |
        | Client credentials from your Shopify Partner Dashboard.
        | These are used for the OAuth 2.0 authorization flow.
        |
        | SECURITY: Never commit actual values. Use environment variables.
        |
        */
        'client_id' => env('SHOPIFY_CLIENT_ID'),
        'client_secret' => env('SHOPIFY_CLIENT_SECRET'),

        /*
        |──────────────────────────────────────────────────────────────────────────
        | Application URL
        |──────────────────────────────────────────────────────────────────────────
        |
        | The absolute base URL where this application is hosted. Used for:
        | - OAuth callback URLs
        | - Webhook endpoint registration
        | - Widget asset serving
        |
        | Example: https://app.rewardloyalty.io
        |
        | NOTE: Must include protocol (https://). No trailing slash.
        |
        */
        'app_url' => env('SHOPIFY_APP_URL', env('APP_URL', 'http://localhost')),

        /*
        |──────────────────────────────────────────────────────────────────────────
        | Webhook Processing Mode
        |──────────────────────────────────────────────────────────────────────────
        |
        | When true, incoming webhooks are queued for background processing.
        | When false, webhooks are processed synchronously (faster response
        | to Shopify, but blocks the request).
        |
        | Recommended: true for production (better reliability)
        |
        */
        'queue_webhooks' => env('SHOPIFY_QUEUE_WEBHOOKS', false),

        /*
        |──────────────────────────────────────────────────────────────────────────
        | Global Webhook Secret (LEGACY/FALLBACK)
        |──────────────────────────────────────────────────────────────────────────
        |
        | ⚠️  DEPRECATED: Prefer per-integration webhook_secret stored on the
        |     ClubIntegration model. This global secret is a fallback only.
        |
        | Each ClubIntegration record has its own webhook_secret for HMAC
        | verification. This global secret is only used if:
        | 1. Migration from legacy single-tenant setup
        | 2. Per-integration secret is missing (should not happen)
        |
        | @see App\Models\ClubIntegration::$hidden (webhook_secret)
        |
        */
        'global_webhook_secret' => env('SHOPIFY_WEBHOOK_SECRET'),

    ],

    /*
    |──────────────────────────────────────────────────────────────────────────────
    | Google Wallet Pass Integration
    |──────────────────────────────────────────────────────────────────────────────
    |
    | Enables digital loyalty cards, stamp cards, and vouchers to be saved
    | to members' Google Wallet apps. Requires a Google Cloud service account
    | with the Wallet Object Issuer scope.
    |
    | Setup:
    | 1. Create a Google Cloud project and enable the Google Wallet API
    | 2. Create a service account and download the JSON key file
    | 3. In the Google Pay & Wallet Console, add the service account email
    |    as an authorized user for your Issuer account
    | 4. Set the environment variables below
    |
    | @see https://developers.google.com/wallet/generic/web/prerequisites
    |
    */

    'google_wallet' => [

        /*
        |----------------------------------------------------------------------
        | Issuer ID
        |----------------------------------------------------------------------
        |
        | Your Google Wallet Issuer ID, found in the Google Pay & Wallet
        | Console under "Google Wallet API". This is a numeric string.
        |
        */
        'issuer_id' => env('GOOGLE_WALLET_ISSUER_ID', ''),

        /*
        |----------------------------------------------------------------------
        | Service Account Credentials
        |----------------------------------------------------------------------
        |
        | Path to the service account JSON key file, relative to base_path().
        | Store this file OUTSIDE the public directory.
        |
        | Example: storage/credentials/google-wallet-sa.json
        |
        | Alternatively, set GOOGLE_WALLET_CREDENTIALS_JSON to the full
        | JSON string (useful for containerized deployments).
        |
        */
        'credentials_path' => env('GOOGLE_WALLET_CREDENTIALS_PATH', ''),
        'credentials_json' => env('GOOGLE_WALLET_CREDENTIALS_JSON', ''),

        /*
        |----------------------------------------------------------------------
        | API Base URL
        |----------------------------------------------------------------------
        |
        | The base URL for the Google Wallet REST API. Should not need changing.
        |
        */
        'api_url' => 'https://walletobjects.googleapis.com/walletobjects/v1',

        /*
        |----------------------------------------------------------------------
        | Origins (for JWT save URLs)
        |----------------------------------------------------------------------
        |
        | Domains authorized to host "Add to Google Wallet" buttons.
        | Must match the domain where the member-facing app is served.
        |
        */
        'origins' => array_filter([env('APP_URL', 'https://localhost')]),

        /*
        |----------------------------------------------------------------------
        | Pass Defaults
        |----------------------------------------------------------------------
        |
        | Default values used when creating pass classes. These can be
        | overridden per card/stamp/voucher via partner settings.
        |
        | Review Status:
        |   - 'DRAFT': Class is being built. Cannot have objects issued against it.
        |   - 'UNDER_REVIEW': Class is ready for use. This is the correct status
        |     to set programmatically. Google may later set 'APPROVED' after
        |     their review during the publishing access request.
        |   - 'APPROVED': Set by Google only. API rejects manual 'APPROVED'.
        |
        | Use 'UNDER_REVIEW' as the default. Despite the name, this does NOT
        | trigger a review — it simply marks the class as ready to issue
        | objects against. In Demo Mode, test users can see passes with
        | UNDER_REVIEW classes. After Publishing Access is granted, all
        | users can see them.
        |
        */
        'defaults' => [
            'homepage_url' => env('APP_URL', 'https://localhost'),
            'review_status' => 'UNDER_REVIEW',
        ],
    ],

];
