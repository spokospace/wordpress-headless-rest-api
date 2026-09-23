<?php

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features\Mcp;

use WP_Error;

final class Translate
{
    public static function register(): void
    {
        wp_register_ability('spoko/posts-translate', [
            'label'               => __('Translate post', 'spoko-enhanced-rest-api'),
            'description'         => __('Copy a post into a new language, link the pair via Polylang, and auto-translate referenced media (featured image + Gutenberg image/gallery/cover/media-text/video/audio/file blocks) so the new post does not reference foreign-language attachments. Title, content, excerpt and slug are copied; categories and tags are swapped for their target-language translations (untranslated ones are reported, not assigned). Rank Math SEO is language-specific and is not copied — pass overrides.seo.', 'spoko-enhanced-rest-api'),
            'category'            => 'spoko-content',
            'input_schema'        => self::inputSchema(),
            'output_schema'       => self::outputSchema(),
            'permission_callback' => [self::class, 'canTranslate'],
            'execute_callback'    => [self::class, 'execute'],
            'meta'                => ['mcp' => ['public' => true], 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false]],
        ]);
    }

    public static function canTranslate(array $input): bool|WP_Error
    {
        $sourceId = (int) ($input['source_id'] ?? 0);
        if (get_post_type($sourceId) !== 'post') {
            return new WP_Error('not_a_post', __('Source is not a post.', 'spoko-enhanced-rest-api'), ['status' => 404]);
        }
        if (!current_user_can('edit_post', $sourceId)) {
            return new WP_Error('forbidden', __('You cannot edit the source post.', 'spoko-enhanced-rest-api'), ['status' => 403]);
        }
        if (!current_user_can('edit_posts')) {
            return new WP_Error('forbidden', __('You cannot create posts.', 'spoko-enhanced-rest-api'), ['status' => 403]);
        }

        $overrides = (array) ($input['overrides'] ?? []);
        if (array_key_exists('status', $overrides)) {
            $statusCheck = Posts::canCreate(['status' => $overrides['status']]);
            if (is_wp_error($statusCheck)) {
                return $statusCheck;
            }
        }

        return true;
    }

    public static function execute(array $input): array|WP_Error
    {
        if (
            !function_exists('pll_set_post_language')
            || !function_exists('pll_save_post_translations')
            || !function_exists('pll_languages_list')
            || !function_exists('pll_get_post_translations')
            || !function_exists('pll_get_post_language')
        ) {
            return new WP_Error('no_polylang', __('Polylang is not active.', 'spoko-enhanced-rest-api'));
        }

        $sourceId  = (int) $input['source_id'];
        $targetLang = (string) $input['language'];
        $overrides  = (array) ($input['overrides'] ?? []);
        $duplicateMedia = !array_key_exists('duplicate_media', $input) || (bool) $input['duplicate_media'];

        $registeredLanguages = pll_languages_list();
        if (!in_array($targetLang, $registeredLanguages, true)) {
            return new WP_Error(
                'unknown_language',
                sprintf(__('Language "%s" is not registered in Polylang.', 'spoko-enhanced-rest-api'), $targetLang),
                ['status' => 400, 'registered' => $registeredLanguages]
            );
        }

        $source = get_post($sourceId);
        $sourceLang = (string) pll_get_post_language($sourceId);
        if (!$sourceLang) {
            return new WP_Error(
                'source_no_language',
                __('Source post has no Polylang language assigned. Assign one before translating.', 'spoko-enhanced-rest-api'),
                ['status' => 400]
            );
        }
        if ($sourceLang === $targetLang) {
            return new WP_Error(
                'same_language',
                __('Source and target languages are identical.', 'spoko-enhanced-rest-api'),
                ['status' => 400]
            );
        }

        $existingTranslation = (int) (pll_get_post($sourceId, $targetLang) ?: 0);
        if ($existingTranslation > 0) {
            return new WP_Error(
                'translation_exists',
                sprintf(__('Source post already has a "%s" translation (post %d). Use posts-update to modify it.', 'spoko-enhanced-rest-api'), $targetLang, $existingTranslation),
                ['status' => 409, 'existing_id' => $existingTranslation]
            );
        }

        // Every input check runs before wp_insert_post() so a rejected request never
        // leaves an orphaned, unlinked copy behind.
        $seo = (!empty($overrides['seo']) && is_array($overrides['seo'])) ? $overrides['seo'] : [];
        if ($seo && ($error = SeoMeta::validate($seo))) {
            return $error;
        }

        $content = (string) ($overrides['content'] ?? $source->post_content);
        $mediaTranslations = [];

        $featuredId = self::resolveFeaturedImage($input, $source->ID, $targetLang, $sourceLang, $duplicateMedia, $mediaTranslations);
        if ($featuredId instanceof WP_Error) {
            return $featuredId;
        }

        if ($duplicateMedia && $content !== '') {
            $rewrite           = MediaTranslator::rewriteContent($content, $targetLang, $sourceLang);
            $content           = $rewrite['content'];
            $mediaTranslations = $rewrite['translations'] + $mediaTranslations;
        }

        $args = [
            'post_type'    => 'post',
            'post_title'   => (string) ($overrides['title'] ?? $source->post_title),
            'post_content' => $content,
            'post_excerpt' => (string) ($overrides['excerpt'] ?? $source->post_excerpt),
            'post_status'  => (string) ($overrides['status'] ?? 'draft'),
            'post_name'    => (string) ($overrides['slug'] ?? $source->post_name),
        ];

        // wp_insert_post() unslashes its input; slash first so backslashes survive.
        $newId = wp_insert_post(wp_slash($args), true);
        if (is_wp_error($newId)) {
            return $newId;
        }

        if ($featuredId !== null) {
            set_post_thumbnail($newId, $featuredId);
        }

        pll_set_post_language($newId, $targetLang);
        $group              = pll_get_post_translations($sourceId);
        $group[$sourceLang] = $sourceId;
        $group[$targetLang] = $newId;
        pll_save_post_translations($group);

        $untranslatedTerms = self::copyTerms($sourceId, (int) $newId, $targetLang);

        if ($seo) {
            SeoMeta::write((int) $newId, $seo);
        }

        $report = [];
        foreach ($mediaTranslations as $oldId => $newAttId) {
            $report[] = [
                'source'      => (int) $oldId,
                'translation' => (int) $newAttId,
                'created'     => (int) $oldId !== (int) $newAttId,
            ];
        }

        return [
            'id'                    => (int) $newId,
            'media_translations'    => $report,
            'untranslated_term_ids' => $untranslatedTerms,
        ];
    }

    /**
     * Assigns the source's categories and tags to the new post, swapped for their
     * target-language translations. Returns source term IDs that have no
     * translation and were therefore left off.
     *
     * @return list<int>
     */
    private static function copyTerms(int $sourceId, int $newId, string $targetLang): array
    {
        $untranslated = [];

        foreach (['category', 'post_tag'] as $taxonomy) {
            $termIds = wp_get_object_terms($sourceId, $taxonomy, ['fields' => 'ids']);
            if (is_wp_error($termIds) || $termIds === []) {
                continue;
            }

            $isTranslated = function_exists('pll_is_translated_taxonomy') && pll_is_translated_taxonomy($taxonomy);
            $mapped       = [];
            foreach (array_map('intval', $termIds) as $termId) {
                $targetId = $isTranslated ? (int) pll_get_term($termId, $targetLang) : $termId;
                if ($targetId > 0) {
                    $mapped[] = $targetId;
                } else {
                    $untranslated[] = $termId;
                }
            }

            if ($mapped !== []) {
                wp_set_object_terms($newId, $mapped, $taxonomy);
            }
        }

        return $untranslated;
    }

    private static function resolveFeaturedImage(array $input, int $sourceId, string $targetLang, string $sourceLang, bool $duplicateMedia, array &$mediaTranslations): int|null|WP_Error
    {
        $overrides = (array) ($input['overrides'] ?? []);

        if (array_key_exists('featured_image_id', $overrides)) {
            if ($overrides['featured_image_id'] === null) {
                return null;
            }
            $overrideId = (int) $overrides['featured_image_id'];
            if (get_post_type($overrideId) !== 'attachment') {
                return new WP_Error(
                    'invalid_attachment',
                    sprintf(__('Attachment %d does not exist.', 'spoko-enhanced-rest-api'), $overrideId),
                    ['status' => 400]
                );
            }
            return $overrideId;
        }

        $sourceThumb = (int) get_post_thumbnail_id($sourceId);
        if ($sourceThumb <= 0) {
            return null;
        }

        if (!$duplicateMedia || !MediaTranslator::isMediaTranslated()) {
            return $sourceThumb;
        }

        $translated                       = MediaTranslator::ensureTranslation($sourceThumb, $targetLang, $sourceLang);
        $mediaTranslations[$sourceThumb]  = $translated;

        return $translated;
    }

    private static function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['source_id', 'language'],
            'properties' => [
                'source_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Post ID to translate from.'],
                'language'  => ['type' => 'string', 'description' => 'Polylang language code of the new post (e.g. "en", "pl").'],
                'overrides' => [
                    'type'        => 'object',
                    'description' => 'Optional overrides applied on top of the copied source fields.',
                    'properties'  => [
                        'title'             => ['type' => 'string'],
                        'content'           => ['type' => 'string', 'description' => 'If provided, replaces source content and is itself walked for embedded media when duplicate_media is true.'],
                        'excerpt'           => ['type' => 'string'],
                        'slug'              => ['type' => 'string'],
                        'status'            => ['type' => 'string', 'enum' => ['draft', 'publish', 'pending', 'private', 'future']],
                        'featured_image_id' => ['type' => ['integer', 'null'], 'minimum' => 1],
                        'seo'               => SeoMeta::inputSchema(),
                    ],
                ],
                'duplicate_media' => [
                    'type'        => 'boolean',
                    'default'     => true,
                    'description' => 'When true and Polylang media translations are enabled, walk the content body and featured image, creating language-tagged attachment copies that share the underlying file. No-op when Polylang media translation is disabled.',
                ],
            ],
        ];
    }

    private static function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'                 => ['type' => 'integer'],
                'media_translations' => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'source'      => ['type' => 'integer'],
                            'translation' => ['type' => 'integer'],
                            'created'     => ['type' => 'boolean'],
                        ],
                    ],
                ],
                'untranslated_term_ids' => [
                    'type'        => 'array',
                    'items'       => ['type' => 'integer'],
                    'description' => 'Source category/tag IDs with no translation in the target language; not assigned. Create the translated terms, then set them with posts-update.',
                ],
            ],
        ];
    }
}
