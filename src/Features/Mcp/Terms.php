<?php

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features\Mcp;

use WP_Error;

final class Terms
{
    private const ALLOWED_TAXONOMIES = ['category', 'post_tag'];

    public static function register(): void
    {
        wp_register_ability('spoko/terms-create', [
            'label'               => __('Create term', 'spoko-enhanced-rest-api'),
            'description'         => __('Create a category or tag.', 'spoko-enhanced-rest-api'),
            'category'            => 'spoko-content',
            'input_schema'        => self::createInputSchema(),
            'output_schema'       => self::idSchema(),
            'permission_callback' => [self::class, 'permission'],
            'execute_callback'    => [self::class, 'create'],
            'meta'                => ['mcp' => ['public' => true], 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false]],
        ]);

        wp_register_ability('spoko/terms-update', [
            'label'               => __('Update term', 'spoko-enhanced-rest-api'),
            'description'         => __('Update name/slug/description/parent of a category or tag.', 'spoko-enhanced-rest-api'),
            'category'            => 'spoko-content',
            'input_schema'        => self::updateInputSchema(),
            'output_schema'       => self::idSchema(),
            'permission_callback' => [self::class, 'permission'],
            'execute_callback'    => [self::class, 'update'],
            'meta'                => ['mcp' => ['public' => true], 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => true]],
        ]);

        wp_register_ability('spoko/terms-delete', [
            'label'               => __('Delete term', 'spoko-enhanced-rest-api'),
            'description'         => __('Delete a category or tag.', 'spoko-enhanced-rest-api'),
            'category'            => 'spoko-content',
            'input_schema'        => self::deleteInputSchema(),
            'output_schema'       => self::idSchema(),
            'permission_callback' => [self::class, 'permission'],
            'execute_callback'    => [self::class, 'delete'],
            'meta'                => ['mcp' => ['public' => true], 'annotations' => ['readonly' => false, 'destructive' => true, 'idempotent' => true]],
        ]);
    }

    public static function permission(array $input): bool|WP_Error
    {
        $tax = (string) ($input['taxonomy'] ?? '');
        if (!in_array($tax, self::ALLOWED_TAXONOMIES, true)) {
            return new WP_Error('invalid_taxonomy', __('Taxonomy not allowed.', 'spoko-enhanced-rest-api'), ['status' => 400]);
        }

        $cap = get_taxonomy($tax)->cap->manage_terms;

        return current_user_can($cap)
            ? true
            : new WP_Error('forbidden', __('You cannot manage this taxonomy.', 'spoko-enhanced-rest-api'), ['status' => 403]);
    }

    public static function create(array $input): array|WP_Error
    {
        $args = [];
        foreach (['slug', 'description'] as $f) {
            if (!empty($input[$f])) {
                $args[$f] = (string) $input[$f];
            }
        }
        if (!empty($input['parent_id'])) {
            $args['parent'] = (int) $input['parent_id'];
        }

        // wp_insert_term()/wp_update_term() unslash name and description.
        $result = wp_insert_term(wp_slash((string) $input['name']), (string) $input['taxonomy'], wp_slash($args));
        if (is_wp_error($result)) {
            return $result;
        }

        return ['id' => (int) $result['term_id']];
    }

    public static function update(array $input): array|WP_Error
    {
        $id  = (int) $input['id'];
        $tax = (string) $input['taxonomy'];

        if (!term_exists($id, $tax)) {
            return new WP_Error('not_found', __('Term does not exist in this taxonomy.', 'spoko-enhanced-rest-api'), ['status' => 404]);
        }

        $args = [];
        foreach (['name', 'slug', 'description'] as $f) {
            if (array_key_exists($f, $input)) {
                $args[$f] = (string) $input[$f];
            }
        }
        if (array_key_exists('parent_id', $input)) {
            $args['parent'] = (int) $input['parent_id'];
        }
        if (empty($args)) {
            return new WP_Error('no_updates', __('No fields provided to update.', 'spoko-enhanced-rest-api'), ['status' => 400]);
        }

        $result = wp_update_term($id, $tax, wp_slash($args));
        if (is_wp_error($result)) {
            return $result;
        }

        return ['id' => (int) $result['term_id']];
    }

    public static function delete(array $input): array|WP_Error
    {
        $id  = (int) $input['id'];
        $tax = (string) $input['taxonomy'];

        if (!term_exists($id, $tax)) {
            return new WP_Error('not_found', __('Term does not exist in this taxonomy.', 'spoko-enhanced-rest-api'), ['status' => 404]);
        }

        $result = wp_delete_term($id, $tax);
        if (is_wp_error($result)) {
            return $result;
        }
        if ($result === false || $result === 0) {
            return new WP_Error('delete_failed', __('Could not delete term.', 'spoko-enhanced-rest-api'));
        }

        return ['id' => $id];
    }

    private static function createInputSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['taxonomy', 'name'],
            'properties' => [
                'taxonomy'    => ['type' => 'string', 'enum' => self::ALLOWED_TAXONOMIES],
                'name'        => ['type' => 'string', 'minLength' => 1],
                'slug'        => ['type' => 'string'],
                'description' => ['type' => 'string'],
                'parent_id'   => ['type' => 'integer', 'minimum' => 0, 'description' => 'Only applies to categories.'],
            ],
        ];
    }

    private static function updateInputSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['taxonomy', 'id'],
            'properties' => [
                'taxonomy'    => ['type' => 'string', 'enum' => self::ALLOWED_TAXONOMIES],
                'id'          => ['type' => 'integer', 'minimum' => 1],
                'name'        => ['type' => 'string', 'minLength' => 1],
                'slug'        => ['type' => 'string'],
                'description' => ['type' => 'string'],
                'parent_id'   => ['type' => 'integer', 'minimum' => 0],
            ],
        ];
    }

    private static function deleteInputSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['taxonomy', 'id'],
            'properties' => [
                'taxonomy' => ['type' => 'string', 'enum' => self::ALLOWED_TAXONOMIES],
                'id'       => ['type' => 'integer', 'minimum' => 1],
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
