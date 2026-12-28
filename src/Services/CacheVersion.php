<?php
declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Services;

defined('ABSPATH') || exit;

/**
 * Versioned keys for everything the plugin keeps in the object cache, so nothing has to be deleted
 * when the source data changes: a key carries stamps, a change moves a stamp, and the old entry is
 * no longer read (it is left to expire).
 *
 * - The content stamp moves on save_post (not revisions or autosaves), on CONTENT_ACTIONS and on
 *   writes of CONTENT_META_KEYS; other meta writes, such as the editor's lock, do not move it.
 * - The settings stamp moves on "Clear cache" and when an option that shapes the output changes. The
 *   GA4 pageviews, kept as transients, are deleted then.
 */
final class CacheVersion
{
    /** The object cache group of every entry the plugin stores. */
    public const GROUP = 'spoko_rest_api';

    /** GA4 pageviews (GA4PopularPosts), one transient per period: this prefix and the period. */
    public const PAGEVIEWS_TRANSIENT = 'spoko_rest_ga4_pageviews_';
    public const PAGEVIEWS_PERIODS = ['7d', '14d', '30d', '90d'];

    /** Holds only the content stamp, so "Clear cache" can flush GROUP without touching it. */
    private const CONTENT_GROUP = 'spoko_rest_api_content';

    private const STAMP_KEY = 'stamp';

    /**
     * Explicit lifetime, longer than any entry's: some backends expire entries stored without one
     * (LiteSpeed: 6 minutes), and every key changes with the stamp.
     */
    private const STAMP_TTL = WEEK_IN_SECONDS;

    /** Post meta that the cached output shows: the featured image, its alt text and its sizes. */
    private const CONTENT_META_KEYS = ['_thumbnail_id', '_wp_attachment_image_alt', '_wp_attachment_metadata'];

    /** Core and Polylang options that change links or languages in the cached output. */
    private const WATCHED_OPTIONS = [
        'home',
        'permalink_structure',
        'category_base',
        'tag_base',
        'show_on_front',
        'page_on_front',
        'page_for_posts',
        'polylang',
    ];

    /** The plugin's own bookkeeping options: they change no output. */
    private const INTERNAL_OPTIONS = [
        'spoko_rest_cache_last_clear',
        'spoko_rest_schema_version',
        'spoko_rest_term_order_column',
    ];

    /** Core actions after which a post or term looks different in the output. */
    private const CONTENT_ACTIONS = [
        'deleted_post',
        'add_attachment',
        'edit_attachment',
        'delete_attachment',
        'created_term',
        'edited_term',
        'delete_term',
        'edited_term_taxonomy',
        'set_object_terms',
    ];

    public static function register(): void
    {
        // Late, after Polylang has saved the translation group on save_post.
        add_action('save_post', [self::class, 'onPostSave'], 99);
        foreach (self::CONTENT_ACTIONS as $action) {
            add_action($action, [self::class, 'bumpContent'], 99, 0);
        }
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $action) {
            add_action($action, [self::class, 'onPostMetaChange'], 99, 3);
        }

        add_action('added_option', [self::class, 'onOptionChange']);
        add_action('updated_option', [self::class, 'onOptionChange']);
        add_action('deleted_option', [self::class, 'onOptionChange']);
    }

    /**
     * Key for $name, which changes with the settings, posts and terms.
     */
    public static function key(string $name): string
    {
        return $name . ':' . md5(self::stamp(self::GROUP) . '|' . self::stamp(self::CONTENT_GROUP));
    }

    /**
     * Make every entry stale (the "Clear cache" button, uninstall). Backends that can flush one
     * group also free the memory at once.
     */
    public static function purge(): void
    {
        if (wp_cache_supports('flush_group')) {
            wp_cache_flush_group(self::GROUP);
        }
        self::bumpSettings();
    }

    private static function bumpSettings(): void
    {
        self::bump(self::GROUP);
        foreach (self::PAGEVIEWS_PERIODS as $period) {
            delete_transient(self::PAGEVIEWS_TRANSIENT . $period);
        }
    }

    /**
     * A post or term changed. Moved at once, not deferred to shutdown: a long process (an import,
     * WP-CLI) would hide its changes until it ends, and one cache write per change is cheap.
     */
    public static function bumpContent(): void
    {
        self::bump(self::CONTENT_GROUP);
    }

    public static function onPostMetaChange($metaIds, $objectId, string $metaKey): void
    {
        if (in_array($metaKey, self::CONTENT_META_KEYS, true)) {
            self::bumpContent();
        }
    }

    public static function onPostSave(int $postId): void
    {
        if (wp_is_post_revision($postId) || wp_is_post_autosave($postId)) {
            return;
        }
        self::bumpContent();
    }

    public static function onOptionChange(string $option): void
    {
        $shapesOutput = str_starts_with($option, 'spoko_rest_')
            ? !in_array($option, self::INTERNAL_OPTIONS, true)
            : in_array($option, self::WATCHED_OPTIONS, true);

        if ($shapesOutput) {
            self::bumpSettings();
        }
    }

    private static function stamp(string $group): string
    {
        $stamp = wp_cache_get(self::STAMP_KEY, $group);
        if (!is_string($stamp)) {
            // add(), not set(): requests that miss at the same time agree on one stamp.
            wp_cache_add(self::STAMP_KEY, microtime(), $group, self::STAMP_TTL);
            $stamp = (string) wp_cache_get(self::STAMP_KEY, $group);
        }

        return $stamp;
    }

    private static function bump(string $group): void
    {
        wp_cache_set(self::STAMP_KEY, microtime(), $group, self::STAMP_TTL);
    }
}
