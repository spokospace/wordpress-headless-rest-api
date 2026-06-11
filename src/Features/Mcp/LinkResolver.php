<?php

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features\Mcp;

final class LinkResolver
{
    private const LINKABLE_POST_TYPES = ['post', 'page'];

    /**
     * Resolve a target post into the language-correct counterpart for the source post.
     *
     * The Astro frontend at polo.blue serves /pl/... and /en/... paths; an English post
     * must not link to a Polish target's URL even if the editor passed a PL post ID.
     * We resolve via Polylang's translation pair (with a published-status guard) and
     * fall back to the source target when no translation exists.
     */
    public static function resolveTarget(int $targetPostId, int $sourcePostId): array
    {
        $effectiveId  = $targetPostId;
        $resolvedFrom = null;

        if (function_exists('pll_get_post_language') && function_exists('pll_get_post')) {
            $sourceLang = (string) pll_get_post_language($sourcePostId);
            $targetLang = (string) pll_get_post_language($targetPostId);
            if ($sourceLang !== '' && $targetLang !== '' && $sourceLang !== $targetLang) {
                $candidate = (int) pll_get_post($targetPostId, $sourceLang);
                if ($candidate > 0 && in_array(get_post_status($candidate), ['publish', 'private', 'future'], true)) {
                    $effectiveId  = $candidate;
                    $resolvedFrom = $targetPostId;
                }
            }
        }

        $permalink = get_permalink($effectiveId);
        $url       = $permalink === false ? null : wp_make_link_relative($permalink);
        $language  = function_exists('pll_get_post_language')
            ? ((string) pll_get_post_language($effectiveId) ?: null)
            : null;

        return [
            'id'            => $effectiveId,
            'url'           => $url,
            'language'      => $language,
            'resolved_from' => $resolvedFrom,
            'title'         => (string) get_the_title($effectiveId),
        ];
    }

    /**
     * Best-effort URL → post ID. Handles relative (`/pl/foo/`), absolute on WP host
     * (`https://blog.polo.blue/foo/`), and absolute on the headless frontend
     * (`https://polo.blue/pl/foo/`) by trying url_to_postid first and falling back
     * to slug lookup on the last path segment.
     */
    public static function postIdFromUrl(string $url): ?int
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        $candidate = url_to_postid($url);
        if ($candidate > 0) {
            return $candidate;
        }

        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if ($path === '') {
            return null;
        }
        $segments = array_values(array_filter(
            explode('/', $path),
            static fn ($s) => $s !== '' && !in_array($s, ['pl', 'en'], true)
        ));
        if (empty($segments)) {
            return null;
        }
        $slug = end($segments);

        foreach (self::LINKABLE_POST_TYPES as $postType) {
            $post = get_page_by_path($slug, OBJECT, $postType);
            if ($post instanceof \WP_Post) {
                return (int) $post->ID;
            }
        }

        return null;
    }

    /**
     * True if a URL points at this WP site or the configured headless frontend.
     * Relative paths (`/foo/`, `foo/`) are treated as internal.
     */
    public static function isInternalUrl(string $url): bool
    {
        if ($url === '' || str_starts_with($url, '#') || str_starts_with($url, 'mailto:') || str_starts_with($url, 'tel:')) {
            return false;
        }
        if (!preg_match('#^https?://#i', $url)) {
            return true;
        }

        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        if ($host === '') {
            return false;
        }

        $homeHost = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        if ($homeHost !== '' && strcasecmp($host, $homeHost) === 0) {
            return true;
        }

        $headlessUrl = (string) get_option('spoko_rest_headless_client_url', '');
        if ($headlessUrl !== '') {
            $headlessHost = (string) wp_parse_url($headlessUrl, PHP_URL_HOST);
            if ($headlessHost !== '' && strcasecmp($host, $headlessHost) === 0) {
                return true;
            }
        }

        return false;
    }
}
