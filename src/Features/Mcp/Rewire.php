<?php

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features\Mcp;

use WP_Error;

final class Rewire
{
    private const ALLOWED_POST_TYPES = ['post', 'page'];

    public static function register(): void
    {
        wp_register_ability('spoko/attachments-rewire', [
            'label'               => __('Rewire attachments to post language', 'spoko-enhanced-rest-api'),
            'description'         => __('Backfill an existing post or page so featured image and Gutenberg image/gallery/cover/media-text/video/audio/file block attachment IDs match the post\'s Polylang language. Untagged attachments are assigned the post\'s language in place; cross-language attachments are swapped for the matching language translation (created on demand, sharing the underlying file). Use this on posts that were created before posts-translate existed.', 'spoko-enhanced-rest-api'),
            'category'            => 'spoko-content',
            'input_schema'        => self::inputSchema(),
            'output_schema'       => self::outputSchema(),
            'permission_callback' => [self::class, 'canRewire'],
            'execute_callback'    => [self::class, 'execute'],
            'meta'                => ['mcp' => ['public' => true], 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => true]],
        ]);
    }

    public static function canRewire(array $input): bool|WP_Error
    {
        $id = (int) ($input['post_id'] ?? 0);
        if (!in_array(get_post_type($id), self::ALLOWED_POST_TYPES, true)) {
            return new WP_Error('not_supported', __('Target must be a post or page.', 'spoko-enhanced-rest-api'), ['status' => 404]);
        }
        if (!current_user_can('edit_post', $id)) {
            return new WP_Error('forbidden', __('You cannot edit this post.', 'spoko-enhanced-rest-api'), ['status' => 403]);
        }

        return true;
    }

    public static function execute(array $input): array|WP_Error
    {
        if (!function_exists('pll_get_post_language')) {
            return new WP_Error('no_polylang', __('Polylang is not active.', 'spoko-enhanced-rest-api'));
        }

        $postId = (int) $input['post_id'];
        $post   = get_post($postId);
        if (!$post) {
            return new WP_Error('not_found', __('Post does not exist.', 'spoko-enhanced-rest-api'), ['status' => 404]);
        }

        $postLang = (string) pll_get_post_language($postId);
        if ($postLang === '') {
            return new WP_Error('no_language', __('Post has no Polylang language assigned.', 'spoko-enhanced-rest-api'), ['status' => 400]);
        }

        if (!MediaTranslator::isMediaTranslated()) {
            return [
                'post_updated'    => false,
                'featured_rewire' => null,
                'content_rewires' => [],
                'note'            => 'Polylang media translations are disabled; nothing to rewire.',
            ];
        }

        $featuredRewire = null;
        $oldThumb       = (int) get_post_thumbnail_id($postId);
        if ($oldThumb > 0) {
            $newThumb = MediaTranslator::rewireForLanguage($oldThumb, $postLang);
            if ($newThumb !== $oldThumb) {
                set_post_thumbnail($postId, $newThumb);
                $featuredRewire = ['old_id' => $oldThumb, 'new_id' => $newThumb];
            }
        }

        $contentResult = MediaTranslator::rewireContentForLanguage($post->post_content, $postLang);
        $contentRewires = [];
        foreach ($contentResult['rewires'] as $oldId => $newId) {
            if ((int) $oldId !== (int) $newId) {
                $contentRewires[] = ['old_id' => (int) $oldId, 'new_id' => (int) $newId];
            }
        }

        $postUpdated = false;
        if ($contentResult['content'] !== $post->post_content) {
            $update = wp_update_post(wp_slash([
                'ID'           => $postId,
                'post_content' => $contentResult['content'],
            ]), true);
            if (is_wp_error($update)) {
                return $update;
            }
            $postUpdated = true;
        }

        return [
            'post_updated'    => $postUpdated,
            'featured_rewire' => $featuredRewire,
            'content_rewires' => $contentRewires,
        ];
    }

    private static function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['post_id'],
            'properties' => [
                'post_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Post or page ID to rewire.'],
            ],
        ];
    }

    private static function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'post_updated'    => ['type' => 'boolean', 'description' => 'True if post_content was rewritten.'],
                'featured_rewire' => [
                    'type'       => ['object', 'null'],
                    'properties' => [
                        'old_id' => ['type' => 'integer'],
                        'new_id' => ['type' => 'integer'],
                    ],
                ],
                'content_rewires' => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'old_id' => ['type' => 'integer'],
                            'new_id' => ['type' => 'integer'],
                        ],
                    ],
                ],
                'note' => ['type' => 'string', 'description' => 'Present only when no rewire was possible (e.g. media translations disabled).'],
            ],
        ];
    }
}
