<?php
/**
 * Plugin Name: Universally Test Fixtures
 * Description: Test-only. Seeds a language set and lets requests override the
 *              remember-language setting via headers. Mounted by the Playground
 *              e2e suite in tests/playground; never ships with the plugin.
 */

if (!defined('ABSPATH')) {
    exit;
}

add_filter('universally_languages', function ($languages) {
    // Add to the list rather than replace it: the blueprint's inline fixture
    // seeds en/es, which lang-endpoints.spec.ts depends on. We only need pt.
    $languages = is_array($languages) ? $languages : [];

    if (empty($languages)) {
        $languages[] = [
            'name' => 'English',
            'originalName' => 'English',
            'region' => 'US',
            'flagUrl' => '',
            'lang' => 'en',
            'variant' => 'en-US',
            'urlPrefix' => '',
            'isSource' => true,
            'isDisabled' => false,
        ];
    }

    foreach ($languages as $language) {
        if (($language['urlPrefix'] ?? '') === 'pt') {
            return $languages;
        }
    }

    $languages[] = [
        'name' => 'Portuguese',
        'originalName' => 'Português',
        'region' => 'BR',
        'flagUrl' => '',
        'lang' => 'pt',
        'variant' => 'pt-BR',
        'urlPrefix' => 'pt',
        'isSource' => false,
        'isDisabled' => false,
    ];

    return $languages;
});

/**
 * X-Universally-Test-Remember: 0|1 — force the stored setting value.
 * Handles both the saved and the never-saved option states.
 */
$universallyTestRemember = isset($_SERVER['HTTP_X_UNIVERSALLY_TEST_REMEMBER'])
    ? (string) $_SERVER['HTTP_X_UNIVERSALLY_TEST_REMEMBER']
    : null;

if ($universallyTestRemember !== null) {
    $override = function ($settings) use ($universallyTestRemember) {
        if (!is_array($settings)) {
            $settings = [];
        }
        $settings['remember_language'] = $universallyTestRemember === '1';
        return $settings;
    };
    add_filter('option_universally_settings', $override);
    add_filter('default_option_universally_settings', $override);
}

/**
 * X-Universally-Test-Filter: off — exercise the developer filter path.
 */
if (isset($_SERVER['HTTP_X_UNIVERSALLY_TEST_FILTER']) && $_SERVER['HTTP_X_UNIVERSALLY_TEST_FILTER'] === 'off') {
    add_filter('universally_remember_language', '__return_false');
}

/**
 * X-Universally-Test-Api-Key: <64-char key> — pretend the site is connected, so
 * request-scoped tests can exercise the code paths that need a public API key
 * (the browser runtime script tag) without saving anything to the database.
 */
if (isset($_SERVER['HTTP_X_UNIVERSALLY_TEST_API_KEY'])) {
    $universallyTestApiKey = (string) $_SERVER['HTTP_X_UNIVERSALLY_TEST_API_KEY'];
    add_filter('pre_option_universally_api_key', function () use ($universallyTestApiKey) {
        return $universallyTestApiKey;
    });

    // A configured key makes the buffer POST the page to the translator. Real
    // outbound HTTP from inside Playground's PHP-WASM crashes the worker while
    // the output buffer is being flushed, so short-circuit every request to a
    // WP_Error: the plugin then falls back to serving the untranslated HTML,
    // which is all these tests look at.
    add_filter('pre_http_request', function () {
        return new WP_Error('universally_test_no_http', 'Outbound HTTP disabled in tests.');
    });
}

/**
 * X-Universally-Test-Slugs: on|used|fail|off — fake the translated URL slugs
 * API. The blueprint's "hello-world" post has one translated slug, es
 * "hola-mundo"; every other path resolves to itself.
 *
 * - on:   urlSlugs.enabled + used; resolve answers from the table below.
 * - used: switch turned off after slugs were stored; translated URLs
 *         redirect back to the prefix-only form.
 * - fail: switch on, but every resolve call fails.
 * - off:  site-config without urlSlugs (an older API).
 *
 * Each mode reads its own cache version, so answers cached under one mode
 * never leak into another; "fail" gets a fresh version every request so the
 * failure is never served from a cached success.
 */
if (isset($_SERVER['HTTP_X_UNIVERSALLY_TEST_SLUGS'])) {
    $universallyTestSlugs = (string) $_SERVER['HTTP_X_UNIVERSALLY_TEST_SLUGS'];

    // The resolve call needs a connected site. Same short-circuit as the
    // X-Universally-Test-Api-Key block: no real outbound HTTP in Playground.
    if (!isset($_SERVER['HTTP_X_UNIVERSALLY_TEST_API_KEY'])) {
        add_filter('pre_option_universally_api_key', function () {
            return str_repeat('a', 64);
        });
        add_filter('pre_http_request', function () {
            return new WP_Error('universally_test_no_http', 'Outbound HTTP disabled in tests.');
        });
    }

    add_filter('universally_site_config', function ($config) use ($universallyTestSlugs) {
        $config = is_array($config) ? $config : [];
        unset($config['urlSlugs']);
        if ($universallyTestSlugs !== 'off') {
            $config['urlSlugs'] = [
                'enabled' => $universallyTestSlugs !== 'used',
                'used' => true,
            ];
        }
        return $config;
    });

    add_filter('pre_option_universally_url_slug_cache_version', function () use ($universallyTestSlugs) {
        if ($universallyTestSlugs === 'fail') {
            return random_int(1000000, PHP_INT_MAX);
        }
        return ['on' => 9001, 'used' => 9002, 'off' => 9003][$universallyTestSlugs] ?? 9004;
    });

    add_filter('pre_http_request', function ($pre, $args, $url) use ($universallyTestSlugs) {
        if (strpos((string) $url, '/connect/url-slugs/resolve') === false) {
            return $pre;
        }
        if ($universallyTestSlugs === 'fail') {
            return new WP_Error('universally_test_resolve_down', 'Resolve is down in this test.');
        }

        parse_str((string) wp_parse_url((string) $url, PHP_URL_QUERY), $query);
        $lang = (string) ($query['lang'] ?? '');
        $path = (string) ($query['path'] ?? '/');
        $on = $universallyTestSlugs === 'on';

        // Source path => es path (translated parts only).
        $slugs = ['/hello-world/' => '/hola-mundo/'];

        $sourcePath = $path;
        $redirectTo = null;
        if ($lang === 'es') {
            $reverse = array_search($path, $slugs, true);
            if ($reverse !== false) {
                $sourcePath = $reverse;
                if (!$on) {
                    $redirectTo = '/es' . $reverse;
                }
            } elseif ($on && isset($slugs[$path])) {
                $redirectTo = '/es' . $slugs[$path];
            }
        }

        $esPath = $on && isset($slugs[$sourcePath]) ? $slugs[$sourcePath] : $sourcePath;
        $data = [
            'sourcePath' => $sourcePath,
            'redirectTo' => $redirectTo,
            'alternates' => ['' => $sourcePath, 'es' => '/es' . $esPath, 'pt' => '/pt' . $sourcePath],
        ];

        return [
            'headers' => [],
            'body' => wp_json_encode(['success' => true, 'data' => $data, 'message' => '', 'code' => 'URL_SLUG_RESOLVED']),
            'response' => ['code' => 200, 'message' => 'OK'],
            'cookies' => [],
            'filename' => null,
        ];
    }, 20, 3);
}
