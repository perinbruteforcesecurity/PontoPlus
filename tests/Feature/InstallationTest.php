<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Installation Endpoint Tests
 *
 * Tests the server-side behavior of the installation wizard endpoint.
 * Covers the contract that the client-side fetch() relies on:
 * - 200 JSON on success
 * - 422 JSON with validation errors on bad input
 * - 301 redirect when app is already installed
 */

use App\Services\InstallationService;

/*
|--------------------------------------------------------------------------
| Installation Page
|--------------------------------------------------------------------------
*/

it('shows the installation page when app is not installed', function () {
    config(['default.app_is_installed' => false]);

    $response = $this->get('/en-us/install');

    $response->assertStatus(200);
    $response->assertViewIs('installation.index');
});

it('redirects from install page when app is already installed', function () {
    config(['default.app_is_installed' => true]);

    $response = $this->get('/en-us/install');

    $response->assertStatus(301);
});

/*
|--------------------------------------------------------------------------
| Installation POST - Validation (422)
|--------------------------------------------------------------------------
*/

it('returns 422 JSON when required fields are missing', function () {
    config(['default.app_is_installed' => false]);

    $response = $this->postJson('/en-us/install', []);

    $response->assertStatus(422);
    $response->assertJsonStructure(['APP_NAME', 'ADMIN_NAME', 'ADMIN_MAIL', 'ADMIN_PASS']);
});

it('returns 422 when admin password is too short', function () {
    config(['default.app_is_installed' => false]);

    $response = $this->postJson('/en-us/install', [
        'APP_NAME' => 'Test App',
        'ADMIN_NAME' => 'Admin',
        'ADMIN_MAIL' => 'admin@example.com',
        'ADMIN_PASS' => 'short',
        'ADMIN_PASS_CONFIRM' => 'short',
        'ADMIN_TIMEZONE' => 'UTC',
        'MAIL_FROM_ADDRESS' => 'noreply@example.com',
        'MAIL_FROM_NAME' => 'Test',
        'MAIL_MAILER' => 'log',
        'DB_CONNECTION' => 'sqlite',
    ]);

    $response->assertStatus(422);
    $response->assertJsonStructure(['ADMIN_PASS']);
});

it('returns 422 when passwords do not match', function () {
    config(['default.app_is_installed' => false]);

    $response = $this->postJson('/en-us/install', [
        'APP_NAME' => 'Test App',
        'ADMIN_NAME' => 'Admin',
        'ADMIN_MAIL' => 'admin@example.com',
        'ADMIN_PASS' => 'password123',
        'ADMIN_PASS_CONFIRM' => 'different456',
        'ADMIN_TIMEZONE' => 'UTC',
        'MAIL_FROM_ADDRESS' => 'noreply@example.com',
        'MAIL_FROM_NAME' => 'Test',
        'MAIL_MAILER' => 'log',
        'DB_CONNECTION' => 'sqlite',
    ]);

    $response->assertStatus(422);
    $response->assertJsonStructure(['ADMIN_PASS']);
});

it('returns 422 when SMTP fields are missing for smtp driver', function () {
    config(['default.app_is_installed' => false]);

    $response = $this->postJson('/en-us/install', [
        'APP_NAME' => 'Test App',
        'ADMIN_NAME' => 'Admin',
        'ADMIN_MAIL' => 'admin@example.com',
        'ADMIN_PASS' => 'password1234',
        'ADMIN_PASS_CONFIRM' => 'password1234',
        'ADMIN_TIMEZONE' => 'UTC',
        'MAIL_FROM_ADDRESS' => 'noreply@example.com',
        'MAIL_FROM_NAME' => 'Test',
        'MAIL_MAILER' => 'smtp',
        'DB_CONNECTION' => 'sqlite',
        // Missing MAIL_HOST and MAIL_PORT
    ]);

    $response->assertStatus(422);
    $response->assertJsonStructure(['MAIL_HOST', 'MAIL_PORT']);
});

it('returns 422 when mysql fields are missing for mysql driver', function () {
    config(['default.app_is_installed' => false]);

    $response = $this->postJson('/en-us/install', [
        'APP_NAME' => 'Test App',
        'ADMIN_NAME' => 'Admin',
        'ADMIN_MAIL' => 'admin@example.com',
        'ADMIN_PASS' => 'password1234',
        'ADMIN_PASS_CONFIRM' => 'password1234',
        'ADMIN_TIMEZONE' => 'UTC',
        'MAIL_FROM_ADDRESS' => 'noreply@example.com',
        'MAIL_FROM_NAME' => 'Test',
        'MAIL_MAILER' => 'log',
        'DB_CONNECTION' => 'mysql',
        // Missing DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME
    ]);

    $response->assertStatus(422);
    $response->assertJsonStructure(['DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME']);
});

/*
|--------------------------------------------------------------------------
| Installation POST - Success (200)
|--------------------------------------------------------------------------
*/

it('returns 200 JSON on successful install with valid data', function () {
    config(['default.app_is_installed' => false]);

    // Mock the installation service to prevent actual system changes
    $mock = Mockery::mock(InstallationService::class);
    $mock->shouldReceive('installScript')->once();
    $this->app->instance(InstallationService::class, $mock);

    $response = $this->postJson('/en-us/install', [
        'APP_NAME' => 'Test Loyalty App',
        'ADMIN_NAME' => 'Admin',
        'ADMIN_MAIL' => 'admin@example.com',
        'ADMIN_PASS' => 'SecurePassword123!',
        'ADMIN_PASS_CONFIRM' => 'SecurePassword123!',
        'ADMIN_TIMEZONE' => 'UTC',
        'MAIL_FROM_ADDRESS' => 'noreply@example.com',
        'MAIL_FROM_NAME' => 'Test App',
        'MAIL_MAILER' => 'log',
        'DB_CONNECTION' => 'sqlite',
    ]);

    $response->assertStatus(200);
    $response->assertJson(['status' => 'success']);
});

/*
|--------------------------------------------------------------------------
| Installation POST - Server Error (500)
|--------------------------------------------------------------------------
*/

it('returns 500 when the installation service throws an exception', function () {
    config(['default.app_is_installed' => false]);

    // Mock the installation service to throw an exception
    $mock = Mockery::mock(InstallationService::class);
    $mock->shouldReceive('installScript')->once()->andThrow(new \RuntimeException('Database connection failed'));
    $this->app->instance(InstallationService::class, $mock);

    $response = $this->postJson('/en-us/install', [
        'APP_NAME' => 'Test Loyalty App',
        'ADMIN_NAME' => 'Admin',
        'ADMIN_MAIL' => 'admin@example.com',
        'ADMIN_PASS' => 'SecurePassword123!',
        'ADMIN_PASS_CONFIRM' => 'SecurePassword123!',
        'ADMIN_TIMEZONE' => 'UTC',
        'MAIL_FROM_ADDRESS' => 'noreply@example.com',
        'MAIL_FROM_NAME' => 'Test App',
        'MAIL_MAILER' => 'log',
        'DB_CONNECTION' => 'sqlite',
    ]);

    $response->assertStatus(500);
});

/*
|--------------------------------------------------------------------------
| Installation POST - Already Installed Guard
|--------------------------------------------------------------------------
*/

it('redirects POST to install route when app is already installed', function () {
    config(['default.app_is_installed' => true]);

    $response = $this->postJson('/en-us/install', [
        'APP_NAME' => 'Test',
    ]);

    $response->assertStatus(301);
});
