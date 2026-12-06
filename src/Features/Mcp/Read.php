<?php

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features\Mcp;

use WP_Error;
use WP_Query;

final class Read
{
    public static function register(): void
    {
        wp_register_ability('spoko/posts-get', [
            'label'               => __('Get post', 'spoko-headless-rest-api'),
            'description'         => __('Fetch a single post with title, content, excerpt, taxonomies, featured image, and Rank Math SEO fields — everything needed to recommend excerpt or SEO copy.', 'spoko-headless-rest-api'),
            'category'            => 'spoko-content',
            'input_schema'        => self::idSchema(),
            'output_schema'       => self::postOutputSchema(),
            'permission_callback' => [self::class, 'canRead'],
            'execute_callback'    => [self::class, 'getPost'],
            'meta'                => ['mcp' => ['public' => true], 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        wp_register_ability('spoko/pages-get', [
            'label'               => __('Get page', 'spoko-headless-rest-api'),
            'description'         => __('Fetch a single page with title, content, excerpt, parent, featured image, and Rank Math SEO fields.', 'spoko-headless-rest-api'),
            'category'            => 'spoko-content',
            'input_schema'        => self::idSchema(),
            'output_schema'       => self::pageOutputSchema(),
            'permission_callback' => [self::class, 'canRead'],
            'execute_callback'    => [self::class, 'getPage'],
            'meta'                => ['mcp' => ['public' => true], 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        wp_register_ability('spoko/posts-list', [
            'label'               => __('List posts', 'spoko-headless-rest-api'),
            'description'         => __('Paginated listing of posts with optional search/status/category/tag filters. Returns id, title, excerpt, status, and modified date for browsing.', 'spoko-headless-rest-api'),
            'category'            => 'spoko-content',
            'input_schema'        => self::listInputSchema(),
            'output_schema'       => self::listOutputSchema(),
            'permission_callback' => static fn () => current_user_can('edit_posts')
                ? true
                : new WP_Error('forbidden', __('You cannot list posts.', 'spoko-headless-rest-api'), ['status' => 403]),
            'execute_callback'    => [self::class, 'listPosts'],
            'meta'                => ['mcp' => ['public' => true], 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);
    }

    public static function canRead(array $input): bool|WP_Error
    {
        $id = (int) ($input['id'] ?? 0);
        if (!get_post($id)) {
            return new WP_Error('not_found', __('Post does not exist.', 'spoko-headless-rest-api'), ['status' => 404]);
        }

        return current_user_can('read_post', $id)
            ? true
            : new WP_Error('forbidden', __('You cannot read this post.', 'spoko-headless-rest-api'), ['status' => 403]);
    }

    public static function getPost(array $input): array|WP_Error
    {
        $id   = (int) $input['id'];
        $post = get_post($id);
        if (!$post || $post->post_type !== 'post') {
            return new WP_Error('not_a_post', __('Target is not a post.', 'spoko-headless-rest-api'), ['status' => 404]);
        }

        return [
            'id'                => $post->ID,
            'title'             => $post->post_title,
            'content'           => $post->post_content,
            'excerpt'           => $post->post_excerpt,
            'slug'              => $post->post_name,
            'status'            => $post->post_status,
            'date'              => $post->post_date_gmt,
            'modified'          => $post->post_modified_gmt,
            'author_id'         => (int) $post->post_author,
            'category_ids'      => wp_get_post_categories($id, ['fields' => 'ids']),
            'tag_ids'           => wp_get_post_tags($id, ['fields' => 'ids']),
            'featured_image_id' => (int) get_post_thumbnail_id($id) ?: null,
            'seo'               => SeoMeta::read($id),
        ];
    }

    public static function getPage(array $input): array|WP_Error
    {
        $id   = (int) $input['id'];
        $post = get_post($id);
        if (!$post || $post->post_type !== 'page') {
            return new WP_Error('not_a_page', __('Target is not a page.', 'spoko-headless-rest-api'), ['status' => 404]);
        }

        return [
            'id'                => $post->ID,
            'title'             => $post->post_title,
            'content'           => $post->post_content,
            'excerpt'           => $post->post_excerpt,
            'slug'              => $post->post_name,
            'status'            => $post->post_status,
            'date'              => $post->post_date_gmt,
            'modified'          => $post->post_modified_gmt,
            'author_id'         => (int) $post->post_author,
            'parent_id'         => (int) $post->post_parent,
            'featured_image_id' => (int) get_post_thumbnail_id($id) ?: null,
            'seo'               => SeoMeta::read($id),
        ];
    }

    public static function listPosts(array $input): array
    {
        $perPage = max(1, min(100, (int) ($input['per_page'] ?? 20)));
        $page    = max(1, (int) ($input['page'] ?? 1));

        $allowedStatuses = ['publish'];
        if (current_user_can('edit_others_posts')) {
            $allowedStatuses = array_merge($allowedStatuses, ['draft', 'pending', 'future']);
        }
        if (current_user_can('read_private_posts')) {
            $allowedStatuses[] = 'private';
        }
        $requested = $input['status'] ?? $allowedStatuses;
        $statuses  = array_values(array_intersect($requested, $allowedStatuses));
        if (empty($statuses)) {
            $statuses = ['publish'];
        }

        $args = [
            'post_type'      => 'post',
            'post_status'    => $statuses,
            'posts_per_page' => $perPage,
            'paged'          => $page,
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'no_found_rows'  => false,
            'perm'           => 'readable',
        ];
        if (array_diff($statuses, ['publish']) && !current_user_can('edit_others_posts')) {
            $args['author'] = get_current_user_id();
        }
        if (!empty($input['search'])) {
            $args['s'] = (string) $input['search'];
        }
        if (!empty($input['category_id'])) {
            $args['cat'] = (int) $input['category_id'];
        }
        if (!empty($input['tag_id'])) {
            $args['tag_id'] = (int) $input['tag_id'];
        }

        $query = new WP_Query($args);
        $items = [];
        foreach ($query->posts as $post) {
            if (!current_user_can('read_post', $post->ID)) {
                continue;
            }
            $items[] = [
                'id'       => $post->ID,
                'title'    => $post->post_title,
                'excerpt'  => $post->post_excerpt,
                'status'   => $post->post_status,
                'modified' => $post->post_modified_gmt,
            ];
        }

        return [
            'items'       => $items,
            'page'        => $page,
            'per_page'    => $perPage,
            'total'       => (int) $query->found_posts,
            'total_pages' => (int) $query->max_num_pages,
        ];
    }

    private static function idSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['id'],
            'properties' => [
                'id' => ['type' => 'integer', 'minimum' => 1],
            ],
        ];
    }

    private static function listInputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'search'      => ['type' => 'string'],
                'status'      => [
                    'type'  => 'array',
                    'items' => ['type' => 'string', 'enum' => ['publish', 'draft', 'pending', 'private', 'future']],
                ],
                'category_id' => ['type' => 'integer', 'minimum' => 1],
                'tag_id'      => ['type' => 'integer', 'minimum' => 1],
                'per_page'    => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
                'page'        => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
            ],
        ];
    }

    private static function postOutputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'                => ['type' => 'integer'],
                'title'             => ['type' => 'string'],
                'content'           => ['type' => 'string'],
                'excerpt'           => ['type' => 'string'],
                'slug'              => ['type' => 'string'],
                'status'            => ['type' => 'string'],
                'date'              => ['type' => 'string'],
                'modified'          => ['type' => 'string'],
                'author_id'         => ['type' => 'integer'],
                'category_ids'      => ['type' => 'array', 'items' => ['type' => 'integer']],
                'tag_ids'           => ['type' => 'array', 'items' => ['type' => 'integer']],
                'featured_image_id' => ['type' => ['integer', 'null']],
                'seo'               => ['type' => 'object'],
            ],
        ];
    }

    private static function pageOutputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'                => ['type' => 'integer'],
                'title'             => ['type' => 'string'],
                'content'           => ['type' => 'string'],
                'excerpt'           => ['type' => 'string'],
                'slug'              => ['type' => 'string'],
                'status'            => ['type' => 'string'],
                'date'              => ['type' => 'string'],
                'modified'          => ['type' => 'string'],
                'author_id'         => ['type' => 'integer'],
                'parent_id'         => ['type' => 'integer'],
                'featured_image_id' => ['type' => ['integer', 'null']],
                'seo'               => ['type' => 'object'],
            ],
        ];
    }

    private static function listOutputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'items' => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'id'       => ['type' => 'integer'],
                            'title'    => ['type' => 'string'],
                            'excerpt'  => ['type' => 'string'],
                            'status'   => ['type' => 'string'],
                            'modified' => ['type' => 'string'],
                        ],
                    ],
                ],
                'page'        => ['type' => 'integer'],
                'per_page'    => ['type' => 'integer'],
                'total'       => ['type' => 'integer'],
                'total_pages' => ['type' => 'integer'],
            ],
        ];
    }
}
