<?php
declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Helpers;

/**
 * Attachment data shared by every REST field and endpoint that exposes a featured image
 */
final class ImageHelper
{
    /**
     * URL of the attachment in every registered size, plus 'full'
     *
     * A size the attachment has no file for maps to null, or is left out when $dropMissing is set.
     */
    public static function urls(int $attachmentId, bool $dropMissing = false): array
    {
        $urls = [];

        foreach ([...get_intermediate_image_sizes(), 'full'] as $size) {
            $imageData = wp_get_attachment_image_src($attachmentId, $size);
            $urls[$size] = $imageData ? $imageData[0] : null;
        }

        return $dropMissing ? array_filter($urls) : $urls;
    }

    /**
     * Alt text set on the attachment in the media library, '' when none
     */
    public static function alt(int $attachmentId): string
    {
        return (string) get_post_meta($attachmentId, '_wp_attachment_image_alt', true);
    }
}
