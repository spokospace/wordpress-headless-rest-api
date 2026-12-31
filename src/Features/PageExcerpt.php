<?php
declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features;

defined('ABSPATH') || exit;

use Spoko\EnhancedRestAPI\Core\Plugin;

class PageExcerpt
{

    /**
     * Register admin features (called from admin_init)
     */
    public function registerAdmin(): void
    {
        // Check if feature is enabled
        if (!get_option('spoko_rest_page_excerpt_enabled', true)) {
            return;
        }

        // Add excerpt support for pages
        add_post_type_support('page', 'excerpt');

        // Add column to pages list
        add_filter('manage_pages_columns', [$this, 'addExcerptColumn']);
        add_filter('manage_edit-page_columns', [$this, 'addExcerptColumn']);
        add_action('manage_pages_custom_column', [$this, 'renderExcerptColumn'], 10, 2);

        // Add excerpt field to quick edit
        add_action('quick_edit_custom_box', [$this, 'addQuickEditField'], 10, 2);

        // Save quick edit data, before core's handler, which keeps the stored excerpt
        add_action('wp_ajax_inline-save', [$this, 'saveQuickEdit'], 1);

        // Fill the quick edit excerpt field from the row
        add_action('admin_enqueue_scripts', [$this, 'enqueueQuickEditScript']);
    }

    public function enqueueQuickEditScript(): void
    {
        $screen = get_current_screen();
        if (!$screen || $screen->id !== 'edit-page') {
            return;
        }

        wp_enqueue_script(
            'spoko-page-excerpt-quick-edit',
            Plugin::assetUrl('js/page-excerpt-quick-edit.js'),
            ['jquery', 'inline-edit-post'],
            Plugin::VERSION,
            true
        );
    }

    public function addExcerptColumn($columns): array
    {
        $columns['excerpt'] = esc_html__('Excerpt', 'spoko-headless-rest-api');
        return $columns;
    }

    public function renderExcerptColumn($column_name, $post_id): void
    {
        if ($column_name !== 'excerpt') {
            return;
        }

        $excerpt = get_post_field('post_excerpt', $post_id);
        echo '<div class="excerpt" id="excerpt-' . (int) $post_id . '" data-excerpt="' . esc_attr($excerpt) . '">';
        echo esc_html(wp_trim_words($excerpt, 10));
        echo '</div>';
    }

    public function addQuickEditField($column_name, $post_type): void
    {
        if ($column_name !== 'excerpt' || $post_type !== 'page') {
            return;
        }
        ?>
        <fieldset class="inline-edit-col-right">
            <div class="inline-edit-col">
                <label>
                    <span class="title"><?php esc_html_e('Excerpt', 'spoko-headless-rest-api'); ?></span>
                    <span class="input-text-wrap">
                        <textarea name="excerpt" cols="22" rows="2" class="excerpt ptitle"></textarea>
                    </span>
                </label>
            </div>
        </fieldset>
        <?php
    }

    public function saveQuickEdit(): void
    {
        if (!isset($_POST['post_ID'])) {
            return;
        }

        check_ajax_referer('inlineeditnonce', '_inline_edit');

        $post_id = absint(wp_unslash($_POST['post_ID']));

        if (!$post_id) {
            return;
        }

        // Security checks
        if (!current_user_can('edit_page', $post_id)) {
            wp_die(-1);
        }

        if (isset($_POST['excerpt'])) {
            remove_action('wp_ajax_inline-save', [$this, 'saveQuickEdit'], 1);
            
            wp_update_post([
                'ID' => $post_id,
                // wp_update_post() unslashes, so the sanitized value is slashed again.
                'post_excerpt' => wp_slash(sanitize_textarea_field(wp_unslash($_POST['excerpt'])))
            ]);

            add_action('wp_ajax_inline-save', [$this, 'saveQuickEdit'], 1);
        }
    }
}