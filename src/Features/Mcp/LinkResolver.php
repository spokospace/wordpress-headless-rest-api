<?php

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features\Mcp;

final class LinkResolver
{
    private const LINKABLE_POST_TYPES = ['post', 'page'];

    /** @var array<string, int|null> Request-scoped memo for postIdFromUrl. */
    private static array $urlIdCache = [];

    // polo.blue serves /pl/... and /en/... paths, so an EN post must not link
    // to a PL permalink even when the editor passes a PL post ID. We swap to
    // the same-language Polylang translation when one exists and is published.
    public static function resolveTarget(int $targetPostId, int $sourcePostId): array
    {
        $effectiveId  = $targetPostId;
        $resolvedFrom = null;

        if (function_exists('pll_get_post_language') && function_exists('pll_get_post')) {
            $sourceLang = (string) pll_get_post_language($sourcePostId);
            $targetLang = (string) pll_get_post_language($targetPostId);
            if ($sourceLang !== '' && $targetLang !== '' && $sourceLang !== $targetLang) {
                $candidate = (int) pll_get_post($targetPostId, $sourceLang);
                if ($candidate > 0 && in_array(get_post_status($candidate), Posts::PUBLISH_STATUSES, true)) {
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

    public static function postIdFromUrl(string $url): ?int
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }
        if (array_key_exists($url, self::$urlIdCache)) {
            return self::$urlIdCache[$url];
        }

        $candidate = url_to_postid($url);
        if ($candidate > 0) {
            return self::$urlIdCache[$url] = $candidate;
        }

        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if ($path === '') {
            return self::$urlIdCache[$url] = null;
        }
        $segments = array_values(array_filter(
            explode('/', $path),
            static fn ($s) => $s !== '' && !in_array($s, ['pl', 'en'], true)
        ));
        if (empty($segments)) {
            return self::$urlIdCache[$url] = null;
        }
        $slug = end($segments);

        foreach (self::LINKABLE_POST_TYPES as $postType) {
            $post = get_page_by_path($slug, OBJECT, $postType);
            if ($post instanceof \WP_Post) {
                return self::$urlIdCache[$url] = (int) $post->ID;
            }
        }

        return self::$urlIdCache[$url] = null;
    }

    public static function isInternalUrl(string $url): bool
    {
        $url = trim($url);
        if ($url === '' || str_starts_with($url, '#')) {
            return false;
        }
        // Protocol-relative (//evil.com/x) and any scheme other than http/https
        // (javascript:, data:, mailto:, tel:, …) is never "internal".
        if (str_starts_with($url, '//') || preg_match('#^[a-z][a-z0-9+.\-]*:#i', $url) && !preg_match('#^https?://#i', $url)) {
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
