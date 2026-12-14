<?php
/**
 * Unified buffer for language detection and translation
 *
 * Handles URL-based language detection, WordPress URL rewriting,
 * and output buffer translation via the Universally API.
 *
 * @package Universally
 */

namespace Universally;

if (!defined('ABSPATH')) {
    exit;
}

class UnifiedBuffer
{
    private const LANG_COOKIE = 'universally_lang';
    private const SWITCH_PARAM = 'universally_switch';
    private const SOURCE_COOKIE_VALUE = 'source';
    private const SLUG_RECHECK_TRANSIENT = 'universally_url_slug_recheck';

    /** True when a translated GET skipped the slug lookup because the cached site config says the feature is off. */
    private $slugLookupSkipped = false;

    /** The translated request's own URI, kept before REQUEST_URI is rewritten to the source path. */
    private $originalRequestUri = '';

    public function __construct()
    {
        add_action('init', [$this, 'setup'], 1);
        add_action('template_redirect', [$this, 'recheckSlugsOn404'], 0);
    }

    /**
     * A translated URL that 404s while the cached site config says translated
     * slugs are off may be a slug the API already serves: the config is cached
     * for 15 minutes, and the API's refresh push can fail to reach the site.
     * Refetch the config (at most once a minute per site) and, if the feature
     * turns out to be on, send the visitor back to the same URL so it resolves.
     */
    public function recheckSlugsOn404(): void
    {
        if (!$this->slugLookupSkipped || !is_404() || get_transient(self::SLUG_RECHECK_TRANSIENT) !== false) {
            return;
        }
        set_transient(self::SLUG_RECHECK_TRANSIENT, 1, MINUTE_IN_SECONDS);
        universally_get_site_config(true);
        if (!universally_url_slugs_enabled() && !universally_url_slugs_used()) {
            return;
        }
        if ($this->originalRequestUri === '') {
            return;
        }
        nocache_headers();
        wp_safe_redirect(esc_url_raw(home_url($this->originalRequestUri)), 302);
        exit;
    }

    /**
     * @return array|false
     */
    private function translate(string $html, string $targetLanguage, string $sourceUrl)
    {
        $apiKey = universally_get_api_key();

        if (empty($apiKey)) {
            Log::error('API Key is not configured in settings.');
            return false;
        }

        return (new Http(universally_get_translator_url()))->post(
            '/v1/translate',
            [
                'html' => $html,
                'targetLanguage' => $targetLanguage,
                'sourceUrl' => $sourceUrl,
            ],
            ['X-API-Key' => $apiKey],
            true
        );
    }

    public function setup(): void
    {
        if (is_admin()) {
            return;
        }

        $isGet = isset($_SERVER['REQUEST_METHOD']) && 'GET' === $_SERVER['REQUEST_METHOD'];
        $detected = $this->detectLanguage();

        // For non-GET requests that don't carry the prefix in the URL (typical for
        // form POSTs whose action came from get_permalink()), fall back to the referer
        // so we can still translate the rendered response.
        if ($detected === false && !$isGet) {
            $refererLang = $this->detectLanguageFromReferer();
            if ($refererLang === false) {
                return;
            }
            $refererLocale = universally_resolve_url_code_to_locale($refererLang);
            if ($refererLocale === false) {
                return;
            }
            $langCode = $refererLang;
            $targetLocale = $refererLocale;
            $pathAfterPrefix = null;
        } elseif ($detected === false) {
            // GET without a URL prefix. An explicit ?universally_switch=source marker
            // (added by the switcher to the source-language link) means the visitor
            // opted back into the source language: record the opt-out with the same
            // cookie attributes used to set a language, then redirect to the clean
            // URL. Handled server-side so it works even when the switcher's click
            // handler doesn't run (new tab, prefetch, cookie path/domain mismatch).
            if ($this->isSourceSwitchRequest()) {
                $this->setSourceCookie();
                $this->redirectToCleanUrl();
            }
            // Remembering is off: forget any language preference left over from when
            // it was on, so already-cookied visitors stop being redirected without
            // needing the ?universally_switch=source escape hatch. A 'source' cookie
            // is not such a leftover — it is the visitor's explicit opt-out, shared
            // with the hosted runtime script, and must survive.
            if (!universally_remember_language_enabled()) {
                if (isset($_COOKIE[self::LANG_COOKIE])) {
                    $stored = sanitize_key(wp_unslash((string) $_COOKIE[self::LANG_COOKIE]));
                    if ($stored !== self::SOURCE_COOKIE_VALUE) {
                        $this->clearLanguageCookie();
                    }
                }
                return;
            }
            // Otherwise honor the visitor's stored preference.
            $preferredLang = $this->getPreferredLanguageFromCookie();
            if ($preferredLang !== null) {
                $this->redirectToPreferredLanguage($preferredLang);
            }
            return;
        } else {
            [$langCode, $targetLocale, $pathAfterPrefix] = $detected;
        }

        // GET-only navigation behaviors: trailing slash normalization, cookie
        // persistence, and bouncing /{lang}/excluded/ paths to the source URL.
        if ($isGet) {
            if ($pathAfterPrefix === null) {
                $this->redirectToTrailingSlash($langCode);
            }
            // Non-HTML endpoints (feeds, sitemaps, robots.txt, system paths)
            // must never serve source-language content with 200 at a /{lang}/
            // URL — bounce them to the source URL before touching cookies.
            if ($this->isNonTranslatableRequest($pathAfterPrefix)) {
                $this->redirectToSource($pathAfterPrefix);
            }
            if (universally_remember_language_enabled()) {
                $this->setLanguageCookie($langCode);
            }
        }

        // Translated URL slugs: map /{lang}/articole/x/ back to the source path
        // WordPress knows (/articles/x/). Non-GET requests are mapped too, so a
        // form posting to its own translated URL still reaches the right post.
        if ($pathAfterPrefix !== null) {
            $pathAfterPrefix = $this->resolveTranslatedPath($langCode, $pathAfterPrefix, $isGet);
        }

        // Runs on the source path, so a translated URL of an excluded page
        // still goes back to the source URL.
        if ($isGet && $pathAfterPrefix !== null && universally_path_is_excluded($pathAfterPrefix)) {
            $this->redirectToSource($pathAfterPrefix);
        }

        define('UNIVERSALLY_CURRENT_LANG', $langCode);
        define('UNIVERSALLY_CURRENT_LOCALE', $targetLocale);

        if ($pathAfterPrefix !== null) {
            $this->stripLanguagePrefix($pathAfterPrefix);
        }
        $this->preserveLanguagePrefixOnRedirects($langCode);
        (new Compat\Manager())->register($langCode);

        // Don't capture responses from endpoints that return JSON/XML — translating
        // those bodies as HTML would corrupt the response. Frontend HTML rendered as
        // a POST response (e.g. WC add-to-cart with default settings) still flows
        // through translateBuffer, with a Content-Type guard as defense in depth.
        if ($this->isNonHtmlEndpoint()) {
            return;
        }

        ob_start([$this, 'translateBuffer']);
    }

    private function isNonHtmlEndpoint(): bool
    {
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return true;
        }
        if (wp_doing_ajax()) {
            return true;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed by wp_parse_url; sanitize_text_field would corrupt percent-encoded UTF-8 in non-Latin slugs.
        $requestUri = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '';
        $path = (string) wp_parse_url($requestUri, PHP_URL_PATH);
        if ($path !== '' && preg_match('#^/(wp-json|xmlrpc\.php|wp-trackback\.php)(/|$)#', $path)) {
            return true;
        }
        // WooCommerce AJAX (?wc-ajax=...) bypasses admin-ajax and returns JSON.
        // Nonce verification is irrelevant here — we're deciding whether to attach an
        // output buffer based on the presence of a query parameter, not processing it.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['wc-ajax'])) {
            return true;
        }
        return false;
    }

    /**
     * Detect language prefix from the current request URI.
     *
     * @return array{string, string, string|null}|false [langCode, targetLocale, pathAfterPrefix] or false
     */
    private function detectLanguage()
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- URL is parsed by wp_parse_url; sanitize_text_field would strip percent-encoded UTF-8 (emoji, non-Latin slugs).
        $requestUri = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '/';
        return $this->parseLanguageFromUrl($requestUri);
    }

    /**
     * Detect the language prefix of the request's referrer (same-origin only).
     * Used on non-GET requests like comment POSTs, which target prefix-less endpoints.
     *
     * @return string|false langCode or false
     */
    private function detectLanguageFromReferer()
    {
        if (empty($_SERVER['HTTP_REFERER'])) {
            return false;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed by wp_parse_url; same UTF-8 concern as REQUEST_URI.
        $referer = wp_unslash($_SERVER['HTTP_REFERER']);
        $refererHost = wp_parse_url($referer, PHP_URL_HOST);
        $siteHost = wp_parse_url(home_url(), PHP_URL_HOST);

        if ($refererHost !== $siteHost) {
            return false;
        }

        $parsed = $this->parseLanguageFromUrl($referer);
        if ($parsed === false) {
            return false;
        }

        return $parsed[0];
    }

    /**
     * @return array{string, string, string|null}|false [langCode, targetLocale, pathAfterPrefix] or false
     */
    private function parseLanguageFromUrl(string $url)
    {
        $parsedUri = wp_parse_url($url);
        $rawPath = $parsedUri['path'] ?? '/';

        // Match the language prefix on a decoded copy of the path so that a percent-encoded
        // first segment (e.g. an emoji or non-Latin slug like /bn/অ/) doesn't accidentally
        // match the [a-z0-9-]{2,6} prefix pattern. Keep the original $rawPath for $pathAfterPrefix
        // so emoji/non-Latin slugs survive intact when written back to $_SERVER['REQUEST_URI'].
        $decodedPath = rawurldecode($rawPath);

        if (!preg_match('/^\/([a-z0-9-]{2,6})(\/.*)?$/i', $decodedPath, $matches)) {
            return false;
        }

        $langCode = strtolower($matches[1]);
        $targetLocale = universally_resolve_url_code_to_locale($langCode);

        if ($targetLocale === false) {
            return false;
        }

        // Strip the (ASCII) /{langCode} prefix off the raw path so percent-encoded
        // characters in the remaining slug are preserved verbatim for WP's router.
        $rawAfterPrefix = substr($rawPath, strlen('/' . $matches[1]));
        $pathAfterPrefix = $rawAfterPrefix !== '' ? $rawAfterPrefix : null;

        return [$langCode, $targetLocale, $pathAfterPrefix];
    }

    /**
     * Resolve a prefixed request path through the translated-slugs map.
     * Returns the source path WordPress should route, or the path unchanged
     * when the feature is off or the API can't answer. On GET, 301s when the
     * API names a different canonical URL (e.g. the prefix-only form of a page
     * that has a translated slug).
     */
    private function resolveTranslatedPath(string $langCode, string $pathAfterPrefix, bool $isGet): string
    {
        if (universally_path_is_non_translatable($pathAfterPrefix)) {
            return $pathAfterPrefix;
        }

        if ($isGet && !universally_url_slugs_enabled() && !universally_url_slugs_used()) {
            $this->slugLookupSkipped = true;
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- kept verbatim for the recheck redirect, which escapes it.
            $this->originalRequestUri = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '';
        }

        $resolved = universally_resolve_url_slug($langCode, $pathAfterPrefix);
        if ($resolved === null) {
            return $pathAfterPrefix;
        }

        $redirectTo = $resolved['redirectTo'];
        if ($isGet && $redirectTo !== null && !universally_url_paths_match($redirectTo, '/' . $langCode . $pathAfterPrefix)) {
            $this->redirectToPath($redirectTo);
        }

        universally_current_url_alternates($resolved['alternates']);

        // Keep the request's own bytes when only the encoding differs.
        return universally_url_paths_match($resolved['sourcePath'], $pathAfterPrefix)
            ? $pathAfterPrefix
            : $resolved['sourcePath'];
    }

    /**
     * 301 to a same-site path, keeping the query string. The redirect is
     * cached for a day only: these mappings flip when the site owner turns
     * translated slugs off, and a browser holding a permanent 301 the other
     * way would loop.
     */
    private function redirectToPath(string $path): void
    {
        if (!empty($_SERVER['QUERY_STRING'])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw wraps the full URL below.
            $path .= '?' . wp_unslash($_SERVER['QUERY_STRING']);
        }
        if (!headers_sent()) {
            header('Cache-Control: max-age=' . DAY_IN_SECONDS);
        }
        wp_safe_redirect(esc_url_raw(home_url($path)), 301);
        exit;
    }

    private function redirectToSource(string $pathAfterPrefix): void
    {
        $redirectUrl = $pathAfterPrefix === '' ? '/' : $pathAfterPrefix;
        if (!empty($_SERVER['QUERY_STRING'])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw wraps the full URL below.
            $redirectUrl .= '?' . wp_unslash($_SERVER['QUERY_STRING']);
        }
        wp_safe_redirect(esc_url_raw(home_url($redirectUrl)), 301);
        exit;
    }

    /**
     * Whether the current prefixed request targets an endpoint the translator
     * can never process (feed, sitemap, file-like or WP system path).
     */
    private function isNonTranslatableRequest(string $pathAfterPrefix): bool
    {
        // WordPress renders a feed for ?feed=rss2 on any URL. Presence check
        // only — the value is never used, so nonce verification doesn't apply.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['feed'])) {
            return true;
        }

        return universally_path_is_non_translatable($pathAfterPrefix);
    }

    /**
     * For visitors with a stored language preference, redirect unprefixed GET
     * requests to the matching /{lang}/ URL. Skips WordPress system endpoints,
     * file-like paths, and pages excluded from translation.
     */
    private function redirectToPreferredLanguage(string $langCode): void
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed by wp_parse_url; sanitize_text_field would corrupt percent-encoded UTF-8.
        $requestUri = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '/';
        $parsed = wp_parse_url($requestUri);
        $path = $parsed['path'] ?? '/';

        // Skip endpoints that are never translated (system paths, feeds,
        // file-like URLs such as sitemap.xml or robots.txt).
        if (universally_path_is_non_translatable($path)) {
            return;
        }

        // Skip pages excluded from translation — they live at the source URL.
        if (universally_path_is_excluded($path)) {
            return;
        }

        $newPath = '/' . $langCode . $path;
        // Translated URL slugs: send the visitor straight to the translated
        // path instead of the prefix-only one, saving a second redirect.
        if (universally_url_slugs_enabled()) {
            $resolved = universally_resolve_url_slug('', $path);
            if ($resolved !== null && isset($resolved['alternates'][$langCode])) {
                $newPath = $resolved['alternates'][$langCode];
            }
        }
        $query = !empty($parsed['query']) ? '?' . $parsed['query'] : '';

        wp_safe_redirect(esc_url_raw(home_url($newPath . $query)), 302);
        exit;
    }

    private function setLanguageCookie(string $langCode): void
    {
        if (headers_sent()) {
            return;
        }

        $existing = isset($_COOKIE[self::LANG_COOKIE])
            ? sanitize_key(wp_unslash((string) $_COOKIE[self::LANG_COOKIE]))
            : '';
        if ($existing === $langCode) {
            return;
        }

        setcookie(self::LANG_COOKIE, $langCode, $this->languageCookieOptions(time() + 30 * DAY_IN_SECONDS));
        // Reflect into $_COOKIE so later code in this request sees the new value.
        $_COOKIE[self::LANG_COOKIE] = $langCode;
    }

    /**
     * Record that the visitor chose the source language by storing the literal
     * value 'source' in the preference cookie.
     *
     * The hosted runtime script (s.js) shares this cookie: 'source' tells it the
     * visitor opted out of the browser-language redirect, whereas deleting the
     * cookie would put them back in the first-visit state and the script would
     * redirect them again.
     */
    private function setSourceCookie(): void
    {
        if (headers_sent()) {
            return;
        }

        setcookie(
            self::LANG_COOKIE,
            self::SOURCE_COOKIE_VALUE,
            $this->languageCookieOptions(time() + 30 * DAY_IN_SECONDS)
        );
        // Reflect into $_COOKIE so later code in this request sees the new value.
        $_COOKIE[self::LANG_COOKIE] = self::SOURCE_COOKIE_VALUE;
    }

    /**
     * Expire the preference cookie using the exact same path/domain attributes it
     * was set with — browsers only match a deletion against an identical cookie.
     */
    private function clearLanguageCookie(): void
    {
        if (!headers_sent()) {
            setcookie(self::LANG_COOKIE, '', $this->languageCookieOptions(time() - YEAR_IN_SECONDS));
        }
        unset($_COOKIE[self::LANG_COOKIE]);
    }

    private function languageCookieOptions(int $expires): array
    {
        return [
            'expires' => $expires,
            'path' => defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/',
            'domain' => defined('COOKIE_DOMAIN') && COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
            'secure' => is_ssl(),
            'httponly' => false,
            'samesite' => 'Lax',
        ];
    }

    private function isSourceSwitchRequest(): bool
    {
        // Navigational opt-out marker, not a state-changing form action — nonce
        // verification doesn't apply (worst case a crafted link clears a cookie).
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!isset($_GET[self::SWITCH_PARAM])) {
            return false;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return sanitize_key(wp_unslash((string) $_GET[self::SWITCH_PARAM])) === 'source';
    }

    /**
     * Redirect to the current URL with the ?universally_switch marker removed,
     * keeping the rest of the query string byte-for-byte (no re-encoding that
     * could corrupt percent-encoded UTF-8).
     */
    private function redirectToCleanUrl(): void
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed by wp_parse_url; sanitize_text_field would corrupt percent-encoded UTF-8.
        $requestUri = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '/';
        $parsed = wp_parse_url($requestUri);
        $path = $parsed['path'] ?? '/';

        $query = '';
        if (!empty($parsed['query'])) {
            $pairs = array_filter(explode('&', $parsed['query']), function (string $pair): bool {
                return $pair !== self::SWITCH_PARAM && strpos($pair, self::SWITCH_PARAM . '=') !== 0;
            });
            if (!empty($pairs)) {
                $query = '?' . implode('&', $pairs);
            }
        }

        wp_safe_redirect(esc_url_raw(home_url($path . $query)), 302);
        exit;
    }

    private function getPreferredLanguageFromCookie(): ?string
    {
        if (empty($_COOKIE[self::LANG_COOKIE])) {
            return null;
        }

        $lang = strtolower(sanitize_key((string) wp_unslash($_COOKIE[self::LANG_COOKIE])));
        if ($lang === '') {
            return null;
        }

        // Also filters out the 'source' opt-out value: it is not a language code.
        if (universally_resolve_url_code_to_locale($lang) === false) {
            return null;
        }

        return $lang;
    }

    private function redirectToTrailingSlash(string $langCode): void
    {
        $redirectUrl = '/' . $langCode . '/';
        if (!empty($_SERVER['QUERY_STRING'])) {
            // Don't run the query string through sanitize_text_field — it strips every
            // %XX byte, which destroys emoji and non-Latin characters.
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw wraps the full URL below.
            $redirectUrl .= '?' . wp_unslash($_SERVER['QUERY_STRING']);
        }
        wp_safe_redirect(esc_url_raw(home_url($redirectUrl)), 301);
        exit;
    }

    private function stripLanguagePrefix(string $pathAfterPrefix): void
    {
        $newRequestUri = $pathAfterPrefix;
        if (!empty($_SERVER['QUERY_STRING'])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- written back to $_SERVER for WP to consume; sanitize_text_field would corrupt percent-encoded UTF-8.
            $newRequestUri .= '?' . wp_unslash($_SERVER['QUERY_STRING']);
        }
        $_SERVER['REQUEST_URI'] = $newRequestUri;
    }

    /**
     * Preserve language prefix on any WordPress redirect (trailing slash, canonical, slug changes).
     */
    private function preserveLanguagePrefixOnRedirects(string $langCode): void
    {
        add_filter('wp_redirect', function (string $location) use ($langCode): string {
            return universally_prefix_url_with_language($location, $langCode);
        });
    }

    public function translateBuffer(string $buffer): string
    {
        if (empty(trim($buffer))) {
            return $buffer;
        }

        // Defense in depth: if some handler short-circuited and emitted a non-HTML
        // response (JSON, XML, plain text), don't hand it to the HTML translator.
        foreach (headers_list() as $header) {
            if (stripos($header, 'content-type:') !== 0) {
                continue;
            }
            if (stripos($header, 'text/html') === false) {
                return $buffer;
            }
            break;
        }

        $targetLanguage = UNIVERSALLY_CURRENT_LOCALE;
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw wraps the full URL; sanitize_text_field would corrupt percent-encoded UTF-8.
        $sourceUrl = is_404() ? home_url('/404') : esc_url_raw(home_url(wp_unslash($_SERVER['REQUEST_URI'] ?? '/')));

        try {
            $response = $this->translate($buffer, $targetLanguage, $sourceUrl);

            if (!empty($response['success']) && !empty($response['data']['translatedHtml'])) {
                $this->handleLimitReached($response['data']['metadata'] ?? []);
                return $response['data']['translatedHtml'];
            }

            Log::debug('Translation response did not contain translated HTML', [
                'url' => $sourceUrl,
                'response' => $response,
            ]);
            return $buffer;
        } catch (\Exception $e) {
            Log::exception($e, 'Translation failed');
            return $buffer;
        }
    }

    private function handleLimitReached(array $metadata): void
    {
        if (!empty($metadata['limitReached'])) {
            set_transient('universally_limit_reached', true, 15 * MINUTE_IN_SECONDS);
        } else {
            delete_transient('universally_limit_reached');
        }
    }

}
