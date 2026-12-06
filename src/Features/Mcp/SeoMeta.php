<?php

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features\Mcp;

use WP_Error;

final class SeoMeta
{
    private const META_KEYS = [
        'title'          => 'rank_math_title',
        'description'    => 'rank_math_description',
        'focus_keyword'  => 'rank_math_focus_keyword',
        'canonical_url'  => 'rank_math_canonical_url',
        'robots'         => 'rank_math_robots',
        'og_title'       => 'rank_math_facebook_title',
        'og_description' => 'rank_math_facebook_description',
        'og_image_id'    => 'rank_math_facebook_image_id',
    ];

    private const ROBOTS_VALUES = ['index', 'noindex', 'nofollow', 'noarchive', 'nosnippet', 'noimageindex'];

    public static function isActive(): bool
    {
        return defined('RANK_MATH_VERSION') || class_exists('RankMath\\Helper');
    }

    public static function focusKeyword(int $postId): string
    {
        return (string) get_post_meta($postId, self::META_KEYS['focus_keyword'], true);
    }

    public static function read(int $postId): array
    {
        $out = [];
        foreach (self::META_KEYS as $apiKey => $metaKey) {
            $value = get_post_meta($postId, $metaKey, true);
            $out[$apiKey] = match ($apiKey) {
                'og_image_id' => $value === '' ? null : (int) $value,
                'robots'      => is_array($value) ? array_values($value) : [],
                default       => (string) $value,
            };
        }

        return $out;
    }

    public static function validate(array $seo): ?WP_Error
    {
        if (!self::isActive()) {
            return new WP_Error(
                'rank_math_inactive',
                __('Rank Math is not active; SEO fields cannot be written.', 'spoko-headless-rest-api'),
                ['status' => 400]
            );
        }

        foreach ($seo as $apiKey => $value) {
            if (!isset(self::META_KEYS[$apiKey])) {
                continue;
            }

            if ($apiKey === 'og_image_id' && $value !== null) {
                $id = (int) $value;
                if (get_post_type($id) !== 'attachment') {
                    return new WP_Error(
                        'invalid_og_image',
                        sprintf(__('OG image attachment %d does not exist.', 'spoko-headless-rest-api'), $id),
                        ['status' => 400]
                    );
                }
            }

            if ($apiKey === 'robots') {
                $list = array_values(array_unique(array_filter(array_map('strval', (array) $value))));
                foreach ($list as $directive) {
                    if (!in_array($directive, self::ROBOTS_VALUES, true)) {
                        return new WP_Error(
                            'invalid_robots_directive',
                            sprintf(__('Robots directive "%s" is not supported.', 'spoko-headless-rest-api'), $directive),
                            ['status' => 400, 'allowed' => self::ROBOTS_VALUES]
                        );
                    }
                }
            }
        }

        return null;
    }

    public static function write(int $postId, array $seo): void
    {
        foreach ($seo as $apiKey => $value) {
            if (!isset(self::META_KEYS[$apiKey])) {
                continue;
            }
            $metaKey = self::META_KEYS[$apiKey];

            if ($apiKey === 'og_image_id') {
                if ($value === null) {
                    delete_post_meta($postId, $metaKey);
                } else {
                    update_post_meta($postId, $metaKey, (int) $value);
                }
                continue;
            }

            if ($apiKey === 'robots') {
                $list = array_values(array_unique(array_filter(array_map('strval', (array) $value))));
                update_post_meta($postId, $metaKey, $list);
                continue;
            }

            // update_post_meta() unslashes the value.
            update_post_meta($postId, $metaKey, wp_slash((string) $value));
        }
    }

    public static function inputSchema(): array
    {
        return [
            'type'        => 'object',
            'description' => 'Rank Math SEO fields. Only keys included are written; omitted keys are unchanged. Use og_image_id=null to clear the OG image.',
            'properties'  => [
                'title'          => ['type' => 'string', 'description' => 'Meta title (overrides post title in search/social).'],
                'description'    => ['type' => 'string', 'description' => 'Meta description (search snippet).'],
                'focus_keyword'  => ['type' => 'string', 'description' => 'Focus keyword; multiple values comma-separated.'],
                'canonical_url'  => ['type' => 'string', 'description' => 'Canonical URL on the Astro frontend (polo.blue/...).'],
                'robots'         => [
                    'type'  => 'array',
                    'items' => ['type' => 'string', 'enum' => self::ROBOTS_VALUES],
                ],
                'og_title'       => ['type' => 'string'],
                'og_description' => ['type' => 'string'],
                'og_image_id'    => ['type' => ['integer', 'null'], 'minimum' => 1],
            ],
            'additionalProperties' => false,
        ];
    }
}
