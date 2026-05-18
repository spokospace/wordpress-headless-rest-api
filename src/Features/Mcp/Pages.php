<?php

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features\Mcp;

use WP_Error;

final class Pages
{
    private const PUBLISH_STATUSES = ['publish', 'private', 'future'];

    public static function register(): void
    {
        wp_register_ability('spoko/pages-create', [
            'label'               => __('Create page', 'spoko-enhanced-rest-api'),
            'description'         => __('Create a WordPress page with title, content, status, slug, and optional parent ID.', 'spoko-enhanced-rest-api'),
            'category'            => 'spoko-content',
            'input_schema'        => self::createInputSchema(),
            'output_schema'       => self::idSchema(),
            'permission_callback' => [self::class, 'canCreate'],
            'execute_callback'    => [self::class, 'create'],
            'meta'                => ['annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false]],
        ]);

        wp_register_ability('spoko/pages-update', [
            'label'               => __('Update page', 'spoko-enhanced-rest-api'),
            'description'         => __('Update an existing page by ID. Only provided fields are changed.', 'spoko-enhanced-rest-api'),
            'category'            => 'spoko-content',
            'input_schema'        => self::updateInputSchema(),
            'output_schema'       => self::idSchema(),
            'permission_callback' => [self::class, 'canEdit'],
            'execute_callback'    => [self::class, 'update'],
            'meta'                => ['annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => true]],
        ]);

        wp_register_ability('spoko/pages-delete', [
            'label'               => __('Delete page', 'spoko-enhanced-rest-api'),
            'description'         => __('Move a page to trash, or permanently delete with force=true.', 'spoko-enhanced-rest-api'),
            'category'            => 'spoko-content',
            'input_schema'        => self::deleteInputSchema(),
            'output_schema'       => self::idSchema(),
            'permission_callback' => [self::class, 'canDelete'],
            'execute_callback'    => [self::class, 'delete'],
            'meta'                => ['annotations' => ['readonly' => false, 'destructive' => true, 'idempotent' => true]],
        ]);
    }

    public static function canCreate(array $input): bool|WP_Error
    {
        $status = (string) ($input['status'] ?? 'draft');
        $cap    = in_array($status, self::PUBLISH_STATUSES, true) ? 'publish_pages' : 'edit_pages';

        return current_user_can($cap)
            ? true
            : new WP_Error('forbidden', __('You cannot create pages with this status.', 'spoko-enhanced-rest-api'), ['status' => 403]);
    }

    public static function canEdit(array $input): bool|WP_Error
    {
        $id = (int) ($input['id'] ?? 0);
        if (get_post_type($id) !== 'page') {
            return new WP_Error('not_a_page', __('Target is not a page.', 'spoko-enhanced-rest-api'), ['status' => 404]);
        }
        if (!current_user_can('edit_page', $id)) {
            return new WP_Error('forbidden', __('You cannot edit this page.', 'spoko-enhanced-rest-api'), ['status' => 403]);
        }
        if (array_key_exists('status', $input)
            && in_array((string) $input['status'], self::PUBLISH_STATUSES, true)
            && !current_user_can('publish_pages')
        ) {
            return new WP_Error('forbidden', __('You cannot transition a page to a published state.', 'spoko-enhanced-rest-api'), ['status' => 403]);
        }

        return true;
    }

    public static function canDelete(array $input): bool|WP_Error
    {
        $id = (int) ($input['id'] ?? 0);
        if (get_post_type($id) !== 'page') {
            return new WP_Error('not_a_page', __('Target is not a page.', 'spoko-enhanced-rest-api'), ['status' => 404]);
        }

        return current_user_can('delete_page', $id)
            ? true
            : new WP_Error('forbidden', __('You cannot delete this page.', 'spoko-enhanced-rest-api'), ['status' => 403]);
    }

    public static function create(array $input): array|WP_Error
    {
        $args = [
            'post_type'    => 'page',
            'post_title'   => (string) $input['title'],
            'post_content' => (string) ($input['content'] ?? ''),
            'post_status'  => (string) ($input['status'] ?? 'draft'),
        ];
        foreach (['slug' => 'post_name', 'excerpt' => 'post_excerpt'] as $in => $field) {
            if (array_key_exists($in, $input)) {
                $args[$field] = (string) $input[$in];
            }
        }
        if (!empty($input['parent_id'])) {
            $parentId = (int) $input['parent_id'];
            if ($error = self::validateParent($parentId)) {
                return $error;
            }
            $args['post_parent'] = $parentId;
        }

        $id = wp_insert_post($args, true);
        if (is_wp_error($id)) {
            return $id;
        }

        return ['id' => (int) $id];
    }

    public static function update(array $input): array|WP_Error
    {
        $args = ['ID' => (int) $input['id']];

        $map = [
            'title'   => 'post_title',
            'content' => 'post_content',
            'status'  => 'post_status',
            'slug'    => 'post_name',
            'excerpt' => 'post_excerpt',
        ];
        foreach ($map as $in => $field) {
            if (array_key_exists($in, $input)) {
                $args[$field] = (string) $input[$in];
            }
        }
        if (array_key_exists('parent_id', $input)) {
            $parentId = (int) $input['parent_id'];
            if ($parentId !== 0 && ($error = self::validateParent($parentId))) {
                return $error;
            }
            $args['post_parent'] = $parentId;
        }

        if (count($args) === 1) {
            return new WP_Error('no_updates', __('No fields provided to update.', 'spoko-enhanced-rest-api'), ['status' => 400]);
        }

        $id = wp_update_post($args, true);
        if (is_wp_error($id)) {
            return $id;
        }

        return ['id' => (int) $id];
    }

    public static function delete(array $input): array|WP_Error
    {
        $id    = (int) $input['id'];
        $force = (bool) ($input['force'] ?? false);

        if (!$force && get_post_status($id) === 'trash') {
            return ['id' => $id];
        }

        $result = wp_delete_post($id, $force);
        if (!$result) {
            return new WP_Error('delete_failed', __('Could not delete page.', 'spoko-enhanced-rest-api'));
        }

        return ['id' => $id];
    }

    private static function validateParent(int $parentId): ?WP_Error
    {
        if (get_post_type($parentId) !== 'page') {
            return new WP_Error(
                'invalid_parent',
                sprintf(__('Parent %d is not a page.', 'spoko-enhanced-rest-api'), $parentId),
                ['status' => 400]
            );
        }

        return null;
    }

    private static function createInputSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['title'],
            'properties' => [
                'title'     => ['type' => 'string', 'minLength' => 1],
                'content'   => ['type' => 'string'],
                'excerpt'   => ['type' => 'string'],
                'status'    => ['type' => 'string', 'enum' => ['draft', 'publish', 'pending', 'private', 'future']],
                'slug'      => ['type' => 'string'],
                'parent_id' => ['type' => 'integer', 'minimum' => 0],
            ],
        ];
    }

    private static function updateInputSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['id'],
            'properties' => [
                'id'        => ['type' => 'integer', 'minimum' => 1],
                'title'     => ['type' => 'string', 'minLength' => 1],
                'content'   => ['type' => 'string'],
                'excerpt'   => ['type' => 'string'],
                'status'    => ['type' => 'string', 'enum' => ['draft', 'publish', 'pending', 'private', 'future']],
                'slug'      => ['type' => 'string'],
                'parent_id' => ['type' => 'integer', 'minimum' => 0],
            ],
        ];
    }

    private static function deleteInputSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['id'],
            'properties' => [
                'id'    => ['type' => 'integer', 'minimum' => 1],
                'force' => ['type' => 'boolean'],
            ],
        ];
    }

    private static function idSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
            ],
        ];
    }
}
