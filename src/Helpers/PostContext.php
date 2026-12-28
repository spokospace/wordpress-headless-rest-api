<?php
declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Helpers;

defined('ABSPATH') || exit;

/**
 * The global post while a post's content or excerpt is rendered outside core's own REST controller.
 */
final class PostContext
{
    /**
     * Runs $render with $post as the global post, as core's posts controller does before it applies
     * `the_content` and `the_excerpt`, then puts the earlier global post back. Plugins that restrict
     * content (memberships, paywalls) decide by the global post: without it they let everything through.
     *
     * @template T
     * @param \WP_Post $post
     * @param callable(): T $render
     * @return T
     */
    public static function with(object $post, callable $render): mixed
    {
        $previous = $GLOBALS['post'] ?? null;

        // Core's own global, set as WP_REST_Posts_Controller::prepare_item_for_response() sets it, and restored below.
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        $GLOBALS['post'] = $post;
        setup_postdata($post);

        try {
            return $render();
        } finally {
            // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
            $GLOBALS['post'] = $previous;
            if ($previous instanceof \WP_Post) {
                setup_postdata($previous);
            }
        }
    }
}
