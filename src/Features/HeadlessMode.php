<?php
declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features;

defined('ABSPATH') || exit;

use Spoko\EnhancedRestAPI\Core\Plugin;
use Spoko\EnhancedRestAPI\Services\ErrorLogger;

class HeadlessMode
{
    public function __construct(
        private ErrorLogger $logger
    ) {}

    public function register(): void
    {
        // Check if headless mode is enabled
        if (get_option('spoko_rest_headless_mode_enabled', '0') !== '1') {
            return;
        }

        add_action('parse_request', [$this, 'disableFrontEnd'], 99);
    }

    public function disableFrontEnd(): void
    {
        try {
            /**
             * Filters whether the current user has access to the front-end.
             *
             * By default, the front-end is disabled if the user doesn't
             * have the capability to "edit_posts".
             *
             * Return true if you want the front-end to be disabled.
             *
             * @param bool $disabled True if the current user doesn't have the capability to "edit_posts".
             */
            $disable_front_end = apply_filters(
                'spoko_headless_mode_disable_front_end',
                !current_user_can('edit_posts')
            );

            if (false === $disable_front_end) {
                return;
            }

            global $wp;

            /**
             * If the request is not part of a CRON, REST Request, GraphQL Request or Admin request,
             * redirect to the headless frontend
             */
            if (
                !defined('DOING_CRON') &&
                !defined('REST_REQUEST') &&
                !is_admin() &&
                (
                    empty($wp->query_vars['rest_oauth1']) &&
                    !defined('GRAPHQL_HTTP_REQUEST')
                )
            ) {
                $client_url = (string) get_option('spoko_rest_headless_client_url', '');
                $new_url = self::buildRedirectUrl($client_url, (string) $wp->request);

                // No usable client URL configured: show a simple message instead of redirecting
                if ($new_url === null) {
                    $this->showHeadlessMessage();
                    exit;
                }

                /**
                 * Filters whether redirect will occur.
                 *
                 * This filter allows you to do something else when a redirect normally would occur.
                 *
                 * @param bool $will_redirect If truthy redirect will happen.
                 * @param string $new_url The URL that would be redirected to
                 */
                if (apply_filters('spoko_headless_mode_will_redirect', true, $new_url)) {
                    $this->redirect($new_url);
                }
            }
        } catch (\Exception $e) {
            $this->logger->logError('Headless Mode Error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
        }
    }

    /**
     * Build the frontend URL for a request path: the configured client origin (scheme, host, port)
     * and base path, followed by the request path. The URL is rebuilt from its parts, so user info,
     * query or fragment in the setting never reach the redirect. A path that could leave the base
     * path (dot segments, backslashes, control characters, an encoded slash or dot) is dropped and
     * the visitor goes to the frontend's base URL instead.
     *
     * @return string|null Null when the client URL is not an absolute http(s) URL.
     */
    public static function buildRedirectUrl(string $clientUrl, string $requestPath): ?string
    {
        $parts = wp_parse_url(trim($clientUrl));
        $scheme = strtolower($parts['scheme'] ?? '');

        if (!in_array($scheme, ['http', 'https'], true) || !preg_match('/^[a-z0-9.-]+$/i', $parts['host'] ?? '')) {
            return null;
        }

        $base = $scheme . '://' . strtolower($parts['host'])
            . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . rtrim($parts['path'] ?? '', '/') . '/';

        $path = trim($requestPath, '/');

        if ($path === '') {
            return $base;
        }

        $unsafe = preg_match('#[\\\\\x00-\x1f\x7f]|%(2f|5c|2e|00)#i', $path)
            || array_intersect(explode('/', $path), ['', '.', '..']);

        return $unsafe ? $base : $base . $path;
    }

    /**
     * Perform 301 permanent redirect
     *
     * @param string $url The URL to redirect to
     */
    private function redirect(string $url): void
    {
        $safeUrl = self::validateRedirectUrl($url);

        // Never let wp_safe_redirect() fall back to wp-admin: a 301 there would be cached by
        // every visitor's browser. Show the notice instead.
        if ($safeUrl === null) {
            $this->logger->logError('Headless Mode: redirect URL rejected', ['url' => $url]);
            $this->showHeadlessMessage();
            exit;
        }

        // Validated just above by wp_validate_redirect(), with the frontend's host allowed.
        wp_redirect($safeUrl, 301, 'Spoko Headless REST API'); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
        exit;
    }

    /**
     * The URL from buildRedirectUrl() as wp_validate_redirect() returns it, with the URL's own host
     * (the configured frontend's, rebuilt by buildRedirectUrl()) allowed; null when it is rejected.
     */
    public static function validateRedirectUrl(string $url): ?string
    {
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        $allowHost = static fn(array $hosts): array => array_merge($hosts, [$host]);

        add_filter('allowed_redirect_hosts', $allowHost);
        $safeUrl = wp_validate_redirect($url);
        remove_filter('allowed_redirect_hosts', $allowHost);

        return $safeUrl === '' ? null : $safeUrl;
    }

    /**
     * Show a simple message when headless mode is enabled but no client URL is set
     */
    private function showHeadlessMessage(): void
    {
        $site_name = get_bloginfo('name');

        status_header(200);
        header('Content-Type: text/html; charset=utf-8');

        // This page is sent on parse_request, before any theme or wp_head() could print enqueued
        // styles, so its stylesheet is registered and printed here directly.
        wp_register_style('spoko-headless-notice', Plugin::assetUrl('css/headless-notice.css'), [], Plugin::VERSION);

        // The site's language, e.g. pl-PL, and its direction.
        echo '<!DOCTYPE html>
<html lang="' . esc_attr(get_bloginfo('language')) . '"' . (is_rtl() ? ' dir="rtl"' : '') . '>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>' . esc_html(sprintf(
            /* translators: %s: site name */
            __('%s - Headless Mode', 'spoko-headless-rest-api'),
            $site_name
        )) . '</title>
';
        wp_print_styles('spoko-headless-notice');
        echo '</head>
<body>
    <div class="container">
        <h1>' . esc_html($site_name) . '</h1>
        <p>' . wp_kses(
            sprintf(
                /* translators: %s: "Headless Mode", in bold */
                __('This site is running in %s.', 'spoko-headless-rest-api'),
                '<strong>' . esc_html__('Headless Mode', 'spoko-headless-rest-api') . '</strong>'
            ),
            ['strong' => []]
        ) . '</p>
        <p>' . esc_html__('The WordPress backend is being used as a content API, and the frontend is served separately.', 'spoko-headless-rest-api') . '</p>
        <div class="info">
            <p><strong>' . esc_html__('For administrators:', 'spoko-headless-rest-api') . '</strong></p>
            <p>' . esc_html__('Configure the headless frontend URL in:', 'spoko-headless-rest-api') . '<br>
            <span class="code">' . esc_html__('Settings → Headless REST API → Headless mode', 'spoko-headless-rest-api') . '</span></p>
        </div>
    </div>
</body>
</html>';
    }
}
