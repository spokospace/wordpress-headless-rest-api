<?php
/**
 * Runs when the plugin is deleted from the Plugins screen: removes its settings.
 *
 * Content stays: the term meta `featured_image` and `term_order` and the `_formatted_headline`
 * post and term meta belong to the site's posts and categories, not to the plugin's settings.
 */

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

/**
 * Delete the plugin's options on the current site.
 */
function spoko_rest_uninstall_site(): void
{
    $options = [
        'spoko_rest_related_posts_enabled',
        'spoko_rest_toc_enabled',
        'spoko_rest_page_excerpt_enabled',
        'spoko_rest_relative_urls_enabled',
        'spoko_rest_anonymous_comments_enabled',
        'spoko_rest_comment_notifications_enabled',
        'spoko_rest_post_counters_enabled',
        'spoko_rest_menus_enabled',
        'spoko_rest_menus_navbar',
        // The per-language navbar options of 1.x.
        'spoko_rest_menus_navbar_pl',
        'spoko_rest_menus_navbar_en',
        'spoko_rest_headless_mode_enabled',
        'spoko_rest_headless_client_url',
        'spoko_rest_ga4_popular_enabled',
        'spoko_rest_ga4_property_id',
        'spoko_rest_ga4_cache_hours',
        'spoko_rest_ga4_credentials',
        'spoko_rest_headlines_posts_enabled',
        'spoko_rest_headlines_pages_enabled',
        'spoko_rest_headlines_categories_enabled',
        'spoko_rest_headlines_post_tags_enabled',
        'spoko_rest_cache_last_clear',
        'spoko_rest_schema_version',
        'spoko_rest_mcp_abilities_enabled',
        'spoko_rest_term_order_column',
        // Set by the category image sync; also the plugin's own.
        'spoko_category_images_synced',
    ];

    foreach ($options as $option) {
        delete_option($option);
    }

    // The latest GitHub release, cached by updater.php (GitHub build only): Updater::CACHE_KEY.
    delete_transient('spoko_rest_github_release');

    // Deletes the GA4 pageviews (transients). A persistent object cache also keeps the plugin's entries,
    // among them the GA4 access token: flushed where the backend can flush a group, otherwise left to
    // expire (the token within an hour).
    Spoko\EnhancedRestAPI\Services\CacheVersion::purge();
}

require_once __DIR__ . '/src/Services/CacheVersion.php';

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $spoko_rest_site_id) {
        switch_to_blog((int) $spoko_rest_site_id);
        spoko_rest_uninstall_site();
        restore_current_blog();
    }
} else {
    spoko_rest_uninstall_site();
}
