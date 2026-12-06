<?php
declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Helpers;

defined('ABSPATH') || exit;

class LinkHelper
{
    public function makeRelative(string $url): string
    {
        return wp_make_link_relative($url);
    }
}