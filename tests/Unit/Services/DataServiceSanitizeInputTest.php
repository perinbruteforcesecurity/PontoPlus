<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Tests for DataService::sanitizeInput().
 *
 * Covers the storage-boundary sanitization contract:
 * - Text fields have HTML tags stripped via strip_tags()
 * - Script tag content survives (data-contract difference from HTMLPurifier)
 * - Constrained input types (booleans, numbers, selects, etc.) are skipped
 * - String fields with constrained formats (color, email, url, etc.) are skipped
 * - Password fields are never sanitized (preserves angle-bracket characters)
 * - Translatable array fields are sanitized per-locale
 * - Fields with allowHtml=true bypass sanitization
 */

use App\Services\Data\DataService;
use Illuminate\Http\Request;

/**
 * Build a minimal column config array matching the shape that
 * DataDefinition::getData() produces for sanitizeInput().
 *
 * Only the fields that sanitizeInput and shouldSkipSanitization inspect
 * are required: name, type, format, allowHtml.
 */
function makeColumn(string $name, string $type = 'string', ?string $format = null, bool $allowHtml = false): array
{
    return [
        'name' => $name,
        'type' => $type,
        'format' => $format ?? (($type === 'string') ? 'text' : null),
        'allowHtml' => $allowHtml,
    ];
}

/**
 * A value containing HTML tags that strip_tags() would mutate.
 * If a skip test uses this sentinel and the assertion expects the full string
 * back unchanged, then the test proves the skip logic prevented sanitization.
 *
 * strip_tags(HTML_SENTINEL) === 'sentinel' (the tags are removed).
 */
const HTML_SENTINEL = '<b>sent</b>inel';

// ---------------------------------------------------------------------------
// Text field sanitization (the fields that SHOULD be sanitized)
// ---------------------------------------------------------------------------

describe('sanitizeInput — text field tag stripping', function () {

    it('strips HTML tags from a plain string field', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'title' => 'Hello <b>World</b>',
        ]);

        $service->sanitizeInput($request, [
            makeColumn('title'),
        ]);

        expect($request->input('title'))->toBe('Hello World');
    });

    it('strips nested/malformed tags', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'name' => '<div><span>Nested</span></div> text',
        ]);

        $service->sanitizeInput($request, [
            makeColumn('name'),
        ]);

        expect($request->input('name'))->toBe('Nested text');
    });

    it('preserves script tag content (strip_tags data contract)', function () {
        // This documents the explicit behavioral difference from HTMLPurifier.
        // HTMLPurifier with HTML.Allowed='' removed script content entirely.
        // strip_tags() removes the tags but preserves the text between them.
        // This is safe because Blade {{ }} escapes output on render.
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'title' => '<script>alert(1)</script>Hello',
        ]);

        $service->sanitizeInput($request, [
            makeColumn('title'),
        ]);

        expect($request->input('title'))->toBe('alert(1)Hello');
    });

    it('handles empty and whitespace-only strings', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'title' => '',
            'subtitle' => '   ',
        ]);

        $service->sanitizeInput($request, [
            makeColumn('title'),
            makeColumn('subtitle'),
        ]);

        expect($request->input('title'))->toBe('');
        expect($request->input('subtitle'))->toBe('   ');
    });

    it('strips tags from textarea type fields', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'description' => 'Line 1<br>Line 2<p>Paragraph</p>',
        ]);

        $service->sanitizeInput($request, [
            makeColumn('description', 'textarea'),
        ]);

        expect($request->input('description'))->toBe('Line 1Line 2Paragraph');
    });

    it('strips tags from text type fields', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'body' => '<em>italic</em> and <strong>bold</strong>',
        ]);

        $service->sanitizeInput($request, [
            makeColumn('body', 'text'),
        ]);

        expect($request->input('body'))->toBe('italic and bold');
    });
});

// ---------------------------------------------------------------------------
// Translatable array fields
// ---------------------------------------------------------------------------

describe('sanitizeInput — translatable arrays', function () {

    it('strips tags from each locale value in a translatable field', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'title' => [
                'en_US' => 'Hello <b>World</b>',
                'de_DE' => 'Hallo <i>Welt</i>',
                'ar_SA' => '<script>test</script>مرحبا',
            ],
        ]);

        $service->sanitizeInput($request, [
            makeColumn('title'),
        ]);

        $result = $request->input('title');
        expect($result['en_US'])->toBe('Hello World');
        expect($result['de_DE'])->toBe('Hallo Welt');
        expect($result['ar_SA'])->toBe('testمرحبا');
    });

    it('leaves non-string values in arrays untouched', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'title' => [
                'en_US' => 'Clean text',
                'fr_FR' => null,
            ],
        ]);

        $service->sanitizeInput($request, [
            makeColumn('title'),
        ]);

        $result = $request->input('title');
        expect($result['en_US'])->toBe('Clean text');
        expect($result['fr_FR'])->toBeNull();
    });
});

// ---------------------------------------------------------------------------
// Skipped field types (constrained inputs that cannot carry HTML)
// ---------------------------------------------------------------------------

describe('sanitizeInput — skipped field types', function () {

    // Every test uses HTML_SENTINEL: a value that strip_tags() would mutate.
    // Asserting the sentinel survives unchanged proves the skip logic ran.

    it('skips boolean fields', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'is_active' => HTML_SENTINEL,
        ]);

        $service->sanitizeInput($request, [
            makeColumn('is_active', 'boolean'),
        ]);

        expect($request->input('is_active'))->toBe(HTML_SENTINEL);
    });

    it('skips number fields', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'points' => HTML_SENTINEL,
        ]);

        $service->sanitizeInput($request, [
            makeColumn('points', 'number'),
        ]);

        expect($request->input('points'))->toBe(HTML_SENTINEL);
    });

    it('skips select fields', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'status' => HTML_SENTINEL,
        ]);

        $service->sanitizeInput($request, [
            makeColumn('status', 'select'),
        ]);

        expect($request->input('status'))->toBe(HTML_SENTINEL);
    });

    it('skips image and avatar fields', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'logo' => HTML_SENTINEL,
            'avatar' => HTML_SENTINEL,
        ]);

        $service->sanitizeInput($request, [
            makeColumn('logo', 'image'),
            makeColumn('avatar', 'avatar'),
        ]);

        expect($request->input('logo'))->toBe(HTML_SENTINEL);
        expect($request->input('avatar'))->toBe(HTML_SENTINEL);
    });

    it('skips relation fields (belongsTo, belongsToMany, manyToMany)', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'partner_id' => HTML_SENTINEL,
            'tags' => HTML_SENTINEL,
            'networks' => HTML_SENTINEL,
        ]);

        $service->sanitizeInput($request, [
            makeColumn('partner_id', 'belongsTo'),
            makeColumn('tags', 'belongsToMany'),
            makeColumn('networks', 'manyToMany'),
        ]);

        expect($request->input('partner_id'))->toBe(HTML_SENTINEL);
        expect($request->input('tags'))->toBe(HTML_SENTINEL);
        expect($request->input('networks'))->toBe(HTML_SENTINEL);
    });

    it('skips date_time, currency, locale, time_zone fields', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'created_at' => HTML_SENTINEL,
            'currency' => HTML_SENTINEL,
            'locale' => HTML_SENTINEL,
            'time_zone' => HTML_SENTINEL,
        ]);

        $service->sanitizeInput($request, [
            makeColumn('created_at', 'date_time'),
            makeColumn('currency', 'currency'),
            makeColumn('locale', 'locale'),
            makeColumn('time_zone', 'time_zone'),
        ]);

        expect($request->input('created_at'))->toBe(HTML_SENTINEL);
        expect($request->input('currency'))->toBe(HTML_SENTINEL);
        expect($request->input('locale'))->toBe(HTML_SENTINEL);
        expect($request->input('time_zone'))->toBe(HTML_SENTINEL);
    });

    it('skips qr, impersonate, query, icon-picker, dummy, custom, opening_hours fields', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'qr_code' => HTML_SENTINEL,
            'impersonate' => HTML_SENTINEL,
            'query_result' => HTML_SENTINEL,
            'icon' => HTML_SENTINEL,
            'placeholder' => HTML_SENTINEL,
            'custom_field' => HTML_SENTINEL,
            'hours' => HTML_SENTINEL,
        ]);

        $service->sanitizeInput($request, [
            makeColumn('qr_code', 'qr'),
            makeColumn('impersonate', 'impersonate'),
            makeColumn('query_result', 'query'),
            makeColumn('icon', 'icon-picker'),
            makeColumn('placeholder', 'dummy'),
            makeColumn('custom_field', 'custom'),
            makeColumn('hours', 'opening_hours'),
        ]);

        expect($request->input('qr_code'))->toBe(HTML_SENTINEL);
        expect($request->input('impersonate'))->toBe(HTML_SENTINEL);
        expect($request->input('query_result'))->toBe(HTML_SENTINEL);
        expect($request->input('icon'))->toBe(HTML_SENTINEL);
        expect($request->input('placeholder'))->toBe(HTML_SENTINEL);
        expect($request->input('custom_field'))->toBe(HTML_SENTINEL);
        expect($request->input('hours'))->toBe(HTML_SENTINEL);
    });

    it('skips user.* reference types', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'created_by' => HTML_SENTINEL,
            'assigned_to' => HTML_SENTINEL,
        ]);

        $service->sanitizeInput($request, [
            makeColumn('created_by', 'user.admin'),
            makeColumn('assigned_to', 'user.partner'),
        ]);

        expect($request->input('created_by'))->toBe(HTML_SENTINEL);
        expect($request->input('assigned_to'))->toBe(HTML_SENTINEL);
    });
});

// ---------------------------------------------------------------------------
// Skipped string formats (constrained string inputs)
// ---------------------------------------------------------------------------

describe('sanitizeInput — skipped string formats', function () {

    // Every test uses HTML_SENTINEL to prove the format-based skip logic works.

    it('skips color format strings', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'brand_color' => HTML_SENTINEL,
        ]);

        $service->sanitizeInput($request, [
            makeColumn('brand_color', 'string', 'color'),
        ]);

        expect($request->input('brand_color'))->toBe(HTML_SENTINEL);
    });

    it('skips email and hideEmail format strings', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'email' => HTML_SENTINEL,
            'display_email' => HTML_SENTINEL,
        ]);

        $service->sanitizeInput($request, [
            makeColumn('email', 'string', 'email'),
            makeColumn('display_email', 'string', 'hideEmail'),
        ]);

        expect($request->input('email'))->toBe(HTML_SENTINEL);
        expect($request->input('display_email'))->toBe(HTML_SENTINEL);
    });

    it('skips url format strings', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'website' => HTML_SENTINEL,
        ]);

        $service->sanitizeInput($request, [
            makeColumn('website', 'string', 'url'),
        ]);

        expect($request->input('website'))->toBe(HTML_SENTINEL);
    });

    it('skips number, range, datetime-local, datetime format strings', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'quantity' => HTML_SENTINEL,
            'opacity' => HTML_SENTINEL,
            'scheduled_at' => HTML_SENTINEL,
            'event_at' => HTML_SENTINEL,
        ]);

        $service->sanitizeInput($request, [
            makeColumn('quantity', 'string', 'number'),
            makeColumn('opacity', 'string', 'range'),
            makeColumn('scheduled_at', 'string', 'datetime-local'),
            makeColumn('event_at', 'string', 'datetime'),
        ]);

        expect($request->input('quantity'))->toBe(HTML_SENTINEL);
        expect($request->input('opacity'))->toBe(HTML_SENTINEL);
        expect($request->input('scheduled_at'))->toBe(HTML_SENTINEL);
        expect($request->input('event_at'))->toBe(HTML_SENTINEL);
    });

    it('skips icon, json, currency format strings', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'icon_field' => HTML_SENTINEL,
            'json_data' => HTML_SENTINEL,
            'price_currency' => HTML_SENTINEL,
        ]);

        $service->sanitizeInput($request, [
            makeColumn('icon_field', 'string', 'icon'),
            makeColumn('json_data', 'string', 'json'),
            makeColumn('price_currency', 'string', 'currency'),
        ]);

        expect($request->input('icon_field'))->toBe(HTML_SENTINEL);
        expect($request->input('json_data'))->toBe(HTML_SENTINEL);
        expect($request->input('price_currency'))->toBe(HTML_SENTINEL);
    });

    it('sanitizes string fields with default text format', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'name' => 'Test <b>Name</b>',
        ]);

        $service->sanitizeInput($request, [
            makeColumn('name', 'string', 'text'),
        ]);

        expect($request->input('name'))->toBe('Test Name');
    });

    it('sanitizes string fields with null format (via raw column config)', function () {
        // Build the column array directly to bypass makeColumn()'s
        // null-to-text coercion and test a truly null format value.
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'title' => 'Test <i>Title</i>',
        ]);

        $service->sanitizeInput($request, [
            ['name' => 'title', 'type' => 'string', 'format' => null, 'allowHtml' => false],
        ]);

        expect($request->input('title'))->toBe('Test Title');
    });
});

// ---------------------------------------------------------------------------
// Password field preservation
// ---------------------------------------------------------------------------

describe('sanitizeInput — password fields', function () {

    it('does not sanitize password fields', function () {
        $service = new DataService;
        $password = 'my<strong>pass>word';
        $request = Request::create('/', 'POST', [
            'password' => $password,
        ]);

        $service->sanitizeInput($request, [
            makeColumn('password', 'password'),
        ]);

        // Password must survive with angle brackets intact.
        // The old HTMLPurifier code would have stripped <strong> and >,
        // changing the stored hash and causing login failures.
        expect($request->input('password'))->toBe($password);
    });

    it('preserves password with script-like content', function () {
        $service = new DataService;
        $password = '<script>p@ss!</script>';
        $request = Request::create('/', 'POST', [
            'password' => $password,
        ]);

        $service->sanitizeInput($request, [
            makeColumn('password', 'password'),
        ]);

        expect($request->input('password'))->toBe($password);
    });
});

// ---------------------------------------------------------------------------
// allowHtml bypass
// ---------------------------------------------------------------------------

describe('sanitizeInput — allowHtml flag', function () {

    it('bypasses sanitization when allowHtml is true', function () {
        $service = new DataService;
        $html = '<div class="card"><p>Rich <b>content</b></p></div>';
        $request = Request::create('/', 'POST', [
            'card_html' => $html,
        ]);

        $service->sanitizeInput($request, [
            makeColumn('card_html', 'string', 'text', allowHtml: true),
        ]);

        expect($request->input('card_html'))->toBe($html);
    });

    it('sanitizes the same field when allowHtml is false', function () {
        $service = new DataService;
        $html = '<div class="card"><p>Rich <b>content</b></p></div>';
        $request = Request::create('/', 'POST', [
            'card_html' => $html,
        ]);

        $service->sanitizeInput($request, [
            makeColumn('card_html', 'string', 'text', allowHtml: false),
        ]);

        expect($request->input('card_html'))->toBe('Rich content');
    });
});

// ---------------------------------------------------------------------------
// Null handling
// ---------------------------------------------------------------------------

describe('sanitizeInput — null and missing values', function () {

    it('skips fields with null values without error', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'title' => null,
        ]);

        $service->sanitizeInput($request, [
            makeColumn('title'),
        ]);

        expect($request->input('title'))->toBeNull();
    });

    it('skips fields missing from the request', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', []);

        $service->sanitizeInput($request, [
            makeColumn('nonexistent'),
        ]);

        expect($request->input('nonexistent'))->toBeNull();
    });
});

// ---------------------------------------------------------------------------
// Mixed columns in a single call (realistic scenario)
// ---------------------------------------------------------------------------

describe('sanitizeInput — mixed column batch', function () {

    it('sanitizes text fields and skips constrained fields in one call', function () {
        $service = new DataService;
        $request = Request::create('/', 'POST', [
            'name' => 'Test <b>Card</b>',
            'is_active' => HTML_SENTINEL,
            'points_per_purchase' => HTML_SENTINEL,
            'brand_color' => HTML_SENTINEL,
            'email' => HTML_SENTINEL,
            'description' => 'A <script>bad</script> description',
            'password' => 'p@ss<word>123',
        ]);

        $service->sanitizeInput($request, [
            makeColumn('name', 'string', 'text'),
            makeColumn('is_active', 'boolean'),
            makeColumn('points_per_purchase', 'number'),
            makeColumn('brand_color', 'string', 'color'),
            makeColumn('email', 'string', 'email'),
            makeColumn('description', 'textarea'),
            makeColumn('password', 'password'),
        ]);

        // Text fields: tags stripped
        expect($request->input('name'))->toBe('Test Card');
        expect($request->input('description'))->toBe('A bad description');

        // Constrained fields: sentinel survives unchanged (proves skip logic)
        expect($request->input('is_active'))->toBe(HTML_SENTINEL);
        expect($request->input('points_per_purchase'))->toBe(HTML_SENTINEL);
        expect($request->input('brand_color'))->toBe(HTML_SENTINEL);
        expect($request->input('email'))->toBe(HTML_SENTINEL);

        // Password: preserved with angle brackets
        expect($request->input('password'))->toBe('p@ss<word>123');
    });
});
