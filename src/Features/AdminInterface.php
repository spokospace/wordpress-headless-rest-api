<?php

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features;

defined('ABSPATH') || exit;

use Spoko\EnhancedRestAPI\Core\Plugin;
use Spoko\EnhancedRestAPI\Services\GA4Client;
use Spoko\EnhancedRestAPI\Services\TranslationCache;

/**
 * Settings → Headless REST API, in the look of Spoko Content Editor for MCP: a header with the headless
 * mode state, a row of status tiles, and one tab per area. Each tab is a page load with the tab in the
 * address (`tab`). The settings are saved through the Settings API (options.php), one option group per
 * tab, so a tab's form never touches another tab's options; clearing the cache and syncing category
 * images are actions that post back to the page.
 */
class AdminInterface
{
    private const MENU_SLUG = 'spoko-rest-cache';
    private const NONCE_CACHE = 'clear_spoko_rest_cache';
    private const NONCE_CATEGORY_IMAGES = 'sync_category_images';

    /** The tabs, in order; the address without `tab` opens the first one. */
    private const TABS = ['features', 'menus', 'headless', 'popular', 'headlines', 'cache'];

    /**
     * The option groups, one per tab form: option name => how it is sanitized. The option names are
     * the ones the plugin has always used.
     */
    private const SETTINGS = [
        'spoko_rest_features' => [
            'spoko_rest_related_posts_enabled' => 'switch',
            'spoko_rest_toc_enabled' => 'switch',
            'spoko_rest_page_excerpt_enabled' => 'switch',
            'spoko_rest_relative_urls_enabled' => 'switch',
            'spoko_rest_post_counters_enabled' => 'switch',
            'spoko_rest_anonymous_comments_enabled' => 'switch',
            'spoko_rest_comment_notifications_enabled' => 'switch',
        ],
        'spoko_rest_menus' => [
            'spoko_rest_menus_enabled' => 'switch',
            MenusEndpoint::OPTION_NAVBAR => 'navbar',
        ],
        'spoko_rest_headless' => [
            'spoko_rest_headless_mode_enabled' => 'switch',
            'spoko_rest_headless_client_url' => 'client_url',
        ],
        'spoko_rest_ga4' => [
            'spoko_rest_ga4_popular_enabled' => 'switch',
            'spoko_rest_ga4_property_id' => 'property_id',
            'spoko_rest_ga4_cache_hours' => 'cache_hours',
            'spoko_rest_ga4_credentials' => 'credentials',
        ],
        'spoko_rest_headlines' => [
            'spoko_rest_headlines_posts_enabled' => 'switch',
            'spoko_rest_headlines_pages_enabled' => 'switch',
            'spoko_rest_headlines_categories_enabled' => 'switch',
            'spoko_rest_headlines_post_tags_enabled' => 'switch',
        ],
    ];

    /** Where the sanitizers' error notices are collected (settings_errors() shows them). */
    private const NOTICES = 'spoko_rest';

    /** Markup allowed in the descriptions this screen builds. */
    private const ALLOWED_HTML = [
        'code' => [],
        'strong' => [],
        'br' => [],
        'a' => ['href' => [], 'target' => [], 'rel' => []],
    ];

    /** Hook suffix of the screen (what add_options_page() returned), to load the styles there only. */
    private string $hook = '';

    public function __construct(
        private TranslationCache $cache
    ) {}

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addAdminMenuPage']);
        add_action('admin_init', [self::class, 'registerSettings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueStyles']);
        add_filter('plugin_action_links_' . plugin_basename(dirname(__DIR__, 2) . '/spoko-headless-rest-api.php'), [self::class, 'actionLinks']);
    }

    /**
     * The screen's style rules, on the plugin's own settings screen only.
     */
    public function enqueueStyles(string $hook): void
    {
        if ($this->hook === '' || $hook !== $this->hook) {
            return;
        }

        wp_enqueue_style('spoko-rest-admin', Plugin::assetUrl('css/admin.css'), [], Plugin::VERSION);
    }

    public function addAdminMenuPage(): void
    {
        $hook = add_options_page(
            __('Spoko Headless REST API', 'spoko-headless-rest-api'),
            __('Headless REST API', 'spoko-headless-rest-api'),
            'manage_options',
            self::MENU_SLUG,
            [$this, 'renderAdminPage']
        );
        $this->hook = is_string($hook) ? $hook : '';
    }

    /**
     * Adds "Settings" to the plugin's row on the Plugins screen.
     *
     * @param string[] $links
     * @return string[]
     */
    public static function actionLinks(array $links): array
    {
        array_unshift($links, '<a href="' . esc_url(self::tabUrl(self::TABS[0])) . '">' . esc_html__('Settings', 'spoko-headless-rest-api') . '</a>');

        return $links;
    }

    public static function registerSettings(): void
    {
        foreach (self::SETTINGS as $group => $options) {
            foreach ($options as $option => $kind) {
                register_setting($group, $option, [
                    'type' => $kind === 'navbar' ? 'array' : ($kind === 'cache_hours' ? 'integer' : 'string'),
                    'sanitize_callback' => match ($kind) {
                        'switch' => [self::class, 'sanitizeSwitch'],
                        'navbar' => [MenusEndpoint::class, 'sanitizeNavbarMenus'],
                        'client_url' => [self::class, 'sanitizeClientUrl'],
                        'property_id' => [self::class, 'sanitizePropertyId'],
                        'cache_hours' => [self::class, 'sanitizeCacheHours'],
                        'credentials' => [self::class, 'sanitizeCredentials'],
                    },
                    'show_in_rest' => false,
                ]);
            }
        }
    }

    /**
     * A tick box: '1' when ticked, '0' when not sent.
     *
     * @param mixed $value
     */
    public static function sanitizeSwitch($value): string
    {
        return $value ? '1' : '0';
    }

    /**
     * The headless frontend URL without a trailing slash, or '' to clear it. A URL the redirect cannot
     * use is refused with a notice and the previous one kept.
     *
     * @param mixed $value
     */
    public static function sanitizeClientUrl($value): string
    {
        $url = rtrim(sanitize_text_field(is_string($value) ? $value : ''), '/');

        if ($url !== '' && HeadlessMode::buildRedirectUrl($url, '') === null) {
            self::notice('bad_client_url', __(
                'Error: the frontend URL was not saved. Enter an absolute http(s) URL with a plain host name, e.g. https://example.com. The previous URL is kept.',
                'spoko-headless-rest-api'
            ));
            return (string) get_option('spoko_rest_headless_client_url', '');
        }

        return $url;
    }

    /**
     * The GA4 property ID, digits only.
     *
     * @param mixed $value
     */
    public static function sanitizePropertyId($value): string
    {
        return (string) preg_replace('/[^0-9]/', '', sanitize_text_field(is_scalar($value) ? (string) $value : ''));
    }

    /**
     * How long GA4 data is cached, 1 to 24 hours; 6 when the field is not sent.
     *
     * @param mixed $value
     */
    public static function sanitizeCacheHours($value): int
    {
        return $value === null ? 6 : max(1, min(24, absint($value)));
    }

    /**
     * The service account JSON key, stored re-encoded. Empty keeps the saved key; JSON without
     * `client_email` or `private_key` is refused with a notice and the saved key kept.
     *
     * @param mixed $value
     */
    public static function sanitizeCredentials($value): string
    {
        $previous = (string) get_option('spoko_rest_ga4_credentials', '');

        // Not sanitize_textarea_field(): it breaks the \n in private_key. Only the re-encoded JSON is stored.
        if (!is_string($value) || trim($value) === '') {
            return $previous;
        }

        $decoded = json_decode($value, true);
        if (!is_array($decoded)) {
            self::notice('bad_credentials', sprintf(
                /* translators: %s: the JSON parser's error message */
                __('Error: JSON decode failed - %s', 'spoko-headless-rest-api'),
                json_last_error_msg()
            ));
            return $previous;
        }

        foreach (['client_email', 'private_key'] as $field) {
            if (!isset($decoded[$field])) {
                self::notice('bad_credentials', sprintf(
                    /* translators: %s: name of a field of the service account JSON key, e.g. client_email */
                    __("Error: Missing '%s' in JSON", 'spoko-headless-rest-api'),
                    $field
                ));
                return $previous;
            }
        }

        return (string) wp_json_encode($decoded);
    }

    /**
     * Adds an error notice once. WordPress runs a sanitizer twice on the first save of an option
     * (update_option() falls through to add_option(), which sanitizes again).
     */
    private static function notice(string $code, string $message): void
    {
        foreach (get_settings_errors(self::NOTICES) as $error) {
            if ($error['code'] === $code) {
                return;
            }
        }
        add_settings_error(self::NOTICES, $code, $message, 'error');
    }

    /**
     * The two actions of the Cache tab, which post back to the page.
     *
     * @return array{0: string, 1: bool}|null The notice text and whether it is an error.
     */
    private function handleActions(): ?array
    {
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            return null;
        }

        if (isset($_POST['clear_cache']) && check_admin_referer(self::NONCE_CACHE)) {
            $this->cache->clear();
            update_option('spoko_rest_cache_last_clear', current_time('mysql'));
            return [__('Cache cleared successfully!', 'spoko-headless-rest-api'), false];
        }

        if (isset($_POST['sync_category_images']) && check_admin_referer(self::NONCE_CATEGORY_IMAGES)) {
            $synced = CategoryFeaturedImage::syncAllCategoryImages();
            if ($synced === -1) {
                return [__('Error: Polylang is not active. Cannot sync category images.', 'spoko-headless-rest-api'), true];
            }
            return [
                sprintf(
                    /* translators: %d: number of category translations whose image was updated */
                    _n(
                        'Category images synced successfully! %d translation updated.',
                        'Category images synced successfully! %d translations updated.',
                        $synced,
                        'spoko-headless-rest-api'
                    ),
                    $synced
                ),
                false,
            ];
        }

        return null;
    }

    /**
     * The tab asked for in the address, or the first one.
     */
    private static function currentTab(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only; a name outside TABS is ignored.
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';

        return in_array($tab, self::TABS, true) ? $tab : self::TABS[0];
    }

    /**
     * The address of a tab. The first one has no argument.
     */
    private static function tabUrl(string $tab): string
    {
        $url = admin_url('options-general.php?page=' . self::MENU_SLUG);

        return $tab === self::TABS[0] ? $url : $url . '&tab=' . $tab;
    }

    /**
     * A REST route of this site as code, e.g. "<code>https://example.com/wp-json/spoko/v1/menus</code>".
     */
    private static function routeCode(string $route): string
    {
        return '<code>' . esc_html(get_site_url() . '/wp-json/spoko/v1/' . $route) . '</code>';
    }

    /**
     * Print markup this screen built from escaped parts, keeping only ALLOWED_HTML.
     */
    private static function printHtml(string $html): void
    {
        echo wp_kses($html, self::ALLOWED_HTML);
    }

    /**
     * A small icon for a notice: a warning sign or an info circle. Fixed markup.
     */
    private static function printIcon(bool $warning): void
    {
        $path = $warning
            ? 'M10 2.5 18.5 17h-17L10 2.5ZM9 8v5h2V8H9Zm0 6.2V16h2v-1.8H9Z'
            : 'M10 2a8 8 0 1 0 0 16 8 8 0 0 0 0-16ZM9 6h2v2H9V6Zm0 3.5h2V14H9V9.5Z';

        echo '<svg viewBox="0 0 20 20" width="20" height="20" aria-hidden="true" focusable="false"><path fill="currentColor" fill-rule="evenodd" d="' . esc_attr($path) . '"/></svg>';
    }

    /**
     * One row of a card for a switch: its name, the tick box with its label, and what it does.
     *
     * @param string $option The option, also the field's name.
     * @param bool   $on     Whether the switch is on when the option was never saved.
     * @param string $desc   What the switch does, escaped (code, strong, br and links are kept).
     */
    private static function checkRow(string $option, bool $on, string $title, string $label, string $desc = ''): void
    {
        $id = str_replace('_', '-', $option);
        ?>
        <div class="setting">
            <h3><?php echo esc_html($title); ?></h3>
            <div class="setting-body has-check">
                <label class="check" for="<?php echo esc_attr($id); ?>">
                    <input type="checkbox" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($option); ?>" value="1"<?php echo $desc !== '' ? ' aria-describedby="' . esc_attr($id) . '-desc"' : ''; ?> <?php checked('1', get_option($option, $on ? '1' : '0')); ?>>
                    <span><?php echo esc_html($label); ?></span>
                </label>
                <?php if ($desc !== ''): ?>
                    <p class="desc" id="<?php echo esc_attr($id); ?>-desc"><?php self::printHtml($desc); ?></p>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    /**
     * The start of a tab's settings form, posting its option group to options.php.
     */
    private static function openForm(string $group): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('options.php')) . '" class="panel">';
        settings_fields($group);
    }

    /**
     * The save bar and the end of a tab's settings form.
     */
    private static function closeForm(string $note): void
    {
        ?>
            <div class="save-bar">
                <?php submit_button('', 'primary', 'submit', false); ?>
                <span class="muted"><?php echo esc_html($note); ?></span>
            </div>
        </form>
        <?php
    }

    public function renderAdminPage(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'spoko-headless-rest-api'));
        }

        // Run first, so the status below shows the result.
        $notice = $this->handleActions();
        $tab = self::currentTab();
        $headless = get_option('spoko_rest_headless_mode_enabled', '0') === '1';
        $stats = $this->cache->getStats();
        $navbar = self::navbarCount();
        ?>
        <div class="wrap spoko-rest">
            <header class="page-head">
                <div>
                    <h1><?php echo esc_html(get_admin_page_title()); ?></h1>
                    <p class="lede"><?php esc_html_e('What the REST API adds for a headless frontend, and what WordPress shows visitors.', 'spoko-headless-rest-api'); ?></p>
                </div>
                <p class="badge head-badge <?php echo $headless ? 'ok' : ''; ?>"><span class="dot" aria-hidden="true"></span><?php echo $headless ? esc_html__('Headless mode on', 'spoko-headless-rest-api') : esc_html__('Headless mode off', 'spoko-headless-rest-api'); ?></p>
            </header>
            <?php // WordPress puts the notices of saving after this line (common.js), as on every Settings page. ?>
            <hr class="wp-header-end">

            <?php if ($notice): ?>
                <div class="notice notice-<?php echo $notice[1] ? 'error error' : 'success ok'; ?> inline" role="<?php echo $notice[1] ? 'alert' : 'status'; ?>">
                    <?php self::printIcon($notice[1]); ?>
                    <p><?php echo esc_html($notice[0]); ?></p>
                </div>
            <?php endif; ?>

            <?php self::renderStatus($headless, $navbar, $stats); ?>
            <?php self::renderTabs($tab, $navbar); ?>

            <?php
            match ($tab) {
                'menus' => self::renderMenusTab(),
                'headless' => self::renderHeadlessTab(),
                'popular' => self::renderPopularTab(),
                'headlines' => self::renderHeadlinesTab(),
                'cache' => self::renderCacheTab($stats),
                default => self::renderFeaturesTab(),
            };
            ?>
        </div>
        <?php
    }

    /**
     * The row of status tiles: headless mode, navbar menus, popular posts and the cache.
     *
     * @param array{0: int, 1: int} $navbar Languages with a navbar menu, and all of them.
     * @param array<string, mixed>  $stats  TranslationCache::getStats().
     */
    private static function renderStatus(bool $headless, array $navbar, array $stats): void
    {
        $tiles = [];

        $redirect = HeadlessMode::buildRedirectUrl((string) get_option('spoko_rest_headless_client_url', ''), '');
        if (!$headless) {
            $tiles[] = [__('Headless mode', 'spoko-headless-rest-api'), __('Off', 'spoko-headless-rest-api'),
                __('WordPress serves its own frontend.', 'spoko-headless-rest-api'), ''];
        } elseif ($redirect === null) {
            $tiles[] = [__('Headless mode', 'spoko-headless-rest-api'), __('On', 'spoko-headless-rest-api'),
                __('No frontend URL: visitors see a notice page.', 'spoko-headless-rest-api'), 'warn'];
        } else {
            $tiles[] = [__('Headless mode', 'spoko-headless-rest-api'), __('On', 'spoko-headless-rest-api'),
                /* translators: %s: host name of the headless frontend, e.g. example.com */
                sprintf(__('Visitors go to %s.', 'spoko-headless-rest-api'), (string) wp_parse_url($redirect, PHP_URL_HOST)), 'ok'];
        }

        [$mapped, $total] = $navbar;
        if (get_option('spoko_rest_menus_enabled', '1') !== '1') {
            $tiles[] = [__('Navbar menus', 'spoko-headless-rest-api'), __('Off', 'spoko-headless-rest-api'),
                __('The menus endpoint is turned off.', 'spoko-headless-rest-api'), ''];
        } else {
            $tiles[] = [
                __('Navbar menus', 'spoko-headless-rest-api'),
                /* translators: 1: languages with a navbar menu, 2: languages of the site */
                sprintf(__('%1$d of %2$d', 'spoko-headless-rest-api'), $mapped, $total),
                function_exists('pll_languages_list')
                    ? __('Polylang languages with a menu.', 'spoko-headless-rest-api')
                    : __('Languages with a menu.', 'spoko-headless-rest-api'),
                $total > 0 && $mapped === $total ? 'ok' : 'warn',
            ];
        }

        // The key as GA4Client reads it: a constant naming a missing file has none.
        $hasKey = GA4Client::credentialsSource()['json'] !== '';
        $propertyId = (string) get_option('spoko_rest_ga4_property_id', '');
        if (get_option('spoko_rest_ga4_popular_enabled', '0') !== '1') {
            $tiles[] = [__('Popular posts', 'spoko-headless-rest-api'), __('Off', 'spoko-headless-rest-api'),
                __('Google Analytics 4 is not used.', 'spoko-headless-rest-api'), ''];
        } elseif (!$hasKey || $propertyId === '') {
            $tiles[] = [__('Popular posts', 'spoko-headless-rest-api'), __('On', 'spoko-headless-rest-api'),
                __('The property ID or the service account key is missing.', 'spoko-headless-rest-api'), 'warn'];
        } else {
            $tiles[] = [__('Popular posts', 'spoko-headless-rest-api'), __('On', 'spoko-headless-rest-api'),
                /* translators: %s: Google Analytics 4 property ID */
                sprintf(__('GA4 property %s.', 'spoko-headless-rest-api'), $propertyId), 'ok'];
        }

        $tiles[] = [
            __('Cache', 'spoko-headless-rest-api'),
            $stats['using_redis'] ? 'Redis' : __('Object cache', 'spoko-headless-rest-api'),
            $stats['last_cleared']
                /* translators: %s: date and time the cache was last cleared */
                ? sprintf(__('Last cleared %s.', 'spoko-headless-rest-api'), $stats['last_cleared'])
                : __('Never cleared by hand.', 'spoko-headless-rest-api'),
            '',
        ];
        ?>
        <ul class="tiles">
            <?php foreach ($tiles as [$label, $value, $detail, $state]): ?>
                <li class="tile <?php echo esc_attr($state); ?>">
                    <span class="tile-label"><?php echo esc_html($label); ?></span>
                    <span class="dot" aria-hidden="true"></span>
                    <span class="tile-value"><?php echo esc_html($value); ?></span>
                    <span class="tile-detail"><?php echo esc_html($detail); ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php
    }

    /**
     * Languages of the site that have a navbar menu, and all of them.
     *
     * @return array{0: int, 1: int}
     */
    private static function navbarCount(): array
    {
        $languages = MenusEndpoint::languages();

        // A 1.x menu slug that names no menu does not count: its row shows no menu.
        $mapped = array_filter($languages, static fn(string $lang) => MenusEndpoint::configuredMenuId($lang) > 0);

        return [count($mapped), count($languages)];
    }

    /**
     * The tab links, as ordinary links in reading order; the current one says so. Menus carries its count.
     *
     * @param array{0: int, 1: int} $navbar Languages with a navbar menu, and all of them.
     */
    private static function renderTabs(string $current, array $navbar): void
    {
        $labels = [
            'features' => __('Features', 'spoko-headless-rest-api'),
            'menus' => __('Menus', 'spoko-headless-rest-api'),
            'headless' => __('Headless mode', 'spoko-headless-rest-api'),
            'popular' => __('Popular posts', 'spoko-headless-rest-api'),
            'headlines' => __('Headlines', 'spoko-headless-rest-api'),
            'cache' => __('Cache', 'spoko-headless-rest-api'),
        ];
        [$mapped, $total] = $navbar;
        ?>
        <nav class="tabs" aria-label="<?php esc_attr_e('Sections', 'spoko-headless-rest-api'); ?>">
            <?php foreach (self::TABS as $name): ?>
                <a href="<?php echo esc_url(self::tabUrl($name)); ?>"<?php echo $name === $current ? ' aria-current="page"' : ''; ?>>
                    <?php echo esc_html($labels[$name]); ?>
                    <?php if ($name === 'menus'): ?>
                        <span class="count"><span aria-hidden="true"><?php echo esc_html($mapped . '/' . $total); ?></span><span class="screen-reader-text"><?php
                        /* translators: 1: languages with a navbar menu, 2: languages of the site */
                        echo esc_html(sprintf(__('%1$d of %2$d languages have a menu', 'spoko-headless-rest-api'), $mapped, $total));
                        ?></span></span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        </nav>
        <?php
    }

    private static function renderFeaturesTab(): void
    {
        self::openForm('spoko_rest_features');
        ?>
            <section class="card" aria-labelledby="spoko-rest-rest">
                <div class="card-head">
                    <h2 id="spoko-rest-rest"><?php esc_html_e('REST API', 'spoko-headless-rest-api'); ?></h2>
                    <p class="lede"><?php esc_html_e('Routes and fields the plugin adds for a headless frontend.', 'spoko-headless-rest-api'); ?></p>
                </div>
                <?php
                self::checkRow('spoko_rest_related_posts_enabled', true, __('Related Posts', 'spoko-headless-rest-api'),
                    __('Enable Related Posts endpoint', 'spoko-headless-rest-api'), self::routeCode('posts/{post_id}/related'));
                self::checkRow('spoko_rest_toc_enabled', true, __('Table of Contents', 'spoko-headless-rest-api'),
                    __('Enable Table of Contents endpoint', 'spoko-headless-rest-api'),
                    self::routeCode('posts/{post_id}/toc') . '<br>' . self::routeCode('pages/{post_id}/toc'));
                self::checkRow('spoko_rest_page_excerpt_enabled', true, __('Page Excerpts', 'spoko-headless-rest-api'),
                    __('Enable excerpts for pages', 'spoko-headless-rest-api'),
                    esc_html__('Adds excerpt support for pages in admin panel and REST API', 'spoko-headless-rest-api'));
                self::checkRow('spoko_rest_relative_urls_enabled', true, __('Relative URLs', 'spoko-headless-rest-api'),
                    __('Convert URLs to relative format', 'spoko-headless-rest-api'),
                    esc_html__('Make all URLs relative instead of absolute in taxonomy responses', 'spoko-headless-rest-api'));
                self::checkRow('spoko_rest_post_counters_enabled', true, __('Post Counters', 'spoko-headless-rest-api'),
                    __('Enable recursive post counting for categories', 'spoko-headless-rest-api'),
                    sprintf(
                        /* translators: %s: the REST field name total_count */
                        esc_html__('Adds %s field to category responses with post count including all descendants', 'spoko-headless-rest-api'),
                        '<code>total_count</code>'
                    ));
                ?>
            </section>

            <section class="card" aria-labelledby="spoko-rest-comments">
                <div class="card-head"><h2 id="spoko-rest-comments"><?php esc_html_e('Comments', 'spoko-headless-rest-api'); ?></h2></div>
                <?php
                self::checkRow('spoko_rest_anonymous_comments_enabled', false, __('Anonymous Comments', 'spoko-headless-rest-api'),
                    __('Allow anonymous comments via REST API', 'spoko-headless-rest-api'),
                    esc_html__('Enable posting comments without authentication through the REST API', 'spoko-headless-rest-api'));
                self::checkRow('spoko_rest_comment_notifications_enabled', false, __('Comment Notifications', 'spoko-headless-rest-api'),
                    __('Email notifications for new comments', 'spoko-headless-rest-api'),
                    esc_html__('Send email notifications to moderators when comments are created via REST API', 'spoko-headless-rest-api'));
                ?>
            </section>
        <?php
        self::closeForm(__('Saves REST API and Comments together.', 'spoko-headless-rest-api'));
    }

    private static function renderMenusTab(): void
    {
        $menus = MenusEndpoint::getMenusForSelect();
        self::openForm('spoko_rest_menus');
        ?>
            <section class="card" aria-labelledby="spoko-rest-menus">
                <div class="card-head">
                    <h2 id="spoko-rest-menus"><?php esc_html_e('Navigation Menus', 'spoko-headless-rest-api'); ?></h2>
                    <p class="lede">
                        <?php esc_html_e('Configure REST API endpoints for navigation menus. Select which WordPress menu should be served for each language.', 'spoko-headless-rest-api'); ?>
                        <?php
                        if (function_exists('pll_languages_list')) {
                            esc_html_e('There is one row per Polylang language; a language added in Polylang gets its row here.', 'spoko-headless-rest-api');
                        } else {
                            esc_html_e('Without Polylang the site language has a row, plus any language that already has a menu. Choose "— Select menu —" to remove one.', 'spoko-headless-rest-api');
                        }
                        ?>
                    </p>
                </div>

                <?php
                self::checkRow('spoko_rest_menus_enabled', true, __('Menus Endpoint', 'spoko-headless-rest-api'),
                    __('Enable navigation menus REST API', 'spoko-headless-rest-api'), self::routeCode('navbar/{lang}'));

                foreach (MenusEndpoint::languageNames() as $lang => $name):
                    $id = 'spoko-rest-navbar-' . $lang;
                    $selected = (string) (MenusEndpoint::configuredMenuId($lang) ?: '');
                    ?>
                    <div class="setting">
                        <h3><label for="<?php echo esc_attr($id); ?>"><?php
                            /* translators: %s: language name, e.g. Polski, or a language slug in capitals, e.g. EN */
                            echo esc_html(sprintf(__('Menu: %s', 'spoko-headless-rest-api'), $name));
                        ?></label></h3>
                        <div class="setting-body">
                            <select name="<?php echo esc_attr(MenusEndpoint::OPTION_NAVBAR . '[' . $lang . ']'); ?>" id="<?php echo esc_attr($id); ?>" class="menu-select" aria-describedby="<?php echo esc_attr($id); ?>-desc">
                                <?php foreach ($menus as $menuId => $menuName): ?>
                                    <option value="<?php echo esc_attr((string) $menuId); ?>" <?php selected($selected, (string) $menuId); ?>><?php echo esc_html($menuName); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="desc" id="<?php echo esc_attr($id); ?>-desc"><?php
                                self::printHtml(sprintf(
                                    /* translators: %s: REST route, e.g. https://example.com/wp-json/spoko/v1/navbar/en */
                                    esc_html__('Menu served at %s', 'spoko-headless-rest-api'),
                                    self::routeCode('navbar/' . $lang)
                                ));
                            ?></p>
                        </div>
                    </div>
                <?php endforeach; ?>

                <div class="setting">
                    <h3><?php esc_html_e('Additional Endpoints', 'spoko-headless-rest-api'); ?></h3>
                    <div class="setting-body">
                        <ul class="list">
                            <li><?php self::printHtml(self::routeCode('menus')); ?> - <?php esc_html_e('List all menus', 'spoko-headless-rest-api'); ?></li>
                            <li><?php self::printHtml(self::routeCode('menus/{slug}')); ?> - <?php esc_html_e('Get any menu by slug', 'spoko-headless-rest-api'); ?></li>
                        </ul>
                    </div>
                </div>
            </section>
        <?php
        self::closeForm(__('Saves the endpoint switch and every language row.', 'spoko-headless-rest-api'));
    }

    private static function renderHeadlessTab(): void
    {
        self::openForm('spoko_rest_headless');
        ?>
            <section class="card" aria-labelledby="spoko-rest-headless">
                <div class="card-head">
                    <h2 id="spoko-rest-headless"><?php esc_html_e('Headless Mode', 'spoko-headless-rest-api'); ?></h2>
                    <p class="lede"><?php esc_html_e('Configure headless WordPress mode. When enabled, the WordPress frontend is disabled and all visitors are redirected to your headless frontend application.', 'spoko-headless-rest-api'); ?></p>
                </div>

                <?php
                self::checkRow('spoko_rest_headless_mode_enabled', false, __('Redirect', 'spoko-headless-rest-api'),
                    __('Enable headless mode', 'spoko-headless-rest-api'),
                    esc_html__('When enabled, visitors will be redirected to your headless frontend. Admins and editors can still access WordPress admin.', 'spoko-headless-rest-api'));
                ?>

                <div class="setting">
                    <h3><label for="spoko-rest-headless-client-url"><?php esc_html_e('Headless Frontend URL', 'spoko-headless-rest-api'); ?></label></h3>
                    <div class="setting-body">
                        <input type="url" class="input" id="spoko-rest-headless-client-url" name="spoko_rest_headless_client_url"
                            value="<?php echo esc_attr(get_option('spoko_rest_headless_client_url', '')); ?>"
                            placeholder="https://example.com" aria-describedby="spoko-rest-headless-client-url-desc">
                        <p class="desc" id="spoko-rest-headless-client-url-desc">
                            <?php esc_html_e('The URL of your headless frontend application. Visitors will be redirected here with a 301 permanent redirect.', 'spoko-headless-rest-api'); ?>
                            <?php
                            self::printHtml(sprintf(
                                /* translators: 1: a request path, e.g. /blog/post-slug; 2: the same path on the frontend, e.g. https://example.com/blog/post-slug */
                                esc_html__('URL paths are preserved (e.g., %1$s redirects to %2$s)', 'spoko-headless-rest-api'),
                                '<code>/blog/post-slug</code>',
                                '<code>https://example.com/blog/post-slug</code>'
                            ));
                            ?>
                        </p>
                    </div>
                </div>

                <div class="setting">
                    <h3><?php esc_html_e('What Still Works', 'spoko-headless-rest-api'); ?></h3>
                    <div class="setting-body">
                        <p class="desc"><?php esc_html_e('When headless mode is enabled, these features continue to work normally:', 'spoko-headless-rest-api'); ?></p>
                        <ul class="list desc">
                            <li>
                                <strong><?php esc_html_e('WordPress Admin', 'spoko-headless-rest-api'); ?></strong> -
                                <?php
                                self::printHtml(sprintf(
                                    /* translators: %s: the capability edit_posts */
                                    esc_html__('Accessible to users with %s capability', 'spoko-headless-rest-api'),
                                    '<code>edit_posts</code>'
                                ));
                                ?>
                            </li>
                            <li><strong><?php esc_html_e('REST API', 'spoko-headless-rest-api'); ?></strong> - <?php esc_html_e('All REST API endpoints remain accessible', 'spoko-headless-rest-api'); ?></li>
                            <li><strong><?php esc_html_e('GraphQL', 'spoko-headless-rest-api'); ?></strong> - <?php esc_html_e('GraphQL endpoints continue to work', 'spoko-headless-rest-api'); ?></li>
                            <li><strong><?php esc_html_e('WP-CLI', 'spoko-headless-rest-api'); ?></strong> - <?php esc_html_e('Command line access unaffected', 'spoko-headless-rest-api'); ?></li>
                            <li><strong><?php esc_html_e('CRON Jobs', 'spoko-headless-rest-api'); ?></strong> - <?php esc_html_e('Scheduled tasks run normally', 'spoko-headless-rest-api'); ?></li>
                        </ul>
                    </div>
                </div>
            </section>
        <?php
        self::closeForm(__('Saves the switch and the frontend URL.', 'spoko-headless-rest-api'));
    }

    private static function renderPopularTab(): void
    {
        $constant = GA4Client::CREDENTIALS_CONSTANT;
        $fromConfig = defined($constant);
        $savedCredentials = GA4Client::credentialsSource()['json'];
        $account = null;
        if ($savedCredentials !== '') {
            $decoded = json_decode($savedCredentials, true);
            $account = $decoded['client_email'] ?? __('Unknown', 'spoko-headless-rest-api');
        }
        $constantCode = '<code>' . esc_html($constant) . '</code>';
        self::openForm('spoko_rest_ga4');
        ?>
            <section class="card" aria-labelledby="spoko-rest-ga4">
                <div class="card-head">
                    <h2 id="spoko-rest-ga4"><?php esc_html_e('GA4 Popular Posts', 'spoko-headless-rest-api'); ?></h2>
                    <p class="lede"><?php esc_html_e('Configure Google Analytics 4 integration to serve popular posts based on real pageview data. Requires a GA4 property with a Service Account that has Viewer access.', 'spoko-headless-rest-api'); ?></p>
                </div>

                <?php
                self::checkRow('spoko_rest_ga4_popular_enabled', false, __('Popular Posts', 'spoko-headless-rest-api'),
                    __('Enable popular posts endpoint', 'spoko-headless-rest-api'), self::routeCode('posts/popular'));
                ?>

                <div class="setting">
                    <h3><label for="spoko-rest-ga4-property-id"><?php esc_html_e('GA4 Property ID', 'spoko-headless-rest-api'); ?></label></h3>
                    <div class="setting-body">
                        <input type="text" class="input" id="spoko-rest-ga4-property-id" name="spoko_rest_ga4_property_id"
                            value="<?php echo esc_attr(get_option('spoko_rest_ga4_property_id', '')); ?>"
                            placeholder="123456789" pattern="[0-9]+" inputmode="numeric"
                            title="<?php esc_attr_e('Property ID should contain only numbers', 'spoko-headless-rest-api'); ?>"
                            aria-describedby="spoko-rest-ga4-property-id-desc">
                        <p class="desc" id="spoko-rest-ga4-property-id-desc"><?php esc_html_e('Find this in GA4: Admin → Property Settings → Property ID (numeric only, without "G-" prefix)', 'spoko-headless-rest-api'); ?></p>
                    </div>
                </div>

                <div class="setting">
                    <h3><?php if (!$fromConfig): ?><label for="spoko-rest-ga4-credentials"><?php endif; ?><?php esc_html_e('Service Account Credentials', 'spoko-headless-rest-api'); ?><?php if (!$fromConfig): ?></label><?php endif; ?></h3>
                    <div class="setting-body">
                        <?php if (!$fromConfig): ?>
                            <textarea name="spoko_rest_ga4_credentials" id="spoko-rest-ga4-credentials" rows="6" class="input" autocomplete="off"
                                placeholder='{"type": "service_account", "client_email": "...", "private_key": "..."}'></textarea>
                        <?php endif; ?>
                        <?php if ($account): ?>
                            <div class="notice notice-success ok inline inset">
                                <?php self::printIcon(false); ?>
                                <p>
                                    <?php
                                    $email = '<strong>' . esc_html($account) . '</strong>';
                                    self::printHtml($fromConfig
                                        ? sprintf(
                                            /* translators: 1: the constant name, SPOKO_REST_GA4_CREDENTIALS; 2: the service account e-mail */
                                            esc_html__('Credentials loaded from the %1$s constant in wp-config.php for: %2$s', 'spoko-headless-rest-api'),
                                            $constantCode,
                                            $email
                                        )
                                        : sprintf(
                                            /* translators: %s: the service account e-mail */
                                            esc_html__('Credentials configured for: %s', 'spoko-headless-rest-api'),
                                            $email
                                        ));
                                    ?>
                                    <br>
                                    <?php
                                    echo esc_html($fromConfig
                                        ? __('Any key saved on this page is ignored while the constant is defined.', 'spoko-headless-rest-api')
                                        : __('Leave empty to keep existing credentials, or paste new JSON to replace.', 'spoko-headless-rest-api'));
                                    ?>
                                </p>
                            </div>
                        <?php else: ?>
                            <div class="notice notice-warning warn inline inset">
                                <?php self::printIcon(true); ?>
                                <p>
                                    <?php esc_html_e('No credentials configured.', 'spoko-headless-rest-api'); ?>
                                    <?php
                                    if ($fromConfig) {
                                        self::printHtml(sprintf(
                                            /* translators: %s: the constant name, SPOKO_REST_GA4_CREDENTIALS */
                                            esc_html__('%s is defined, but its file is missing or unreadable.', 'spoko-headless-rest-api'),
                                            $constantCode
                                        ));
                                    }
                                    ?>
                                </p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="setting">
                    <h3><label for="spoko-rest-ga4-cache-hours"><?php esc_html_e('Cache Duration', 'spoko-headless-rest-api'); ?></label></h3>
                    <div class="setting-body">
                        <input type="number" class="input short" id="spoko-rest-ga4-cache-hours" name="spoko_rest_ga4_cache_hours"
                            value="<?php echo esc_attr(get_option('spoko_rest_ga4_cache_hours', '6')); ?>"
                            min="1" max="24" aria-describedby="spoko-rest-ga4-cache-hours-desc"><?php esc_html_e('hours', 'spoko-headless-rest-api'); ?>
                        <p class="desc" id="spoko-rest-ga4-cache-hours-desc"><?php esc_html_e('How long to cache GA4 data (1-24 hours). Longer = fewer API calls, but less fresh data.', 'spoko-headless-rest-api'); ?></p>
                    </div>
                </div>
            </section>

            <section class="card" aria-labelledby="spoko-rest-ga4-setup">
                <div class="card-head"><h2 id="spoko-rest-ga4-setup"><?php esc_html_e('Setup instructions', 'spoko-headless-rest-api'); ?></h2></div>
                <div class="card-body">
                    <ol class="steps">
                        <li><?php
                            self::printHtml(sprintf(
                                /* translators: %s: link to the Service Accounts page of the Google Cloud Console */
                                esc_html__('Go to %s', 'spoko-headless-rest-api'),
                                '<a href="https://console.cloud.google.com/iam-admin/serviceaccounts" target="_blank" rel="noopener">'
                                    . esc_html__('Google Cloud Console → Service Accounts', 'spoko-headless-rest-api') . '</a>'
                            ));
                        ?></li>
                        <li><?php esc_html_e('Create a new Service Account (or use existing)', 'spoko-headless-rest-api'); ?></li>
                        <li><?php esc_html_e('Create a JSON key and download it', 'spoko-headless-rest-api'); ?></li>
                        <li><?php esc_html_e('In GA4 Admin, add the service account email as a Viewer', 'spoko-headless-rest-api'); ?></li>
                        <li>
                            <?php esc_html_e('Paste the entire JSON contents above, or (recommended, keeps the private key out of the database) add to wp-config.php:', 'spoko-headless-rest-api'); ?><br>
                            <code>define('SPOKO_REST_GA4_CREDENTIALS', '/path/outside/web-root/ga4-service-account.json');</code><br>
                            <?php esc_html_e('The constant can also hold the JSON itself.', 'spoko-headless-rest-api'); ?>
                        </li>
                    </ol>
                </div>
                <div class="setting">
                    <h3><?php esc_html_e('API Parameters', 'spoko-headless-rest-api'); ?></h3>
                    <div class="setting-body">
                        <p class="desc"><?php esc_html_e('The endpoint accepts the following query parameters:', 'spoko-headless-rest-api'); ?></p>
                        <ul class="list desc">
                            <li><code>?limit=12</code> - <?php esc_html_e('Number of posts (1-50, default: 12)', 'spoko-headless-rest-api'); ?></li>
                            <li><code>?period=30d</code> - <?php esc_html_e('Time range: 7d, 14d, 30d, 90d', 'spoko-headless-rest-api'); ?></li>
                            <li><code>?lang=en</code> - <?php esc_html_e('Filter by language (requires Polylang)', 'spoko-headless-rest-api'); ?></li>
                        </ul>
                    </div>
                </div>
            </section>
        <?php
        self::closeForm(__('A key field left empty keeps the saved key.', 'spoko-headless-rest-api'));
    }

    private static function renderHeadlinesTab(): void
    {
        $types = [
            'spoko_rest_headlines_posts_enabled' => __('Posts', 'spoko-headless-rest-api'),
            'spoko_rest_headlines_pages_enabled' => __('Pages', 'spoko-headless-rest-api'),
            'spoko_rest_headlines_categories_enabled' => __('Categories', 'spoko-headless-rest-api'),
            'spoko_rest_headlines_post_tags_enabled' => __('Tags', 'spoko-headless-rest-api'),
        ];
        self::openForm('spoko_rest_headlines');
        ?>
            <section class="card" aria-labelledby="spoko-rest-headlines">
                <div class="card-head">
                    <h2 id="spoko-rest-headlines"><?php esc_html_e('Formatted Headlines', 'spoko-headless-rest-api'); ?></h2>
                    <p class="lede"><?php esc_html_e('Configure where formatted headlines should appear in your posts, pages and categories.', 'spoko-headless-rest-api'); ?></p>
                </div>

                <div class="setting" role="group" aria-labelledby="spoko-rest-headlines-for">
                    <h3 id="spoko-rest-headlines-for"><?php esc_html_e('Enable For', 'spoko-headless-rest-api'); ?></h3>
                    <div class="setting-body">
                        <?php foreach ($types as $option => $label): ?>
                            <label class="check">
                                <input type="checkbox" name="<?php echo esc_attr($option); ?>" value="1" <?php checked('1', get_option($option, '1')); ?>>
                                <span><?php echo esc_html($label); ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="setting">
                    <h3><?php esc_html_e('Allowed HTML Tags', 'spoko-headless-rest-api'); ?></h3>
                    <div class="setting-body">
                        <code>b, strong, br, span, sub, sup, small, em, i, mark, nobr</code>
                        <p class="desc"><?php esc_html_e('These tags can be used in formatted headlines with CSS classes.', 'spoko-headless-rest-api'); ?></p>
                    </div>
                </div>
            </section>
        <?php
        self::closeForm(__('Saves where the headline field appears.', 'spoko-headless-rest-api'));
    }

    /**
     * @param array<string, mixed> $stats TranslationCache::getStats().
     */
    private static function renderCacheTab(array $stats): void
    {
        $rows = [__('Cache Type', 'spoko-headless-rest-api') => $stats['using_redis'] ? 'Redis' : __('Object Cache', 'spoko-headless-rest-api')];
        if ($stats['using_redis']) {
            $rows[__('Redis Version', 'spoko-headless-rest-api')] = (string) $stats['redis_version'];
            $rows[__('Memory Used', 'spoko-headless-rest-api')] = (string) $stats['redis_memory_used'];
            $rows[__('Cache Hits', 'spoko-headless-rest-api')] = number_format_i18n((float) $stats['redis_hits']);
            $rows[__('Cache Misses', 'spoko-headless-rest-api')] = number_format_i18n((float) $stats['redis_misses']);
        }
        $rows[__('Cache Group', 'spoko-headless-rest-api')] = (string) $stats['group'];
        $rows[__('Cache Lifetime', 'spoko-headless-rest-api')] = (string) $stats['expire_time'];
        $rows[__('Last Cleared', 'spoko-headless-rest-api')] = $stats['last_cleared'] ? (string) $stats['last_cleared'] : __('Never', 'spoko-headless-rest-api');
        ?>
        <div class="panel">
            <section class="card" aria-labelledby="spoko-rest-cache">
                <div class="card-head">
                    <h2 id="spoko-rest-cache"><?php esc_html_e('Cache Statistics', 'spoko-headless-rest-api'); ?></h2>
                </div>
                <?php foreach ($rows as $label => $value): ?>
                    <div class="setting">
                        <h3><?php echo esc_html($label); ?></h3>
                        <div class="setting-body"><span class="value"><?php echo esc_html($value); ?></span></div>
                    </div>
                <?php endforeach; ?>
                <div class="setting">
                    <h3><?php esc_html_e('Cache Management', 'spoko-headless-rest-api'); ?></h3>
                    <div class="setting-body">
                        <form method="post">
                            <?php wp_nonce_field(self::NONCE_CACHE); ?>
                            <input type="hidden" name="clear_cache" value="1">
                            <?php submit_button(__('Clear Cache', 'spoko-headless-rest-api'), 'secondary', 'clear_cache', false); ?>
                        </form>
                        <p class="desc"><?php esc_html_e('Clear the REST API translations cache to force fresh data to be loaded.', 'spoko-headless-rest-api'); ?></p>
                    </div>
                </div>
            </section>

            <?php if (function_exists('pll_get_term_translations')): ?>
                <section class="card" aria-labelledby="spoko-rest-category-images">
                    <div class="card-head">
                        <h2 id="spoko-rest-category-images"><?php esc_html_e('Category Featured Images', 'spoko-headless-rest-api'); ?></h2>
                        <p class="lede"><?php esc_html_e('Sync featured images across all category translations. When you add an image to a category, it should automatically sync to all language versions. Use this button to manually sync existing images.', 'spoko-headless-rest-api'); ?></p>
                    </div>
                    <div class="card-body">
                        <form method="post">
                            <?php wp_nonce_field(self::NONCE_CATEGORY_IMAGES); ?>
                            <input type="hidden" name="sync_category_images" value="1">
                            <?php submit_button(__('Sync Category Images', 'spoko-headless-rest-api'), 'secondary', 'sync_category_images_btn', false); ?>
                        </form>
                        <p>
                            <a href="<?php echo esc_url(CategoryFeaturedImage::forceSyncCheckUrl()); ?>"><?php esc_html_e('Check categories for unsynced images again', 'spoko-headless-rest-api'); ?></a>
                        </p>
                    </div>
                </section>
            <?php endif; ?>
        </div>
        <?php
    }
}
