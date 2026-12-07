<?php
/**
 * Updates Spoko Headless REST API from the GitHub releases of spokospace/wordpress-headless-rest-api.
 *
 * WordPress shows a new release on the Plugins screen like any other plugin update, and installs it
 * on its own when auto-updates are enabled for the plugin. A release is used only when it has the
 * asset spoko-headless-rest-api.zip (built by bin/release.sh) and a higher version tag.
 *
 * Only the GitHub build ships this file. The WordPress.org build has none: WordPress.org delivers
 * its updates.
 */

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI;

defined('ABSPATH') || exit;

final class Updater
{
    private const REPO = 'spokospace/wordpress-headless-rest-api';
    private const ASSET = 'spoko-headless-rest-api.zip';
    public const CACHE_KEY = 'spoko_rest_github_release';
    private const CACHE_TTL = 21600; // 6 hours.
    private const FAIL_TTL = 3600;   // After a failed check, try again in an hour.

    /** The plugin's slug on WordPress.org, whatever folder this copy is installed in. */
    private const WPORG_SLUG = 'spoko-headless-rest-api';

    /** Plugin file, e.g. spoko-headless-rest-api/spoko-headless-rest-api.php. */
    private static string $basename = '';

    /** Plugin folder, e.g. spoko-headless-rest-api. */
    private static string $slug = '';

    /** Full path of the main plugin file. */
    private static string $file = '';

    public static function init(string $file): void
    {
        self::$file = $file;
        self::$basename = plugin_basename($file);
        self::$slug = dirname(self::$basename);

        add_filter('pre_set_site_transient_update_plugins', [self::class, 'inject']);
        add_filter('plugins_api', [self::class, 'info'], 10, 3);
        add_action('upgrader_process_complete', [self::class, 'flush'], 10, 2);
    }

    /**
     * Adds the latest release to WordPress's plugin update check.
     *
     * @param mixed $transient The update_plugins site transient.
     * @return mixed
     */
    public static function inject($transient)
    {
        if (!is_object($transient) || empty($transient->checked[self::$basename])) {
            return $transient;
        }
        $release = self::release();
        if (!$release) {
            return $transient;
        }

        $item = (object) [
            'id' => 'github.com/' . self::REPO,
            'slug' => self::$slug,
            'plugin' => self::$basename,
            'new_version' => $release['version'],
            'url' => $release['url'],
            'package' => $release['package'],
            'requires_php' => self::header()['RequiresPHP'],
        ];

        // WordPress puts the installed version of every plugin in "checked".
        if (version_compare($release['version'], (string) $transient->checked[self::$basename], '>')) {
            $transient->response[self::$basename] = $item;
            unset($transient->no_update[self::$basename]);
        } else {
            $transient->no_update[self::$basename] = $item;
            unset($transient->response[self::$basename]);
        }
        return $transient;
    }

    /**
     * The "View details" popup on the Plugins screen. The plugin's WordPress.org page gives it the banner,
     * description, FAQ, screenshots and ratings; the version and package stay the GitHub release's, and a
     * release WordPress.org does not have yet puts its notes on top of the changelog. Without WordPress.org,
     * the popup shows the release alone.
     *
     * @param mixed  $result The result so far.
     * @param string $action plugins_api action.
     * @param object $args   Request arguments.
     * @return mixed
     */
    public static function info($result, $action, $args)
    {
        if ('plugin_information' !== $action || !isset($args->slug) || self::$slug !== $args->slug) {
            return $result;
        }
        $release = self::release();
        if (!$release) {
            return $result;
        }
        $info = self::wporgInfo($args);
        if (!$info) {
            return self::releaseInfo($release);
        }
        if (version_compare($release['version'], (string) ($info->version ?? '0'), '>')) {
            $info->last_updated = $release['published'];
            $sections = (array) $info->sections;
            $sections['changelog'] = self::changelog($release) . ($sections['changelog'] ?? '');
            $info->sections = $sections;
        }
        $info->version = $release['version'];
        $info->download_link = $release['package'];
        return $info;
    }

    /**
     * The plugin's page on WordPress.org, asked through plugins_api() with this filter off so it does not
     * answer itself, or null.
     *
     * @param object $args Request arguments.
     */
    private static function wporgInfo($args): ?object
    {
        $args = clone $args;
        $args->slug = self::WPORG_SLUG;
        remove_filter('plugins_api', [self::class, 'info'], 10);
        $info = plugins_api('plugin_information', $args);
        add_filter('plugins_api', [self::class, 'info'], 10, 3);
        return is_object($info) && !is_wp_error($info) && !empty($info->sections) ? $info : null;
    }

    /**
     * The popup from the GitHub release alone: name, version and its notes as the changelog.
     */
    private static function releaseInfo(array $release): object
    {
        $header = self::header();
        return (object) [
            'name' => $header['Name'],
            'slug' => self::$slug,
            'version' => $release['version'],
            'author' => $header['Author'],
            'homepage' => $release['url'],
            'download_link' => $release['package'],
            'requires_php' => $header['RequiresPHP'],
            'last_updated' => $release['published'],
            'sections' => ['changelog' => self::changelog($release)],
        ];
    }

    /**
     * The release's notes as HTML.
     */
    private static function changelog(array $release): string
    {
        return wp_kses_post($release['notes_html'] ?? '');
    }

    /**
     * Forgets the cached release after a plugin update.
     *
     * @param mixed $upgrader   Upgrader instance.
     * @param array $hook_extra Extra arguments.
     */
    public static function flush($upgrader, $hook_extra): void
    {
        if (isset($hook_extra['type']) && 'plugin' === $hook_extra['type']) {
            delete_transient(self::CACHE_KEY);
        }
    }

    /**
     * The latest release with its zip asset, cached for CACHE_TTL (a failed check for FAIL_TTL).
     * "Check again" on the Updates screen (force-check) skips the cache, as it does for
     * wordpress.org plugins.
     *
     * @return array|null { version, package, url, notes_html, published } or null.
     */
    public static function release(): ?array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only skips the cache, as core's "Check again" does.
        $force = isset($_GET['force-check']);
        $cached = $force ? false : get_transient(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached ?: null;
        }

        $release = self::fetchRelease();
        set_transient(self::CACHE_KEY, $release ?: [], $release ? self::CACHE_TTL : self::FAIL_TTL);
        return $release;
    }

    private static function fetchRelease(): ?array
    {
        $response = wp_remote_get(
            'https://api.github.com/repos/' . self::REPO . '/releases/latest',
            [
                'timeout' => 10,
                'headers' => [
                    // "full" adds body_html: the release notes rendered and sanitized by GitHub.
                    'Accept' => 'application/vnd.github.full+json',
                    'User-Agent' => self::$slug,
                ],
            ]
        );
        if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
            return null;
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data) || empty($data['tag_name']) || !empty($data['draft']) || !empty($data['prerelease'])) {
            return null;
        }
        $version = ltrim((string) $data['tag_name'], 'vV');
        if (!preg_match('/^\d+(\.\d+)*$/', $version)) {
            return null;
        }
        // WordPress installs the package as this plugin, so only the exact asset URL of this release in this
        // repository counts: no prefix match (dot segments would get past it), no asset of another tag.
        $tag = rawurlencode((string) $data['tag_name']);
        $repo_url = 'https://github.com/' . self::REPO;
        $package = $repo_url . '/releases/download/' . $tag . '/' . self::ASSET;
        $page = $repo_url . '/releases/tag/' . $tag;
        foreach ((array) ($data['assets'] ?? []) as $asset) {
            if (self::ASSET === ($asset['name'] ?? '') && $package === ($asset['browser_download_url'] ?? '')) {
                return [
                    'version' => $version,
                    'package' => $package,
                    'url' => $page === ($data['html_url'] ?? '') ? $page : $repo_url,
                    'notes_html' => self::notesHtml($data),
                    'published' => (string) ($data['published_at'] ?? ''),
                ];
            }
        }
        return null;
    }

    /**
     * Release notes for the "View details" popup. GitHub renders the Markdown (body_html) and keeps
     * the source's line breaks as <br>; those are joined back into running text. Without body_html
     * the Markdown is shown as escaped text.
     *
     * @param array $data Release from the GitHub API.
     */
    private static function notesHtml(array $data): string
    {
        if (!empty($data['body_html'])) {
            return (string) preg_replace('/<br\s*\/?>\s*\n/i', ' ', (string) $data['body_html']);
        }
        return '<pre>' . esc_html((string) ($data['body'] ?? '')) . '</pre>';
    }

    /**
     * Name, author and PHP requirement from the plugin header, the one place they are written.
     */
    private static function header(): array
    {
        return get_file_data(
            self::$file,
            [
                'Name' => 'Plugin Name',
                'Author' => 'Author',
                'RequiresPHP' => 'Requires PHP',
            ]
        );
    }
}
