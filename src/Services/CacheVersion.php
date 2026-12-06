<?php
declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Services;

defined('ABSPATH') || exit;

/**
 * Versioned keys for everything the plugin keeps in the object cache, so nothing has to be deleted
 * when the source data changes: a key carries stamps, a change moves a stamp, and the old entry is
 * no longer read (it is left to expire).
 *
 * - The content stamp moves when a post or term changes in a way the output shows: a post saved
 *   (also published on schedule, trashed or restored), deleted, an attachment edited, a term
 *   created, edited or deleted, a category count updated, terms assigned (also a Polylang
 *   language or translation link). Meta-only writes such as the editor's lock do not move it.
 * - The settings stamp moves on "Clear cache" and when an option that shapes the output changes.
 */
final class CacheVersion
{
    /** The object cache group of every entry the plugin stores. */
    public const GROUP = 'spoko_rest_api';

    /** Holds only the content stamp, so "Clear cache" can flush GROUP without touching it. */
    private const CONTENT_GROUP = 'spoko_rest_api_content';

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

        add_action('added_option', [self::class, 'onOptionChange']);
        add_action('updated_option', [self::class, 'onOptionChange']);
        add_action('deleted_option', [self::class, 'onOptionChange']);
    }

    /**
     * Key for $name. With $content (the default) it changes with posts and terms too; without, only
     * with the settings stamp.
     */
    public static function key(string $name, bool $content = true): string
    {
        $stamp = wp_cache_get_last_changed(self::GROUP);
        if ($content) {
            $stamp .= '|' . wp_cache_get_last_changed(self::CONTENT_GROUP);
        }

        return $name . ':' . md5($stamp);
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
        wp_cache_set_last_changed(self::GROUP);
    }

    public static function bumpContent(): void
    {
        wp_cache_set_last_changed(self::CONTENT_GROUP);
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
            wp_cache_set_last_changed(self::GROUP);
        }
    }
}
