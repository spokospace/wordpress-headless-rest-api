<?php

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features\Mcp;

use WP_Post;

final class MediaTranslator
{
    private const ATTACHMENT_META_KEYS = [
        '_wp_attached_file',
        '_wp_attachment_metadata',
        '_wp_attachment_image_alt',
    ];

    /** Block attribute holding the attachment ID (or list of IDs) per core media block. */
    private const MEDIA_ID_ATTRS = [
        'core/image'      => 'id',
        'core/cover'      => 'id',
        'core/video'      => 'id',
        'core/audio'      => 'id',
        'core/file'       => 'id',
        'core/media-text' => 'mediaId',
        'core/gallery'    => 'ids',
    ];

    public static function isMediaTranslated(): bool
    {
        return function_exists('pll_is_translated_post_type')
            && pll_is_translated_post_type('attachment');
    }

    public static function ensureTranslation(int $attachmentId, string $targetLang, string $sourceLang): int
    {
        if (!self::isMediaTranslated()) {
            return $attachmentId;
        }

        $source = get_post($attachmentId);
        if (!$source || $source->post_type !== 'attachment') {
            return $attachmentId;
        }

        $existing = (int) pll_get_post($attachmentId, $targetLang);
        if ($existing > 0) {
            return $existing;
        }

        if (!pll_get_post_language($attachmentId)) {
            pll_set_post_language($attachmentId, $sourceLang);
        }

        return self::duplicateAttachment($source, $targetLang);
    }

    public static function rewireForLanguage(int $attachmentId, string $postLang): int
    {
        if (!self::isMediaTranslated() || $attachmentId <= 0) {
            return $attachmentId;
        }

        $source = get_post($attachmentId);
        if (!$source || $source->post_type !== 'attachment') {
            return $attachmentId;
        }

        $currentLang = (string) pll_get_post_language($attachmentId);

        if ($currentLang === $postLang) {
            return $attachmentId;
        }

        if ($currentLang === '') {
            pll_set_post_language($attachmentId, $postLang);
            return $attachmentId;
        }

        $existing = (int) pll_get_post($attachmentId, $postLang);
        if ($existing > 0) {
            return $existing;
        }

        return self::duplicateAttachment($source, $postLang);
    }

    public static function rewriteContent(string $content, string $targetLang, string $sourceLang): array
    {
        if ($content === '' || !self::isMediaTranslated()) {
            return ['content' => $content, 'translations' => []];
        }

        $translations = [];
        $resolve      = static function (int $id) use ($targetLang, $sourceLang, &$translations): int {
            if ($id <= 0) {
                return $id;
            }
            if (isset($translations[$id])) {
                return $translations[$id];
            }
            $translated         = self::ensureTranslation($id, $targetLang, $sourceLang);
            $translations[$id]  = $translated;

            return $translated;
        };

        $newContent = self::walkContent($content, $resolve, $translations);

        return ['content' => $newContent, 'translations' => $translations];
    }

    public static function rewireContentForLanguage(string $content, string $postLang): array
    {
        if ($content === '' || !self::isMediaTranslated()) {
            return ['content' => $content, 'rewires' => []];
        }

        $rewires = [];
        $resolve = static function (int $id) use ($postLang, &$rewires): int {
            if ($id <= 0) {
                return $id;
            }
            if (isset($rewires[$id])) {
                return $rewires[$id];
            }
            $rewired       = self::rewireForLanguage($id, $postLang);
            $rewires[$id]  = $rewired;

            return $rewired;
        };

        $newContent = self::walkContent($content, $resolve, $rewires);

        return ['content' => $newContent, 'rewires' => $rewires];
    }

    // $idMap is by-reference because the resolve() closure populates it during walkBlocks(),
    // and the wp-image-N rewrite below depends on the post-traversal contents.
    private static function walkContent(string $content, callable $resolve, array &$idMap): string
    {
        $blocks     = parse_blocks($content);
        $newBlocks  = self::walkBlocks($blocks, $resolve);
        $newContent = serialize_blocks($newBlocks);

        // Match whole IDs only: a plain 'wp-image-12' key would also rewrite the
        // prefix of 'wp-image-123'. A single callback pass also means chained
        // rewrites (a new ID equal to another translation's old ID) cannot double-replace.
        return preg_replace_callback(
            '/\bwp-image-(\d+)\b/',
            static fn (array $m): string => 'wp-image-' . ($idMap[(int) $m[1]] ?? (int) $m[1]),
            $newContent
        ) ?? $newContent;
    }

    private static function walkBlocks(array $blocks, callable $resolve): array
    {
        foreach ($blocks as &$block) {
            $name  = $block['blockName'] ?? null;
            $attrs = $block['attrs'] ?? [];

            // Freeform (classic) chunks have a null blockName.
            $key = $name !== null ? (self::MEDIA_ID_ATTRS[$name] ?? null) : null;
            if ($key !== null && !empty($attrs[$key])) {
                $attrs[$key] = is_array($attrs[$key])
                    ? array_map(static fn ($id) => $resolve((int) $id), $attrs[$key])
                    : $resolve((int) $attrs[$key]);
            }

            $block['attrs'] = $attrs;

            if (!empty($block['innerBlocks'])) {
                $block['innerBlocks'] = self::walkBlocks($block['innerBlocks'], $resolve);
            }
        }

        return $blocks;
    }

    private static function duplicateAttachment(WP_Post $source, string $targetLang): int
    {
        // wp_insert_post() and update_post_meta() unslash their input.
        $newId = wp_insert_post(wp_slash([
            'post_type'      => 'attachment',
            'post_title'     => $source->post_title,
            'post_content'   => $source->post_content,
            'post_excerpt'   => $source->post_excerpt,
            'post_mime_type' => $source->post_mime_type,
            'post_status'    => 'inherit',
            'post_parent'    => 0,
        ]), true);

        if (is_wp_error($newId) || !$newId) {
            return (int) $source->ID;
        }

        foreach (self::ATTACHMENT_META_KEYS as $metaKey) {
            $value = get_post_meta($source->ID, $metaKey, true);
            if ($value !== '' && $value !== false && $value !== null) {
                update_post_meta($newId, $metaKey, wp_slash($value));
            }
        }

        pll_set_post_language($newId, $targetLang);

        $group              = pll_get_post_translations($source->ID);
        $group[$targetLang] = $newId;
        pll_save_post_translations($group);

        return (int) $newId;
    }
}
