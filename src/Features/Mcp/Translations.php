<?php

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features\Mcp;

use WP_Error;

final class Translations
{
    public static function register(): void
    {
        wp_register_ability('spoko/translations-link', [
            'label'               => __('Link Polylang translations', 'spoko-headless-rest-api'),
            'description'         => __('Add posts to a Polylang translation group. Each post is assigned its specified language code and merged into the existing translation group of any input post that is already linked. Existing translations in other languages are preserved.', 'spoko-headless-rest-api'),
            'category'            => 'spoko-content',
            'input_schema'        => [
                'type'       => 'object',
                'required'   => ['translations'],
                'properties' => [
                    'translations' => [
                        'type'                 => 'object',
                        'description'          => 'Map of language code (e.g. "en", "pl") to post ID. At least two entries required. Language codes must be registered in Polylang.',
                        'minProperties'        => 2,
                        'additionalProperties' => ['type' => 'integer', 'minimum' => 1],
                    ],
                ],
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'translations' => ['type' => 'object'],
                ],
            ],
            'permission_callback' => static function ($input) {
                if (!current_user_can('edit_posts')) {
                    return new WP_Error('forbidden', __('You cannot edit posts.', 'spoko-headless-rest-api'), ['status' => 403]);
                }
                foreach (($input['translations'] ?? []) as $postId) {
                    if (!current_user_can('edit_post', (int) $postId)) {
                        return new WP_Error(
                            'forbidden',
                            sprintf(__('You cannot edit post %d.', 'spoko-headless-rest-api'), (int) $postId),
                            ['status' => 403]
                        );
                    }
                }

                return true;
            },
            'execute_callback'    => [self::class, 'link'],
            'meta'                => ['mcp' => ['public' => true], 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => true]],
        ]);

        wp_register_ability('spoko/translations-unlink', [
            'label'               => __('Unlink Polylang translation', 'spoko-headless-rest-api'),
            'description'         => __('Remove a post from its translation group while keeping its language assignment.', 'spoko-headless-rest-api'),
            'category'            => 'spoko-content',
            'input_schema'        => [
                'type'       => 'object',
                'required'   => ['id'],
                'properties' => [
                    'id' => ['type' => 'integer', 'minimum' => 1],
                ],
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'id' => ['type' => 'integer'],
                ],
            ],
            'permission_callback' => static fn ($input) => current_user_can('edit_post', (int) ($input['id'] ?? 0))
                ? true
                : new WP_Error('forbidden', __('You cannot edit this post.', 'spoko-headless-rest-api'), ['status' => 403]),
            'execute_callback'    => [self::class, 'unlink'],
            'meta'                => ['mcp' => ['public' => true], 'annotations' => ['readonly' => false, 'destructive' => true, 'idempotent' => true]],
        ]);
    }

    public static function link(array $input): array|WP_Error
    {
        if (
            !function_exists('pll_set_post_language')
            || !function_exists('pll_save_post_translations')
            || !function_exists('pll_languages_list')
            || !function_exists('pll_get_post_translations')
        ) {
            return new WP_Error('no_polylang', __('Polylang is not active.', 'spoko-headless-rest-api'));
        }

        $inputMap = [];
        foreach (($input['translations'] ?? []) as $lang => $postId) {
            $inputMap[(string) $lang] = (int) $postId;
        }

        if (count(array_unique($inputMap)) !== count($inputMap)) {
            return new WP_Error(
                'duplicate_post_ids',
                __('The same post ID cannot be linked to more than one language.', 'spoko-headless-rest-api'),
                ['status' => 400, 'input' => $inputMap]
            );
        }

        $registeredLanguages = pll_languages_list();
        foreach (array_keys($inputMap) as $lang) {
            if (!in_array($lang, $registeredLanguages, true)) {
                return new WP_Error(
                    'unknown_language',
                    sprintf(__('Language "%s" is not registered in Polylang.', 'spoko-headless-rest-api'), $lang),
                    ['status' => 400, 'registered' => $registeredLanguages]
                );
            }
        }

        $distinctGroups = [];
        foreach ($inputMap as $postId) {
            $existing = pll_get_post_translations($postId);
            // Polylang reports an ungrouped post that has a language as [lang => itself];
            // that is not a group, and fingerprinting it would 409 every ordinary pairing.
            if (count($existing) <= 1) {
                continue;
            }
            ksort($existing);
            $fingerprint = wp_json_encode($existing);
            if ($fingerprint !== false) {
                $distinctGroups[$fingerprint] = $existing;
            }
        }
        if (count($distinctGroups) > 1) {
            return new WP_Error(
                'multiple_translation_groups',
                __('Input posts belong to more than one existing translation group. Unlink one side first to avoid silently fusing the groups.', 'spoko-headless-rest-api'),
                ['status' => 409, 'groups' => array_values($distinctGroups)]
            );
        }

        $merged = $distinctGroups ? array_map('intval', reset($distinctGroups)) : [];
        foreach ($inputMap as $lang => $postId) {
            if (isset($merged[$lang]) && $merged[$lang] !== $postId) {
                return new WP_Error(
                    'language_slot_taken',
                    sprintf(
                        __('Language "%1$s" is already linked to post %2$d in the existing translation group. Unlink it first or omit it from this request.', 'spoko-headless-rest-api'),
                        $lang,
                        $merged[$lang]
                    ),
                    ['status' => 409, 'existing' => $merged, 'incoming' => $inputMap]
                );
            }
            $existingLang = array_search($postId, $merged, true);
            if ($existingLang !== false && $existingLang !== $lang) {
                return new WP_Error(
                    'post_already_linked',
                    sprintf(
                        __('Post %1$d is already linked to language "%2$s" in the existing translation group; relinking to "%3$s" would duplicate it. Unlink the post first.', 'spoko-headless-rest-api'),
                        $postId,
                        (string) $existingLang,
                        $lang
                    ),
                    ['status' => 409, 'existing' => $merged, 'incoming' => $inputMap]
                );
            }
        }

        foreach ($inputMap as $lang => $postId) {
            pll_set_post_language($postId, $lang);
            $merged[$lang] = $postId;
        }

        pll_save_post_translations($merged);

        return ['translations' => $merged];
    }

    public static function unlink(array $input): array|WP_Error
    {
        if (!function_exists('PLL') || !function_exists('pll_get_post_language')) {
            return new WP_Error('no_polylang', __('Polylang is not active.', 'spoko-headless-rest-api'));
        }

        $postId = (int) $input['id'];
        $lang   = pll_get_post_language($postId);
        if (!$lang) {
            return new WP_Error('no_language', __('Post has no language assigned.', 'spoko-headless-rest-api'));
        }

        // Not pll_save_post_translations([lang => id]): save_translations() calls
        // delete_translation() on every *other* member, dissolving the rest of the
        // group while leaving this post in it. delete_translation() detaches only this post.
        PLL()->model->post->delete_translation($postId);

        return ['id' => $postId];
    }
}
