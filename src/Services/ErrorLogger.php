<?php

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Services;

defined('ABSPATH') || exit;

class ErrorLogger
{
    public function logError(string $message, array $context = []): void
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            // Only with WP_DEBUG on, into the site's debug log.
            error_log(sprintf( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                'SPOKO REST API Error: %s %s',
                $message,
                $context ? 'Context: ' . wp_json_encode($context) : ''
            ));
        }
    }
}
