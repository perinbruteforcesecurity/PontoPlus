<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2026 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Regression tests for the REST API documentation at /api/documentation.
 *
 * Guards against:
 *  - Missing l5-swagger route names (oauth2_callback, docs) → 500
 *  - Swagger UI page failing to render
 *  - Spec URL returning errors or empty paths
 *  - On-the-fly generation exceeding max_execution_time
 *  - Missing doctrine/annotations → empty spec
 *
 * @see config/l5-swagger.php (route and generate_always configuration)
 * @see App\Providers\SwaggerServiceProvider (analyser configuration)
 */

namespace Tests\Feature;

use Tests\TestCase;

class RestApiDocsTest extends TestCase
{
    // ─────────────────────────────────────────────────────────────────────
    // Route existence
    // ─────────────────────────────────────────────────────────────────────

    public function test_default_documentation_route_exists(): void
    {
        $route = app('router')->getRoutes()->getByName('l5-swagger.default.api');

        $this->assertNotNull($route, 'Named route l5-swagger.default.api must be registered');
        $this->assertStringContainsString('documentation', $route->uri());
    }

    public function test_default_docs_route_exists(): void
    {
        $route = app('router')->getRoutes()->getByName('l5-swagger.default.docs');

        $this->assertNotNull($route, 'Named route l5-swagger.default.docs must be registered');
    }

    public function test_default_oauth2_callback_route_exists(): void
    {
        $route = app('router')->getRoutes()->getByName('l5-swagger.default.oauth2_callback');

        $this->assertNotNull(
            $route,
            'Named route l5-swagger.default.oauth2_callback must be registered. '
            . 'Without it, the Swagger UI view throws a RouteNotFoundException (500).'
        );
    }

    // ─────────────────────────────────────────────────────────────────────
    // Swagger UI page renders
    // ─────────────────────────────────────────────────────────────────────

    public function test_documentation_page_returns_200(): void
    {
        $response = $this->get('/api/documentation');

        $response->assertStatus(200);
    }

    public function test_documentation_page_contains_swagger_ui(): void
    {
        $response = $this->get('/api/documentation');

        $response->assertStatus(200);
        $response->assertSee('swagger-ui', false);
    }

    public function test_documentation_page_references_oauth2_callback(): void
    {
        $response = $this->get('/api/documentation');

        $response->assertStatus(200);
        $response->assertSee('oauth2RedirectUrl', false);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Spec URL serves valid JSON (the URL Swagger UI actually fetches)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Hit the exact spec URL that Swagger UI fetches and verify it returns
     * valid JSON with populated paths. This is the real failure mode:
     * if this returns 500 or empty paths, the docs page shows nothing.
     */
    public function test_rest_spec_url_returns_200_with_paths(): void
    {
        $response = $this->get('/api/rest-api-spec?api-docs.json');

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/json');

        $spec = $response->json();

        $this->assertArrayHasKey('openapi', $spec);
        $this->assertArrayHasKey('paths', $spec);

        $this->assertGreaterThanOrEqual(
            40,
            count($spec['paths']),
            'REST spec must have at least 40 paths (got ' . count($spec['paths']) . '). '
            . 'If 0, doctrine/annotations may be missing or the spec was not pre-generated.'
        );
    }

    public function test_rest_spec_url_has_schemas(): void
    {
        $response = $this->get('/api/rest-api-spec?api-docs.json');

        $response->assertStatus(200);

        $spec = $response->json();
        $schemas = $spec['components']['schemas'] ?? [];

        $this->assertGreaterThanOrEqual(
            20,
            count($schemas),
            'REST spec must have at least 20 schemas (got ' . count($schemas) . ')'
        );
    }

    public function test_rest_spec_url_has_info_block(): void
    {
        $response = $this->get('/api/rest-api-spec?api-docs.json');

        $response->assertStatus(200);

        $spec = $response->json();

        $this->assertArrayHasKey('info', $spec);
        $this->assertArrayHasKey('title', $spec['info']);
        $this->assertNotEmpty($spec['info']['title']);
    }

    // ─────────────────────────────────────────────────────────────────────
    // generate_always must be disabled for web safety
    // ─────────────────────────────────────────────────────────────────────

    /**
     * REST spec generation takes ~35s, which exceeds PHP's max_execution_time
     * for web requests. generate_always must be false so the pre-generated
     * spec file is served directly without triggering on-the-fly regeneration.
     */
    public function test_generate_always_is_disabled_for_default_docs(): void
    {
        $this->assertFalse(
            config('l5-swagger.documentations.default.generate_always'),
            'generate_always must be false for default docs. '
            . 'REST spec generation takes ~35s and will timeout on web requests. '
            . 'Use `php artisan l5-swagger:generate` to update the spec instead.'
        );
    }

    public function test_generate_always_is_disabled_for_agent_docs(): void
    {
        $this->assertFalse(
            config('l5-swagger.documentations.agent.generate_always'),
            'generate_always must be false for agent docs.'
        );
    }

    // ─────────────────────────────────────────────────────────────────────
    // CLI generation still works
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Verify CLI generation produces a populated spec.
     * This catches the "Required @OA\PathItem() not found" regression
     * caused by a missing docblock annotation parser.
     */
    public function test_cli_spec_generation_produces_paths(): void
    {
        $specPath = storage_path('api-docs/api-docs.json');
        if (file_exists($specPath)) {
            unlink($specPath);
        }

        $this->artisan('l5-swagger:generate', ['documentation' => 'default'])
            ->assertExitCode(0);

        $this->assertFileExists($specPath, 'api-docs.json must exist after generation');

        $spec = json_decode(file_get_contents($specPath), true);
        $this->assertNotNull($spec, 'api-docs.json must be valid JSON');

        $paths = $spec['paths'] ?? [];
        $this->assertGreaterThanOrEqual(
            40,
            count($paths),
            'Generated spec must have at least 40 paths (got ' . count($paths) . '). '
            . 'If 0, doctrine/annotations may be missing.'
        );
    }

    // ─────────────────────────────────────────────────────────────────────
    // Analyser configuration
    // ─────────────────────────────────────────────────────────────────────

    public function test_docblock_annotation_factory_is_supported(): void
    {
        $factory = new \OpenApi\Analysers\DocBlockAnnotationFactory();

        $this->assertTrue(
            $factory->isSupported(),
            'DocBlockAnnotationFactory::isSupported() must return true. '
            . 'This requires the doctrine/annotations package to be installed. '
            . 'Run: composer require doctrine/annotations'
        );
    }

    public function test_analyser_config_includes_both_factories(): void
    {
        $analyser = config('l5-swagger.defaults.scanOptions.analyser');

        $this->assertNotNull(
            $analyser,
            'The analyser config must be set by SwaggerServiceProvider::boot()'
        );

        $this->assertInstanceOf(
            \OpenApi\Analysers\ReflectionAnalyser::class,
            $analyser
        );

        $ref = new \ReflectionClass($analyser);
        $prop = $ref->getProperty('annotationFactories');
        $factories = $prop->getValue($analyser);

        $this->assertCount(
            2,
            $factories,
            'ReflectionAnalyser must have 2 annotation factories (Attribute + DocBlock). '
            . 'Found: ' . count($factories)
        );
    }

    // ─────────────────────────────────────────────────────────────────────
    // Agent docs non-regression
    // ─────────────────────────────────────────────────────────────────────

    public function test_agent_docs_page_returns_200(): void
    {
        $response = $this->get('/api/agent/docs');

        $response->assertStatus(200);
        $response->assertSee('swagger-ui', false);
    }

    public function test_agent_spec_url_returns_200_with_paths(): void
    {
        $response = $this->get('/api/agent/docs.json?agent-api.json');

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/json');

        $spec = $response->json();
        $this->assertArrayHasKey('paths', $spec);
        $this->assertGreaterThanOrEqual(40, count($spec['paths']));
    }

    public function test_agent_oauth2_callback_route_exists(): void
    {
        $route = app('router')->getRoutes()->getByName('l5-swagger.agent.oauth2_callback');

        $this->assertNotNull($route, 'Named route l5-swagger.agent.oauth2_callback must be registered');
    }
}
