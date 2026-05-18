<?php

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features\Mcp;

final class MediaTranslator
{
    private const ATTACHMENT_META_KEYS = [
        '_wp_attached_file',
        '_wp_attachment_metadata',
        '_wp_attachment_image_alt',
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

        $newId = wp_insert_post([
            'post_type'      => 'attachment',
            'post_title'     => $source->post_title,
            'post_content'   => $source->post_content,
            'post_excerpt'   => $source->post_excerpt,
            'post_mime_type' => $source->post_mime_type,
            'post_status'    => 'inherit',
            'post_parent'    => 0,
            'guid'           => $source->guid,
        ], true);

        if (is_wp_error($newId) || !$newId) {
            return $attachmentId;
        }

        foreach (self::ATTACHMENT_META_KEYS as $metaKey) {
            $value = get_post_meta($attachmentId, $metaKey, true);
            if ($value !== '' && $value !== false && $value !== null) {
                update_post_meta($newId, $metaKey, $value);
            }
        }

        pll_set_post_language($newId, $targetLang);

        $group           = pll_get_post_translations($attachmentId);
        $group[$targetLang] = $newId;
        pll_save_post_translations($group);

        return $newId;
    }

    public static function rewriteContent(string $content, string $targetLang, string $sourceLang): array
    {
        if ($content === '' || !self::isMediaTranslated()) {
            return ['content' => $content, 'translations' => []];
        }

        $translations = [];
        $blocks       = parse_blocks($content);
        $newBlocks    = self::walkBlocks($blocks, $targetLang, $sourceLang, $translations);
        $newContent   = serialize_blocks($newBlocks);

        foreach ($translations as $oldId => $newId) {
            if ($oldId !== $newId) {
                $newContent = str_replace("wp-image-{$oldId}", "wp-image-{$newId}", $newContent);
            }
        }

        return ['content' => $newContent, 'translations' => $translations];
    }

    private static function walkBlocks(array $blocks, string $targetLang, string $sourceLang, array &$translations): array
    {
        foreach ($blocks as &$block) {
            $name  = $block['blockName'] ?? null;
            $attrs = $block['attrs'] ?? [];

            if (in_array($name, ['core/image', 'core/cover', 'core/media-text'], true) && !empty($attrs['id'])) {
                $attrs['id'] = self::resolve((int) $attrs['id'], $targetLang, $sourceLang, $translations);
            }

            if ($name === 'core/gallery' && !empty($attrs['ids']) && is_array($attrs['ids'])) {
                $attrs['ids'] = array_map(
                    fn ($id) => self::resolve((int) $id, $targetLang, $sourceLang, $translations),
                    $attrs['ids']
                );
            }

            $block['attrs'] = $attrs;

            if (!empty($block['innerBlocks'])) {
                $block['innerBlocks'] = self::walkBlocks($block['innerBlocks'], $targetLang, $sourceLang, $translations);
            }
        }

        return $blocks;
    }

    private static function resolve(int $sourceId, string $targetLang, string $sourceLang, array &$translations): int
    {
        if ($sourceId <= 0) {
            return $sourceId;
        }
        if (isset($translations[$sourceId])) {
            return $translations[$sourceId];
        }

        $translated              = self::ensureTranslation($sourceId, $targetLang, $sourceLang);
        $translations[$sourceId] = $translated;

        return $translated;
    }
}
