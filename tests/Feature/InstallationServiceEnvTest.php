<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Tests for InstallationService::generateEnvContent().
 *
 * Exercises the real .env generation pipeline without mocking:
 * reads .env.example, applies installer defaults and user values,
 * and returns the resulting content string.
 *
 * Does NOT trigger DB migrations, admin creation, or file writes.
 */

use App\Services\InstallationService;

/**
 * Helper: parse an env content string into a key => value associative array.
 * Only considers uncommented lines matching KEY=VALUE.
 *
 * @return array<string, string>
 */
function parseEnvString(string $envContent): array
{
    $result = [];

    foreach (explode("\n", $envContent) as $line) {
        $line = trim($line);

        // Skip empty lines and comments
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }

        if (preg_match('/^(\w+)=(.*)$/', $line, $matches)) {
            $value = $matches[2];
            // Strip surrounding quotes
            if (preg_match('/^"(.*)"$/', $value, $quoted)) {
                $value = $quoted[1];
            }
            $result[$matches[1]] = $value;
        }
    }

    return $result;
}

/**
 * Build a typical installer request array with sensible defaults.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function installerRequest(array $overrides = []): array
{
    return array_merge([
        'APP_NAME' => 'Test App',
        'ADMIN_NAME' => 'Admin User',
        'ADMIN_MAIL' => 'admin@example.com',
        'ADMIN_PASS' => 'SecurePassword123!',
        'ADMIN_PASS_CONFIRM' => 'SecurePassword123!',
        'ADMIN_TIMEZONE' => 'UTC',
        'MAIL_MAILER' => 'log',
        'MAIL_FROM_ADDRESS' => 'noreply@example.com',
        'MAIL_FROM_NAME' => 'Test App',
        'DB_CONNECTION' => 'sqlite',
    ], $overrides);
}

// ---------------------------------------------------------------------------
// Critical installer flags
// ---------------------------------------------------------------------------

describe('generateEnvContent — installer flags', function () {

    it('sets APP_IS_INSTALLED to true', function () {
        $service = new InstallationService;
        $env = $service->generateEnvContent(installerRequest());
        $parsed = parseEnvString($env);

        expect($parsed['APP_IS_INSTALLED'])->toBe('true');
    });

    it('sets APP_ENV to production', function () {
        $service = new InstallationService;
        $env = $service->generateEnvContent(installerRequest());
        $parsed = parseEnvString($env);

        expect($parsed['APP_ENV'])->toBe('production');
    });

    it('sets APP_DEBUG to false', function () {
        $service = new InstallationService;
        $env = $service->generateEnvContent(installerRequest());
        $parsed = parseEnvString($env);

        expect($parsed['APP_DEBUG'])->toBe('false');
    });

    it('generates a non-empty APP_KEY', function () {
        $service = new InstallationService;
        $env = $service->generateEnvContent(installerRequest());
        $parsed = parseEnvString($env);

        expect($parsed['APP_KEY'])->toStartWith('base64:');
        expect(strlen($parsed['APP_KEY']))->toBeGreaterThan(10);
    });

    it('sets APP_INSTALLATION_DATE to a valid datetime', function () {
        $service = new InstallationService;
        $env = $service->generateEnvContent(installerRequest());
        $parsed = parseEnvString($env);

        expect($parsed)->toHaveKey('APP_INSTALLATION_DATE');
        expect(strtotime($parsed['APP_INSTALLATION_DATE']))->not->toBeFalse();
    });
});

// ---------------------------------------------------------------------------
// User-provided values
// ---------------------------------------------------------------------------

describe('generateEnvContent — user-provided values', function () {

    it('applies APP_NAME from the request', function () {
        $service = new InstallationService;
        $env = $service->generateEnvContent(installerRequest(['APP_NAME' => 'My Loyalty']));
        $parsed = parseEnvString($env);

        expect($parsed['APP_NAME'])->toBe('My Loyalty');
    });

    it('applies DB_CONNECTION from the request', function () {
        $service = new InstallationService;
        $env = $service->generateEnvContent(installerRequest(['DB_CONNECTION' => 'mysql']));
        $parsed = parseEnvString($env);

        expect($parsed['DB_CONNECTION'])->toBe('mysql');
    });

    it('applies MAIL_MAILER from the request', function () {
        $service = new InstallationService;
        $env = $service->generateEnvContent(installerRequest(['MAIL_MAILER' => 'smtp']));
        $parsed = parseEnvString($env);

        expect($parsed['MAIL_MAILER'])->toBe('smtp');
    });
});

// ---------------------------------------------------------------------------
// Admin field filtering
// ---------------------------------------------------------------------------

describe('generateEnvContent — admin field filtering', function () {

    it('does not include ADMIN_NAME in the generated env', function () {
        $service = new InstallationService;
        $env = $service->generateEnvContent(installerRequest());

        expect($env)->not->toContain('ADMIN_NAME=');
    });

    it('does not include ADMIN_MAIL in the generated env', function () {
        $service = new InstallationService;
        $env = $service->generateEnvContent(installerRequest());

        expect($env)->not->toContain('ADMIN_MAIL=');
    });

    it('does not include ADMIN_PASS in the generated env', function () {
        $service = new InstallationService;
        $env = $service->generateEnvContent(installerRequest());

        expect($env)->not->toContain('ADMIN_PASS=');
    });
});

// ---------------------------------------------------------------------------
// Removed features
// ---------------------------------------------------------------------------

describe('generateEnvContent — removed features', function () {

    it('does not contain SNOWFLAKE_EPOCH', function () {
        $service = new InstallationService;
        $env = $service->generateEnvContent(installerRequest());

        expect($env)->not->toContain('SNOWFLAKE_EPOCH');
    });

    it('does not contain SNOWFLAKE_ENABLED', function () {
        $service = new InstallationService;
        $env = $service->generateEnvContent(installerRequest());

        expect($env)->not->toContain('SNOWFLAKE_ENABLED');
    });
});

// ---------------------------------------------------------------------------
// Template source validation
// ---------------------------------------------------------------------------

describe('generateEnvContent — template source', function () {

    it('reads from .env.example (contains Reward Loyalty header)', function () {
        $service = new InstallationService;
        $env = $service->generateEnvContent(installerRequest());

        expect($env)->toContain('Reward Loyalty');
    });

    it('preserves template comments and structure', function () {
        $service = new InstallationService;
        $env = $service->generateEnvContent(installerRequest());

        // The template header should be preserved
        expect($env)->toContain('# =============================================================================');
        expect($env)->toContain('# Application Settings');
    });

    it('preserves default values for keys not in request', function () {
        $service = new InstallationService;
        $env = $service->generateEnvContent(installerRequest());
        $parsed = parseEnvString($env);

        // These should retain their .env.example defaults
        expect($parsed['BCRYPT_ROUNDS'])->toBe('12');
        expect($parsed['LOG_CHANNEL'])->toBe('stack');
    });
});
