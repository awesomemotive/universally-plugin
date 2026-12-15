<?php
/**
 * Universally helper functions for template usage
 *
 * @package Universally
 */

use Universally\Http;
use Universally\Log;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Get the unified 64-char API key (public + private).
 */
function universally_get_api_key(): string
{
    if (defined('UNIVERSALLY_API_KEY')) {
        return is_string(UNIVERSALLY_API_KEY) ? trim(UNIVERSALLY_API_KEY) : '';
    }
    // A non-string value (corrupted option, old-plugin data) would fatal on
    // every request; treat it as "not connected" so the site stays up.
    $key = get_option('universally_api_key', '');
    return is_string($key) ? trim($key) : '';
}

/**
 * Preset URL sets keyed by environment id.
 *
 * Each entry maps the four service names ('api', 'translator', 'app', 'scripts')
 * to a base URL without a trailing slash. The 'custom' environment has no
 * preset — it reads the custom_*_url settings instead.
 *
 * @return array<string, array<string, string>>
 */
function universally_get_environment_presets(): array
{
    return [
        'production' => [
            'api' => 'https://api.universally.com',
            'translator' => 'https://translator.universally.com',
            'app' => 'https://app.universally.com',
            'scripts' => 'https://scripts.universally.com',
        ],
        'staging' => [
            'api' => 'https://api-staging.universally.com',
            'translator' => 'https://translator-staging.universally.com',
            'app' => 'https://app-staging.universally.com',
            'scripts' => 'https://scripts-staging.universally.com',
        ],
        'local' => [
            'api' => 'http://localhost:9123',
            'translator' => 'http://localhost:9122',
            'app' => 'http://localhost:3000',
            'scripts' => 'http://localhost:9129',
        ],
    ];
}

/**
 * Get the current environment id: production|staging|local|custom.
 *
 * Reads the hidden Developer tab's 'environment' setting. Unknown or missing
 * values fall back to 'production'. Only touches get_option — never the API.
 *
 * @return string
 */
function universally_get_environment(): string
{
    $settings = get_option('universally_settings', []);

    if (!is_array($settings) || !isset($settings['environment'])) {
        return 'production';
    }

    $environment = is_string($settings['environment']) ? trim($settings['environment']) : '';
    $allowed = array_keys(universally_get_environment_presets());
    $allowed[] = 'custom';

    return in_array($environment, $allowed, true) ? $environment : 'production';
}

/**
 * Whether the site talks to the production services.
 *
 * True on the default environment (nothing saved, or 'production' selected).
 * Used to decide whether the admin bar shows an environment badge.
 *
 * @return bool
 */
function universally_is_default_environment(): bool
{
    return universally_get_environment() === 'production';
}

/**
 * Resolve one service base URL (no trailing slash).
 *
 * Precedence: wp-config constant > environment setting (preset, or the matching
 * custom_*_url field for the 'custom' environment) > the production default. An
 * empty custom field falls back to that service's production URL.
 *
 * Only reads constants and get_option — safe to call on every request.
 *
 * @param string $service One of 'api', 'translator', 'app', 'scripts'.
 * @return string
 */
function universally_resolve_service_url(string $service): string
{
    $presets = universally_get_environment_presets();
    $fallback = $presets['production'][$service] ?? '';

    $constants = [
        'api' => 'UNIVERSALLY_API_URL',
        'translator' => 'UNIVERSALLY_TRANSLATOR_URL',
        'app' => 'UNIVERSALLY_APP_URL',
        'scripts' => 'UNIVERSALLY_SCRIPTS_URL',
    ];

    // A wp-config constant always wins.
    if (isset($constants[$service]) && defined($constants[$service])) {
        $override = constant($constants[$service]);
        $override = is_string($override) ? trim($override) : '';
        if ($override !== '') {
            return rtrim($override, '/');
        }
    }

    $environment = universally_get_environment();

    if ($environment === 'custom') {
        $settings = get_option('universally_settings', []);
        $key = 'custom_' . $service . '_url';
        $custom = (is_array($settings) && isset($settings[$key]) && is_string($settings[$key]))
            ? trim($settings[$key])
            : '';

        return $custom !== '' ? rtrim($custom, '/') : $fallback;
    }

    return rtrim($presets[$environment][$service] ?? $fallback, '/');
}

/**
 * Get the Universally API base URL (no trailing slash).
 *
 * Resolves through the environment switcher; `define('UNIVERSALLY_API_URL', …)`
 * in wp-config.php overrides it.
 */
function universally_get_api_url(): string
{
    return universally_resolve_service_url('api');
}

/**
 * Get the Universally translator base URL (no trailing slash).
 *
 * Resolves through the environment switcher;
 * `define('UNIVERSALLY_TRANSLATOR_URL', …)` in wp-config.php overrides it.
 */
function universally_get_translator_url(): string
{
    return universally_resolve_service_url('translator');
}

/**
 * Get the Universally app base URL (no trailing slash).
 *
 * Resolves through the environment switcher (Developer tab), overridable in
 * wp-config.php via `define('UNIVERSALLY_APP_URL', 'http://localhost:3000');`.
 * Single source of truth — every "Dashboard"/app link should resolve through
 * this so the override only lives in one place.
 */
function universally_get_app_url(): string
{
    return universally_resolve_service_url('app');
}

/**
 * Get the Universally scripts base URL (no trailing slash).
 *
 * Resolves through the environment switcher (Developer tab), overridable in
 * wp-config.php via `define('UNIVERSALLY_SCRIPTS_URL', 'http://localhost:9129');`.
 * Single source of truth — every browser-runtime script URL should resolve
 * through this so the override only lives in one place.
 */
function universally_get_scripts_url(): string
{
    return universally_resolve_service_url('scripts');
}

/**
 * Get the public API key (first 32 chars).
 */
function universally_get_public_api_key(): string
{
    $key = universally_get_api_key();
    if (strlen($key) !== 64) {
        return '';
    }
    return substr($key, 0, 32);
}

/**
 * Get the private API key (last 32 chars).
 */
function universally_get_private_api_key(): string
{
    $key = universally_get_api_key();
    if (strlen($key) !== 64) {
        return '';
    }
    return substr($key, 32, 32);
}

/**
 * Check if current page is a translated page
 *
 * @return bool True if page is translated, false otherwise
 */
function universally_is_translated_page()
{
    // Use the constant set by Buffer during URL detection
    return defined('UNIVERSALLY_CURRENT_LANG');
}

/**
 * Get current URL language code (e.g., "mx", "fr", "pt")
 *
 * Returns the short URL code from the current page URL.
 * Returns null if not on a translated page.
 *
 * @return string|null URL language code or null
 */
function universally_get_current_lang(): ?string
{
    return defined('UNIVERSALLY_CURRENT_LANG') ? UNIVERSALLY_CURRENT_LANG : null;
}

/**
 * Get current locale variant (e.g., "es-419", "fr-FR", "pt-BR")
 *
 * Returns the full locale variant used for API translation.
 * Returns null if not on a translated page.
 *
 * @return string|null Locale variant or null
 */
function universally_get_current_locale(): ?string
{
    return defined('UNIVERSALLY_CURRENT_LOCALE') ? UNIVERSALLY_CURRENT_LOCALE : null;
}

/**
 * Fetch all site languages (source + targets) from the API.
 *
 * Each language contains: name, originalName, region, flagUrl, lang,
 * variant, urlPrefix, isSource (bool), isDisabled (bool, targets only).
 *
 * @return array
 */
function universally_fetch_all_languages(): array
{
    $apiKey = universally_get_api_key();

    if (empty($apiKey)) {
        Log::error('API Key is not configured in settings.');
        return [];
    }

    $response = (new Http())->get('/connect/languages/all', [
        'X-API-Key' => $apiKey,
    ]);

    if (!$response || !isset($response['success'])) {
        Log::error('Failed to fetch languages from API: Invalid response structure');
        return [];
    }

    if (!$response['success']) {
        Log::error('API Error: ' . ($response['message'] ?? 'Failed to fetch languages'));
        return [];
    }

    return $response['data'] ?? [];
}

function universally_get_all_languages($forceRefresh = false): array
{
    $cacheKey = 'universally_all_languages';
    $languages = get_transient($cacheKey);

    if ($languages === false || $forceRefresh) {
        $languages = universally_fetch_all_languages();
        set_transient($cacheKey, $languages, 15 * MINUTE_IN_SECONDS);
    }

    /**
     * Filter the site's language set (source + targets).
     *
     * Applied after the cache read, so filtered values are never persisted.
     * Handle with care: UnifiedBuffer resolves a URL prefix to a translation
     * locale through this list, so dropping an entry stops that language being
     * translated, not merely displayed. To change only what visitors see,
     * filter universally_switcher_urls instead.
     *
     * @param array $languages    Each with name, originalName, region, flagUrl,
     *                            lang, variant, urlPrefix, isSource, isDisabled.
     * @param bool  $forceRefresh Whether the cache was bypassed.
     */
    $languages = apply_filters('universally_languages', $languages, $forceRefresh);

    return is_array($languages) ? $languages : [];
}

/**
 * Fetch site config (exclude pages, selectors) from the API.
 * Uses a short timeout to avoid blocking page loads if the API is down.
 *
 * @return array
 */
function universally_fetch_site_config(): array
{
    $apiKey = universally_get_api_key();

    if (empty($apiKey)) {
        return [];
    }

    $http = new \Universally\Http(null, 5);
    $response = $http->get('/connect/site-config', [
        'X-API-Key' => $apiKey,
    ]);

    if (!$response || empty($response['success'])) {
        return [];
    }

    return $response['data'] ?? [];
}

/**
 * Get cached exclude pages list.
 *
 * Returns an array of path patterns (e.g. "/checkout/", "/admin/*").
 * Cached for 15 minutes. Fails open: returns empty array on API failure
 * so the switcher is shown rather than hidden.
 *
 * @param bool $forceRefresh Force cache refresh
 * @return array
 */
function universally_get_site_config(bool $forceRefresh = false): array
{
    $cacheKey = 'universally_site_config';
    $config = get_transient($cacheKey);

    if ($config === false || $forceRefresh) {
        $config = universally_fetch_site_config();
        set_transient($cacheKey, $config, 15 * MINUTE_IN_SECONDS);
    }

    /**
     * Filter the site config fetched from the API (excludePages, siteId, …).
     *
     * Applied after the cache read, so filtered values are never persisted.
     *
     * @param array $config
     */
    $config = apply_filters('universally_site_config', is_array($config) ? $config : []);

    return is_array($config) ? $config : [];
}

function universally_get_exclude_pages(bool $forceRefresh = false): array
{
    $pages = universally_get_site_config($forceRefresh)['excludePages'] ?? [];

    /**
     * Filter the exclude-pages patterns.
     *
     * Each pattern is an exact path ("/checkout/") or a trailing wildcard
     * ("/admin/*"). Lets you keep pages untranslated in code rather than
     * maintaining the list in the dashboard.
     *
     * @param array $pages
     */
    $pages = apply_filters('universally_exclude_pages', is_array($pages) ? $pages : []);

    return is_array($pages) ? $pages : [];
}

/**
 * Get the connected project (site) id, used to deep-link into the dashboard
 * (e.g. {app}/projects/{id}/languages). Empty string if not connected or the
 * API doesn't report one yet. Sourced from the cached site config.
 */
function universally_get_site_id(): string
{
    $config = universally_get_site_config();
    // Self-heal: a site-config cached before the API exposed `siteId` won't have
    // it. Force one refresh (only while connected) so the dashboard deep-links
    // work immediately instead of after the 15-minute cache expires.
    if (!isset($config['siteId']) && universally_get_api_key() !== '') {
        $config = universally_get_site_config(true);
    }
    $id = $config['siteId'] ?? '';
    return is_string($id) ? $id : '';
}

/**
 * Translated URL slugs flags from the site config. An API that predates the
 * feature sends no `urlSlugs` object, which reads as both flags off.
 *
 * @return array{enabled: bool, used: bool}
 */
function universally_url_slugs_flags(): array
{
    $flags = universally_get_site_config()['urlSlugs'] ?? [];
    $flags = is_array($flags) ? $flags : [];

    return [
        'enabled' => !empty($flags['enabled']),
        'used' => !empty($flags['used']),
    ];
}

/**
 * Whether translated URL slugs are switched on for this site: links point at
 * translated paths and source pages advertise them in hreflang.
 */
function universally_url_slugs_enabled(): bool
{
    return universally_url_slugs_flags()['enabled'];
}

/**
 * Whether the site has ever stored a translated slug. Stays true after the
 * switch is turned off, so old translated URLs keep redirecting.
 */
function universally_url_slugs_used(): bool
{
    return universally_url_slugs_flags()['used'];
}

/**
 * Version baked into every cached resolve answer's key. Bumping it drops the
 * whole cache at once, without having to find and delete each transient.
 */
function universally_url_slug_cache_version(): int
{
    return max(1, (int) get_option('universally_url_slug_cache_version', 1));
}

function universally_bump_url_slug_cache_version(): void
{
    update_option('universally_url_slug_cache_version', universally_url_slug_cache_version() + 1, false);
}

/**
 * Whether two URL paths are the same once percent-encoding and case are
 * ignored. The API percent-encodes translated parts, so paths are never
 * compared byte for byte.
 */
function universally_url_paths_match(string $a, string $b): bool
{
    return strtolower(rawurldecode($a)) === strtolower(rawurldecode($b));
}

/**
 * Whether a value is a same-site absolute path the API may hand back.
 *
 * @param mixed $path
 */
function universally_is_safe_url_path($path): bool
{
    return is_string($path)
        && $path !== ''
        && $path[0] === '/'
        && strpos($path, '//') !== 0
        && strlen($path) <= 2048
        && strpbrk($path, "?#\\") === false;
}

/**
 * Ask the API how a path maps between its source and translated forms.
 *
 * $path is the request path without the language prefix (still
 * percent-encoded), $langCode the URL prefix it came under ('' for the source
 * language). Answers are cached for a day, failures for a minute.
 *
 * Fails open: returns null when the feature is off, the site isn't connected
 * or the API can't answer, and callers then behave exactly as without the
 * feature.
 *
 * @return array{sourcePath: string, redirectTo: string|null, alternates: array<string, string>}|null
 */
function universally_resolve_url_slug(string $langCode, string $path): ?array
{
    static $memo = [];

    if (!universally_url_slugs_enabled() && !universally_url_slugs_used()) {
        return null;
    }

    $apiKey = universally_get_api_key();
    if ($apiKey === '' || !universally_is_safe_url_path($path)) {
        return null;
    }

    $key = 'universally_us_' . universally_url_slug_cache_version() . '_' . md5($langCode . '|' . $path);

    if (!array_key_exists($key, $memo)) {
        $data = get_transient($key);

        if (!is_array($data)) {
            $response = (new Http(null, 3))->get(
                '/connect/url-slugs/resolve?' . http_build_query(['path' => $path, 'lang' => $langCode], '', '&', PHP_QUERY_RFC3986),
                ['X-API-Key' => $apiKey]
            );
            $data = is_array($response) && !empty($response['success'])
                ? universally_sanitize_resolved_url_slug($response['data'] ?? null)
                : null;
            // An empty array marks a failure, so a down API isn't asked on every request.
            set_transient($key, $data ?? [], $data !== null ? DAY_IN_SECONDS : MINUTE_IN_SECONDS);
        }

        $memo[$key] = !empty($data) ? $data : null;
    }

    if ($memo[$key] === null) {
        return null;
    }

    /**
     * Filter a resolved translated-slug answer.
     *
     * Applied after the cache read, so filtered values are never persisted.
     * Return null to ignore the answer for this request (the plugin then
     * routes the path as written, as if the feature were off).
     *
     * @param array  $resolved sourcePath (path WordPress serves), redirectTo
     *                         (prefixed path to 301 to, or null) and
     *                         alternates (URL prefix => path, '' = source).
     * @param string $langCode URL prefix of the request ('' for the source).
     * @param string $path     Request path without the language prefix.
     */
    $resolved = apply_filters('universally_resolved_url_slug', $memo[$key], $langCode, $path);

    return is_array($resolved) ? universally_sanitize_resolved_url_slug($resolved) : null;
}

/**
 * Keep only a well-formed resolve answer: same-site paths, string keys.
 *
 * @param mixed $data
 * @return array{sourcePath: string, redirectTo: string|null, alternates: array<string, string>}|null
 */
function universally_sanitize_resolved_url_slug($data): ?array
{
    if (!is_array($data) || !universally_is_safe_url_path($data['sourcePath'] ?? null)) {
        return null;
    }

    $redirectTo = $data['redirectTo'] ?? null;
    $rawAlternates = $data['alternates'] ?? null;
    $alternates = [];
    foreach (is_array($rawAlternates) ? $rawAlternates : [] as $prefix => $altPath) {
        if (universally_is_safe_url_path($altPath)) {
            $alternates[(string) $prefix] = $altPath;
        }
    }

    return [
        'sourcePath' => $data['sourcePath'],
        'redirectTo' => universally_is_safe_url_path($redirectTo) ? $redirectTo : null,
        'alternates' => $alternates,
    ];
}

/**
 * Alternates (URL prefix => path) of the current translated request, set by
 * UnifiedBuffer once the incoming path is resolved. Pass an array to store.
 *
 * @param array<string, string>|null $set
 * @return array<string, string>|null
 */
function universally_current_url_alternates(?array $set = null): ?array
{
    static $alternates = null;

    if ($set !== null) {
        $alternates = $set;
    }

    return $alternates;
}

/**
 * Check whether a path (already stripped of any language prefix) matches the
 * site's exclude-pages configuration.
 *
 * Supports exact paths (e.g. "/checkout/") and trailing wildcards
 * ("/admin/*"). Trailing slashes are ignored when comparing.
 */
function universally_path_is_excluded(string $path): bool
{
    $excludePages = universally_get_exclude_pages();
    $excluded = false;

    $normalized = '/' . ltrim($path, '/');
    $normalized = $normalized === '/' ? '/' : rtrim($normalized, '/');

    foreach ($excludePages as $pattern) {
        $p = trim((string) $pattern);
        if ($p === '') {
            continue;
        }

        if (substr($p, -2) === '/*') {
            $prefix = rtrim(substr($p, 0, -2), '/');
            if ($normalized === $prefix || strpos($normalized, $prefix . '/') === 0) {
                $excluded = true;
                break;
            }
        } else {
            if ($normalized === rtrim($p, '/')) {
                $excluded = true;
                break;
            }
        }
    }

    /**
     * Filter whether a path is excluded from translation.
     *
     * The final verdict, so it runs even when the pattern list is empty —
     * unlike universally_exclude_pages, which only reshapes the patterns.
     *
     * @param bool   $excluded   Whether the patterns matched.
     * @param string $normalized The path, normalized and prefix-stripped.
     * @param array  $patterns   The exclude patterns that were checked.
     */
    return (bool) apply_filters('universally_path_is_excluded', $excluded, $normalized, $excludePages);
}

/**
 * Get all languages with URLs and current status
 *
 * Returns all languages (source + targets) from the API with added URL and isCurrent fields.
 * Each language contains: name, originalName, flagUrl, urlPrefix, variant, region, isSource, url, isCurrent
 *
 * @return array Array of languages with complete data
 */
function universally_get_switcher_urls(): array
{
    $languages = universally_get_all_languages();

    if (empty($languages)) {
        return [];
    }

    $currentLang = universally_get_current_lang();
    // sanitize_text_field strips every %XX byte, which destroys emoji and non-Latin
    // slugs (e.g. /post-with-🎉/, /অ/). Keep the URL raw — esc_url is applied later
    // when each language URL is rendered into HTML attributes.
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- intentional; see comment above.
    $currentUrl = wp_unslash($_SERVER['REQUEST_URI'] ?? '/');
    $homeUrl = home_url();

    // Collect valid language prefixes for stripping
    $validPrefixes = [];
    foreach ($languages as $lang) {
        if (!empty($lang['urlPrefix'])) {
            $validPrefixes[] = $lang['urlPrefix'];
        }
    }

    // Strip any existing language prefix from the current URL
    $basePath = $currentUrl;
    foreach ($validPrefixes as $prefix) {
        if (preg_match('#^/' . preg_quote($prefix, '#') . '(/|$)#', $basePath)) {
            $basePath = preg_replace('#^/' . preg_quote($prefix, '#') . '(/?)#', '/$1', $basePath);
            break;
        }
    }

    // Translated URL slugs: per-language paths from the API. A translated
    // request stored them while routing; a source page asks once (cached) and
    // only while the feature is on.
    $alternates = universally_current_url_alternates();
    $baseQuery = '';
    $queryPos = strpos($basePath, '?');
    $pathOnly = $queryPos === false ? $basePath : substr($basePath, 0, $queryPos);
    if ($queryPos !== false) {
        $baseQuery = substr($basePath, $queryPos);
    }
    if ($alternates === null && $currentLang === null && universally_url_slugs_enabled() && !universally_path_is_non_translatable($pathOnly)) {
        $resolved = universally_resolve_url_slug('', $pathOnly);
        $alternates = $resolved !== null ? $resolved['alternates'] : null;
    }

    // Resolved up front: collision handling needs to see the whole set at once.
    $hreflangCodes = universally_resolve_hreflang_codes($languages);

    // Add URL, isCurrent and hreflang to each language
    foreach ($languages as $key => &$lang) {
        if (!is_array($lang)) {
            continue;
        }

        /**
         * Filter the hreflang code emitted for a single language.
         *
         * Applies to both the wp_head hreflang tags and the language switcher's
         * link attributes, so the whole plugin speaks one format.
         *
         * @param string $code The resolved code (e.g. "pt-BR" or "pt").
         * @param array  $lang The language entry it was resolved from.
         */
        $lang['hreflang'] = apply_filters('universally_hreflang_code', $hreflangCodes[$key] ?? '', $lang);

        $urlPrefix = $lang['urlPrefix'] ?? '';

        if (!empty($lang['isSource'])) {
            $lang['url'] = isset($alternates[''])
                ? $homeUrl . $alternates[''] . $baseQuery
                : $homeUrl . $basePath;
            $lang['isCurrent'] = ($currentLang === null);
        } elseif (!empty($urlPrefix)) {
            $lang['url'] = isset($alternates[$urlPrefix])
                ? $homeUrl . $alternates[$urlPrefix] . $baseQuery
                : $homeUrl . '/' . $urlPrefix . $basePath;
            $lang['isCurrent'] = ($currentLang === $urlPrefix);
        }

        if (isset($lang['url'])) {
            /**
             * Filter the URL for a single language.
             *
             * For URL layouts the plugin doesn't build itself, such as a
             * per-language subdomain. Translated slugs from the dashboard are
             * already applied when this runs.
             *
             * @param string $url      The path-prefixed URL.
             * @param array  $lang     The language entry.
             * @param string $basePath Current path, language prefix stripped.
             */
            $lang['url'] = (string) apply_filters('universally_language_url', $lang['url'], $lang, $basePath);
        }
    }
    unset($lang);

    /**
     * Filter the language set with URLs resolved for the current request.
     *
     * The canonical list behind both the language switcher and the hreflang
     * tags — the place to hide a language from visitors, reorder the switcher,
     * or hand the set to another plugin. Unlike universally_languages, changes
     * here don't affect which languages get translated.
     *
     * @param array $languages Each with url, isCurrent and hreflang added.
     */
    $languages = apply_filters('universally_switcher_urls', $languages);

    return is_array($languages) ? $languages : [];
}

/**
 * Get available target languages (excludes source)
 *
 * @return array Array of target languages only
 */
function universally_get_available_languages(): array
{
    $languages = universally_get_switcher_urls();

    // Filter to return only target languages (not source)
    return array_filter($languages, function ($lang) {
        return !isset($lang['isSource']) || $lang['isSource'] !== true;
    });
}

/**
 * Get language switcher HTML
 *
 * @param array $args Shortcode attributes (show_flags, show_names, flag_style)
 * @return string HTML output
 */
function universally_get_switcher(array $args = []): string
{
    $switcher = new \Universally\LanguageSwitcher();
    return $switcher->renderShortcode($args);
}

/**
 * Echo language switcher HTML
 *
 * @param array $args Shortcode attributes (show_flags, show_names, flag_style)
 */
function universally_switcher(array $args = [])
{
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- universally_get_switcher returns pre-escaped HTML
    echo universally_get_switcher($args);
}

/**
 * Which hreflang code format to emit.
 *
 * `region` (the default, and what the plugin has always emitted) keeps the
 * region-qualified code the API reports: fr-FR, pt-BR. `language` drops the
 * region so a single translation serves every speaker of that language: fr, pt.
 * Controlled by the "Hreflang Format" setting in the Preferences tab.
 *
 * @return string 'region' or 'language'
 */
function universally_get_hreflang_format(): string
{
    $settings = get_option('universally_settings', []);
    $format = is_array($settings) ? ($settings['hreflang_format'] ?? 'region') : 'region';

    /**
     * Filter the hreflang code format, overriding the setting.
     *
     * @param string $format Either 'region' or 'language'. Anything else
     *                       falls back to 'region'.
     */
    $format = apply_filters('universally_hreflang_format', $format);

    return $format === 'language' ? 'language' : 'region';
}

/**
 * Whether to remember a visitor's language and redirect them to it.
 *
 * When enabled (the default, and what the plugin has always done) a visit to
 * a translated URL stores the language in a 30-day cookie, and later requests
 * to unprefixed URLs redirect to that language. When disabled the cookie is
 * neither set nor honored, and a leftover cookie is expired on the next
 * unprefixed request. Controlled by the "Remember visitor's language" toggle
 * in the Preferences tab.
 *
 * @return bool
 */
function universally_remember_language_enabled(): bool
{
    $settings = get_option('universally_settings', []);
    $enabled = true;

    if (is_array($settings) && array_key_exists('remember_language', $settings)) {
        $enabled = (bool) $settings['remember_language'];
    }

    /**
     * Filter whether the visitor's language is remembered, overriding the setting.
     *
     * Return false to stop the plugin setting the universally_lang cookie and
     * redirecting unprefixed URLs to the remembered language.
     *
     * Read during `init` at priority 1 — register this filter before then
     * (top-level in a plugin file, in a theme's functions.php, or on
     * `plugins_loaded`). A callback added on `init` itself runs too late for
     * the redirect and cookie gate.
     *
     * @param bool $enabled Whether the language cookie and redirect are active.
     */
    return (bool) apply_filters('universally_remember_language', $enabled);
}

/**
 * Reduce a locale code to its language (and script) subtags, dropping the region.
 *
 * fr-FR → fr, pt-BR → pt, es-419 → es. Script subtags are kept and Titlecased
 * (zh-hans → zh-Hans) because Simplified and Traditional Chinese are distinct
 * written languages with distinct hreflang values — collapsing both to `zh`
 * would serve the wrong script to half the audience. Per BCP 47 a 4-alpha
 * subtag is a script, while 2-alpha and 3-digit subtags are regions.
 *
 * @param string $code Locale code (e.g. "pt-BR").
 * @return string Language-only code (e.g. "pt").
 */
function universally_strip_hreflang_region(string $code): string
{
    $parts = explode('-', $code);
    $result = [strtolower(array_shift($parts))];

    foreach ($parts as $part) {
        if (strlen($part) === 4 && ctype_alpha($part)) {
            $result[] = ucfirst(strtolower($part));
        }
    }

    return implode('-', $result);
}

/**
 * Resolve the hreflang code for each language in the set.
 *
 * Keyed by the same keys as $languages. In `language` format two locales can
 * reduce to the same code (fr-FR and fr-CA both → fr), which would emit
 * duplicate hreflang values — invalid markup that search engines discard.
 * When that happens the whole colliding group keeps its full region code, so
 * no language drops out of the alternates set.
 *
 * @param array $languages Languages from universally_get_all_languages().
 * @return array Map of language key → hreflang code.
 */
function universally_resolve_hreflang_codes(array $languages): array
{
    $base = [];

    foreach ($languages as $key => $lang) {
        if (!is_array($lang)) {
            continue;
        }

        // Region first, variant as fallback — the plugin's original behavior.
        $code = !empty($lang['region']) ? $lang['region'] : ($lang['variant'] ?? '');

        if ($code !== '') {
            $base[$key] = $code;
        }
    }

    if (universally_get_hreflang_format() !== 'language') {
        return $base;
    }

    $reduced = array_map('universally_strip_hreflang_region', $base);
    $counts = array_count_values($reduced);

    foreach ($reduced as $key => $code) {
        if ($counts[$code] > 1) {
            $reduced[$key] = $base[$key];
        }
    }

    return $reduced;
}

/**
 * Build the hreflang alternates as a code => URL map.
 *
 * The map is keyed by hreflang code, so duplicates collapse rather than
 * producing the conflicting tag pairs search engines discard. x-default is
 * appended last, pointing at the source language.
 *
 * @return array Map of hreflang code => absolute URL.
 */
function universally_get_hreflang_links(): array
{
    $languages = universally_get_switcher_urls();
    $links = [];
    $sourceUrl = '';

    foreach ($languages as $lang) {
        if (!is_array($lang) || empty($lang['url'])) {
            continue;
        }

        // Resolved in universally_get_switcher_urls(), honoring the
        // "Hreflang Format" setting and the universally_hreflang_code filter.
        $code = $lang['hreflang'] ?? '';

        if ($code === '') {
            continue;
        }

        $links[$code] = $lang['url'];

        // x-default target — captured here so it inherits the same guards.
        if (!empty($lang['isSource'])) {
            $sourceUrl = $lang['url'];
        }
    }

    if ($sourceUrl !== '') {
        $links['x-default'] = $sourceUrl;
    }

    /**
     * Filter the hreflang alternates before they are rendered.
     *
     * Keys are hreflang codes, values absolute URLs. Add, remove or retarget
     * entries without touching markup — escaping is applied afterwards, so
     * return plain strings. Return an empty array to emit nothing.
     *
     * @param array $links     Map of hreflang code => URL.
     * @param array $languages Languages with url, isCurrent and hreflang set.
     */
    $links = apply_filters('universally_hreflang_links', $links, $languages);

    if (!is_array($links)) {
        return [];
    }

    // Filters are third-party code: drop anything unrenderable rather than
    // emitting a malformed tag.
    $clean = [];
    foreach ($links as $code => $url) {
        $code = trim((string) $code);
        $url = is_scalar($url) ? trim((string) $url) : '';

        if ($code !== '' && $url !== '') {
            $clean[$code] = $url;
        }
    }

    return $clean;
}

/**
 * Get hreflang tags HTML
 *
 * @return string HTML markup for hreflang tags
 */
function universally_get_hreflang_tags(): string
{
    $links = universally_get_hreflang_links();

    if (empty($links)) {
        return '';
    }

    $output = "\n<!-- Universally hreflang tags -->\n";

    foreach ($links as $code => $url) {
        $output .= sprintf(
            '<link rel="alternate" hreflang="%s" href="%s" />' . "\n",
            esc_attr($code),
            esc_url($url)
        );
    }

    /**
     * Filter the complete hreflang tag markup before it is printed.
     *
     * Prefer the universally_hreflang_links filter for adding or removing
     * alternates. Use this one to replace the markup wholesale, or return an
     * empty string to suppress it — no need to remove the wp_head action.
     *
     * @param string $output The full markup, already escaped.
     * @param array  $links  Map of hreflang code => URL it was rendered from.
     */
    return apply_filters('universally_hreflang_tags', $output, $links);
}

/**
 * Output hreflang tags
 */
function universally_hreflang_tags()
{
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- universally_get_hreflang_tags returns pre-escaped HTML
    echo universally_get_hreflang_tags();
}

/**
 * Whether to block browser auto-translation on the front end.
 *
 * Defaults to false when the setting hasn't been saved. Controlled by the
 * "Prevent browser auto-translation" toggle in the Preferences tab.
 *
 * @return bool
 */
function universally_prevent_browser_translation_enabled(): bool
{
    $settings = get_option('universally_settings', []);

    if (!is_array($settings) || !array_key_exists('prevent_browser_translation', $settings)) {
        return false;
    }

    return (bool) $settings['prevent_browser_translation'];
}

/**
 * Whether to also block browser auto-translation on the original (source) language
 * pages, not just on translated pages.
 *
 * Defaults to false when the setting hasn't been saved, so by default the
 * notranslate tags are emitted only on translated pages. Controlled by the
 * "Also prevent it on the original language" toggle in the Preferences tab, which
 * only applies when "Prevent browser auto-translation" is enabled.
 *
 * @return bool
 */
function universally_prevent_browser_translation_on_source_enabled(): bool
{
    $settings = get_option('universally_settings', []);

    if (!is_array($settings) || !array_key_exists('prevent_browser_translation_source', $settings)) {
        return false;
    }

    return (bool) $settings['prevent_browser_translation_source'];
}

/**
 * Whether the notranslate tags should be emitted for the current request.
 *
 * Requires the master toggle to be on. Translated pages always qualify; the
 * original (source) language page qualifies only when the source-language toggle
 * is also enabled.
 *
 * @return bool
 */
function universally_should_emit_notranslate(): bool
{
    if (!universally_prevent_browser_translation_enabled()) {
        $should = false;
    } elseif (universally_is_translated_page()) {
        $should = true;
    } else {
        $should = universally_prevent_browser_translation_on_source_enabled();
    }

    /**
     * Filter whether the notranslate tags are emitted for this request.
     *
     * The single verdict behind both the meta tag and the translate="no"
     * attribute, so one filter covers both — useful to exempt a landing page,
     * or to opt in per template without touching the settings.
     *
     * @param bool $should
     */
    return (bool) apply_filters('universally_should_emit_notranslate', $should);
}

/**
 * Emit a notranslate meta tag (Google / Chrome) so the browser doesn't offer to
 * auto-translate the page — visitors should use the site's Universally
 * translations instead. Hooked on wp_head.
 */
function universally_notranslate_meta(): void
{
    if (!universally_should_emit_notranslate()) {
        return;
    }

    echo '<meta name="google" content="notranslate" />' . "\n";
}

/**
 * URL of the Universally browser runtime for this site, or '' when the site
 * is not connected yet.
 *
 * The runtime is the platform's single browser entry point: the served file
 * decides what runs (auto-redirect today, more later), so the tag is loaded
 * unconditionally and is inert until a feature is switched on in the
 * dashboard. Do not gate it on site config or plan fields.
 */
function universally_get_runtime_script_url(): string
{
    $publicKey = universally_get_public_api_key();
    $url = $publicKey === '' ? '' : universally_get_scripts_url() . '/p/' . $publicKey . '/s.js';

    /**
     * Filter the URL of the Universally browser runtime script.
     *
     * Return an empty string to stop the plugin printing the tag.
     *
     * @param string $url       Script URL, or '' when the site has no API key.
     * @param string $publicKey The site's public API key ('' when not connected).
     */
    return (string) apply_filters('universally_runtime_script_url', $url, $publicKey);
}

/**
 * Print the Universally browser runtime <script> tag. Hooked on wp_head.
 *
 * Plain async script, never type="module": the file reads
 * document.currentScript.src to find its own origin and key, which is null
 * for modules. No version query string either — the path is frozen and the
 * file is cached 15 minutes in the browser by design.
 */
function universally_runtime_script_tag(): void
{
    $url = universally_get_runtime_script_url();
    if ($url === '') {
        return;
    }

    wp_print_script_tag([
        'src' => $url,
        'async' => true,
    ]);
}

/**
 * Add the cross-browser translate="no" attribute to the <html> tag — honored by
 * Chrome, Edge, Firefox, and Safari. Hooked on the language_attributes filter so
 * it composes with WordPress's own lang="…" output.
 *
 * @param string $output Existing <html> attributes (e.g. lang="en-US").
 * @return string
 */
function universally_html_translate_attr(string $output): string
{
    if (universally_should_emit_notranslate() && strpos($output, 'translate=') === false) {
        $output .= ' translate="no"';
    }

    return $output;
}

/**
 * Whether a path (already stripped of any language prefix) points at an
 * endpoint the translator can never process: WordPress system endpoints,
 * feeds (any of WP's feed slugs), or known non-HTML files (sitemap.xml,
 * robots.txt, favicon.ico, …). HTML-like extensions (.html, .htm, .php) are
 * intentionally NOT matched so custom permalink structures keep translating.
 *
 * Requests to such paths under a /{lang}/ prefix are 301-redirected to the
 * source URL instead of serving untranslated content at a translated URL.
 *
 * @param string $path URL path, e.g. "/feed/" or "/wp-sitemap.xml".
 * @return bool
 */
function universally_path_is_non_translatable(string $path): bool
{
    // WordPress registers five feed slugs ($wp_rewrite->feeds), valid at the
    // root, under /comments/, and after any permalink. All are reserved, so a
    // real page can never own one of these segments.
    $feedSegment = '(^|/)(feed|rdf|rss|rss2|atom)(/|$)';

    // Known non-HTML file extensions. Deliberately an allowlist: a catch-all
    // "any dotted suffix" would also match .html/.htm/.php permalink
    // structures (/%postname%.html) and 301 every translated page back to
    // the source language.
    $fileExtension = '\.(xml|xsl|xslt|gz|txt|json|webmanifest|ico|rss|atom|rdf|kml'
        . '|css|js|map|png|jpe?g|gif|svg|webp|avif|bmp|pdf|woff2?|ttf|otf|eot'
        . '|mp3|mp4|webm|ogg|zip)$';

    $isNonTranslatable = (bool) (
        preg_match('#^/(wp-admin|wp-includes|wp-content|wp-login\.php|wp-json|wp-cron\.php|wp-trackback\.php|wp-comments-post\.php|xmlrpc\.php)(/|$)#', $path)
        || preg_match('#' . $feedSegment . '#', $path)
        || preg_match('#' . $fileExtension . '#i', $path)
    );

    /**
     * Filter whether a path is excluded from translated routing.
     *
     * @param bool   $isNonTranslatable Default classification.
     * @param string $path              The URL path being classified.
     */
    return (bool) apply_filters('universally_path_is_non_translatable', $isNonTranslatable, $path);
}

/**
 * Resolve a URL language code (e.g. "es") to its locale variant (e.g. "es-MX").
 *
 * @param string $urlCode Lowercase URL prefix code.
 * @return string|false Locale variant, or false when the code is not an
 *                      enabled target language.
 */
function universally_resolve_url_code_to_locale(string $urlCode)
{
    $allLanguages = universally_get_all_languages();

    if (!is_array($allLanguages) || empty($allLanguages)) {
        return false;
    }

    foreach ($allLanguages as $language) {
        if (isset($language['urlPrefix']) && $language['urlPrefix'] === $urlCode && empty($language['isDisabled'])) {
            return $language['variant'] ?? false;
        }
    }

    return false;
}

/**
 * Prefix a same-origin URL with /{langCode}/. Returns the URL unchanged when
 * it points at another host, hits a WordPress system path, or already carries
 * a valid language prefix.
 */
function universally_prefix_url_with_language(string $url, string $langCode): string
{
    $parsed = wp_parse_url($url);
    $path = $parsed['path'] ?? '/';

    $siteHost = wp_parse_url(home_url(), PHP_URL_HOST);
    if (!empty($parsed['host']) && $parsed['host'] !== $siteHost) {
        return $url;
    }

    if (preg_match('/^\/(wp-admin|wp-includes|wp-content|wp-login\.php|wp-json)/', $path)) {
        return $url;
    }

    $firstSegment = strtolower(explode('/', trim($path, '/'))[0] ?? '');
    if ($firstSegment !== '' && universally_resolve_url_code_to_locale($firstSegment) !== false) {
        return $url;
    }

    $newPath = '/' . $langCode . $path;
    $query = !empty($parsed['query']) ? '?' . $parsed['query'] : '';

    if (!empty($parsed['host'])) {
        $scheme = $parsed['scheme'] ?? 'https';
        return $scheme . '://' . $parsed['host'] . $newPath . $query;
    }

    return $newPath . $query;
}
