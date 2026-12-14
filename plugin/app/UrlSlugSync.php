<?php
/**
 * Tells Universally when a published post's slug changes, so its translated
 * slugs follow the post to the new URL.
 *
 * @package Universally
 */

namespace Universally;

if (!defined('ABSPATH')) {
    exit;
}

class UrlSlugSync
{
    private const MAX_SLUG_LENGTH = 200;

    public function __construct()
    {
        add_action('post_updated', [$this, 'onPostUpdated'], 10, 3);
    }

    /**
     * @param int      $postId
     * @param \WP_Post $after
     * @param \WP_Post $before
     */
    public function onPostUpdated($postId, $after, $before): void
    {
        if (!($after instanceof \WP_Post) || !($before instanceof \WP_Post)) {
            return;
        }
        if ($after->post_status !== 'publish' || !is_post_type_viewable($after->post_type)) {
            return;
        }

        // post_name is stored percent-encoded for non-Latin slugs; the API
        // keys parts decoded.
        $from = rawurldecode((string) $before->post_name);
        $to = rawurldecode((string) $after->post_name);

        if (!$this->isPart($from) || !$this->isPart($to) || universally_url_paths_match($from, $to)) {
            return;
        }
        if (!universally_url_slugs_used()) {
            return;
        }

        $apiKey = universally_get_api_key();
        if ($apiKey === '') {
            return;
        }

        (new Http(null, 3))->postNonBlocking(
            '/connect/url-slugs/rename',
            ['from' => $from, 'to' => $to],
            ['X-API-Key' => $apiKey]
        );

        // The API doesn't push refresh-site-config for a rename the plugin
        // started, so drop the cached resolve answers here: otherwise the old
        // slug's answers would linger for up to a day.
        universally_bump_url_slug_cache_version();
    }

    private function isPart(string $slug): bool
    {
        return $slug !== '' && strpos($slug, '/') === false && strlen($slug) <= self::MAX_SLUG_LENGTH;
    }
}
