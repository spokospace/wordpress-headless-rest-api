<?php

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features;

defined('ABSPATH') || exit;

use Spoko\EnhancedRestAPI\Helpers\PostContext;
use Spoko\EnhancedRestAPI\Services\{CacheVersion, ErrorLogger, GA4Client};
use WP_REST_Request;
use WP_REST_Response;

/**
 * GA4 Popular Posts Feature
 *
 * Provides REST API endpoint for fetching popular posts based on
 * Google Analytics 4 pageview data. Supports multilingual sites via Polylang.
 *
 * Endpoint: GET /wp-json/spoko/v1/posts/popular
 *
 * @since 1.1.0
 */
class GA4PopularPosts
{
    private const REST_NAMESPACE = 'spoko/v1';
    private const REST_ROUTE = '/posts/popular';
    private const DEFAULT_LIMIT = 20;
    private const CACHE_KEY_PREFIX = 'ga4_popular_';
    private const EMPTY_REPORT_TTL = 5 * MINUTE_IN_SECONDS;

    public function __construct(
        private ErrorLogger $logger,
        private GA4Client $ga4Client
    ) {}

    /**
     * Register REST API routes
     */
    public function registerRestRoutes(): void
    {
        if (!get_option('spoko_rest_ga4_popular_enabled', false)) {
            return;
        }

        register_rest_route(self::REST_NAMESPACE, self::REST_ROUTE, [
            'methods' => 'GET',
            'callback' => [$this, 'getPopularPosts'],
            // Public and read-only: published posts only, as the posts route lists them.
            'permission_callback' => '__return_true',
            'args' => [
                'limit' => [
                    'description' => 'Maximum number of posts to return',
                    'type' => 'integer',
                    'required' => false,
                    'default' => self::DEFAULT_LIMIT,
                    'minimum' => 1,
                    'maximum' => 50,
                    'validate_callback' => fn($param) =>
                        filter_var($param, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]) !== false
                ],
                'period' => [
                    'description' => 'Time period for analytics data',
                    'type' => 'string',
                    'required' => false,
                    'default' => '30d',
                    'enum' => CacheVersion::PAGEVIEWS_PERIODS
                ],
                'lang' => $this->languageArg()
            ]
        ]);
    }

    /**
     * `lang` must be a registered Polylang language slug, or empty (no filter). Without Polylang the
     * filter does nothing, so any plain slug is accepted and then ignored.
     */
    private function languageArg(): array
    {
        $arg = [
            'description' => 'Filter by language (Polylang language slug)',
            'type' => 'string',
            'required' => false,
            'default' => null,
            'pattern' => '^[a-z0-9_-]*$',
        ];

        if (function_exists('pll_languages_list')) {
            $arg['enum'] = [...pll_languages_list(['fields' => 'slug']), ''];
        }

        return $arg;
    }

    /**
     * Handle GET /wp-json/spoko/v1/posts/popular
     */
    public function getPopularPosts(WP_REST_Request $request): WP_REST_Response
    {
        $limit = (int) $request->get_param('limit');
        $period = $request->get_param('period');
        // Without Polylang there is nothing to filter by; keep the value out of the cache key and response.
        $lang = function_exists('pll_languages_list') ? $request->get_param('lang') : null;

        // Validate GA4 configuration
        $propertyId = get_option('spoko_rest_ga4_property_id', '');
        if (empty($propertyId)) {
            return new WP_REST_Response([
                'code' => 'ga4_not_configured',
                'message' => 'GA4 Property ID is not configured'
            ], 503);
        }

        $cacheDuration = (int) get_option('spoko_rest_ga4_cache_hours', 6) * HOUR_IN_SECONDS;

        // The GA4 pageviews, already matched to post IDs, are a transient: also on a site without a
        // persistent object cache, visitors' requests ask Google once per cache duration. A failed or
        // empty report is asked again after a few minutes, not on every request.
        $transient = CacheVersion::PAGEVIEWS_TRANSIENT . $period;
        $report = get_transient($transient);
        $fromCache = is_array($report);

        if (!$fromCache) {
            $pageviews = $this->mapPathsToPostIds($this->ga4Client->fetchPageViews($propertyId, $period, 100));
            $report = ['pageviews' => $pageviews, 'time' => time()];
            set_transient($transient, $report, $pageviews ? $cacheDuration : self::EMPTY_REPORT_TTL);
        }

        // The formatted list holds titles, excerpts and status, so its key follows post and term
        // changes (CacheVersion): after a post edit it is formatted again from the same pageviews.
        $postsKey = CacheVersion::key(self::CACHE_KEY_PREFIX . "{$period}_{$report['time']}" . ($lang ? "_{$lang}" : ''));
        $posts = wp_cache_get($postsKey, CacheVersion::GROUP);

        if ($posts === false) {
            $posts = $this->formatPosts($report['pageviews'], $lang);
            // Only a guest's list is kept for everyone: plugins may show more of an excerpt to members.
            if ($report['pageviews'] && !is_user_logged_in()) {
                wp_cache_set($postsKey, $posts, CacheVersion::GROUP, $cacheDuration);
            }
        }

        return $this->formatResponse($posts, $limit, $period, $lang, $fromCache ? $report['time'] : null);
    }

    /**
     * Match GA4 URL paths to post IDs: [post ID => pageviews], most viewed first, each post once.
     */
    private function mapPathsToPostIds(array $ga4Data): array
    {
        $pageviews = [];

        foreach ($ga4Data as $item) {
            $path = $item['path'];

            // Try to find post by URL, then by the slug in the path
            $postId = url_to_postid(home_url($path)) ?: $this->findPostBySlug($path);

            if ($postId && !isset($pageviews[$postId])) {
                $pageviews[$postId] = (int) $item['pageviews'];
            }
        }

        return $pageviews;
    }

    /**
     * The published posts among [post ID => pageviews], in the requested language, formatted.
     */
    private function formatPosts(array $pageviews, ?string $lang): array
    {
        _prime_post_caches(array_keys($pageviews));
        // The featured images too: formatPostData() reads each one's sizes and alt text.
        _prime_post_caches(array_filter(array_map('get_post_thumbnail_id', array_keys($pageviews))));
        $posts = [];

        foreach ($pageviews as $postId => $views) {
            $post = get_post($postId);
            if (!$post || $post->post_status !== 'publish' || $post->post_type !== 'post') {
                continue;
            }

            // Filter by language if specified (Polylang)
            if ($lang && function_exists('pll_get_post_language') && pll_get_post_language($postId, 'slug') !== $lang) {
                continue;
            }

            $posts[] = $this->formatPostData($post, $views);
        }

        return $posts;
    }

    /**
     * Try to find post by slug extracted from path
     */
    private function findPostBySlug(string $path): ?int
    {
        // Remove leading/trailing slashes and get last segment
        $path = trim($path, '/');
        $segments = explode('/', $path);
        $slug = end($segments);

        if (empty($slug)) {
            return null;
        }

        // Remove query string and fragment
        $slug = strtok($slug, '?#');

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $postId = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts}
                WHERE post_name = %s
                AND post_type = 'post'
                AND post_status = 'publish'
                LIMIT 1",
                $slug
            )
        );

        return $postId ? (int) $postId : null;
    }

    /**
     * Format post data for API response
     */
    private function formatPostData(\WP_Post $post, int $pageviews): array
    {
        $featuredImageId = get_post_thumbnail_id($post->ID);

        // The list is cached for every reader, so a protected post's excerpt is never shown, as in
        // core REST (get_the_excerpt() would follow the first reader's password cookie).
        $excerpt = '';
        if ($post->post_password === '') {
            // Core's filter, applied as the posts endpoint does: with the post as the global post.
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            $excerpt = PostContext::with($post, static fn() => apply_filters('the_excerpt', get_the_excerpt($post)));
        }

        $data = [
            'id' => $post->ID,
            'title' => ['rendered' => get_the_title($post)],
            'slug' => $post->post_name,
            'link' => wp_make_link_relative(get_permalink($post)),
            'date' => get_post_datetime($post)?->format('c'),
            'pageviews' => $pageviews,
            'featured_media' => $featuredImageId ?: 0,
            'featured_image_urls' => $this->getFeaturedImageUrls($post->ID),
            'featured_image_alt' => $featuredImageId
                ? get_post_meta($featuredImageId, '_wp_attachment_image_alt', true)
                : '',
            'excerpt' => ['rendered' => $excerpt],
            'categories_data' => $this->getCategoriesData($post->ID)
        ];

        // Add language info if Polylang active
        if (function_exists('pll_get_post_language')) {
            $data['lang'] = pll_get_post_language($post->ID, 'slug');
        }

        return $data;
    }

    /**
     * Format final API response
     *
     * @param int|null $cachedAt When the pageviews were fetched, or null when this request fetched them.
     */
    private function formatResponse(array $posts, int $limit, string $period, ?string $lang, ?int $cachedAt): WP_REST_Response
    {
        // Slice to requested limit
        $posts = array_slice($posts, 0, $limit);

        $response = [
            'posts' => $posts,
            'total' => count($posts),
            'period' => $period,
            'cached' => $cachedAt !== null,
            'cached_at' => $cachedAt !== null ? wp_date('c', $cachedAt) : null
        ];

        if ($lang) {
            $response['lang'] = $lang;
        }

        return new WP_REST_Response($response, 200);
    }

    /**
     * Get featured image URLs for all sizes
     */
    private function getFeaturedImageUrls(int $postId): ?array
    {
        if (!has_post_thumbnail($postId)) {
            return null;
        }

        $thumbnailId = get_post_thumbnail_id($postId);
        $imageSizes = get_intermediate_image_sizes();
        $imageUrls = [];

        foreach ($imageSizes as $size) {
            $imageData = wp_get_attachment_image_src($thumbnailId, $size);
            if ($imageData) {
                $imageUrls[$size] = $imageData[0];
            }
        }

        $fullImage = wp_get_attachment_image_src($thumbnailId, 'full');
        if ($fullImage) {
            $imageUrls['full'] = $fullImage[0];
        }

        return $imageUrls;
    }

    /**
     * Get categories data for post
     */
    private function getCategoriesData(int $postId): array
    {
        $categories = wp_get_post_categories($postId, ['fields' => 'all']);

        return array_map(fn($category) => [
            'id' => $category->term_id,
            'name' => $category->name,
            'slug' => $category->slug,
            'link' => wp_make_link_relative(get_category_link($category->term_id))
        ], $categories);
    }
}
