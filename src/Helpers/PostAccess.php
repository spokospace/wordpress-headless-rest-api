<?php
declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Helpers;

defined('ABSPATH') || exit;

/**
 * Whether the current visitor may see a post through the plugin's own routes.
 */
final class PostAccess
{
    /**
     * May the post be listed (a menu item, a link): published posts of a public type for everyone,
     * drafts, pending, scheduled and private posts only for users who can read them. A password
     * protects the content, not the link, as in core.
     *
     * @param \WP_Post $post
     */
    public static function canSee(object $post): bool
    {
        return is_post_publicly_viewable($post) || current_user_can('read_post', $post->ID);
    }

    /**
     * May data derived from the content be read (its headings, its tags and categories): as canSee(),
     * and a post with a password only for users who can edit it.
     *
     * @param \WP_Post $post
     */
    public static function canRead(object $post): bool
    {
        if ($post->post_password !== '' && !current_user_can('edit_post', $post->ID)) {
            return false;
        }

        return self::canSee($post);
    }
}
