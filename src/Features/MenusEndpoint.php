<?php
declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features;

defined('ABSPATH') || exit;

use Spoko\EnhancedRestAPI\Helpers\PostAccess;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

/**
 * REST API endpoints for WordPress navigation menus
 * Supports multilingual menus with configurable menu-per-language mapping
 *
 * Endpoints:
 * - GET /wp-json/spoko/v1/navbar/{lang} - Get navbar menu for a language of the site (see languages())
 * - GET /wp-json/spoko/v1/menus - List menus: all of them for users who can edit_theme_options,
 *   only the navbar menus mapped in the settings for everyone else
 * - GET /wp-json/spoko/v1/menus/{slug} - Get one of those menus, by slug or ID, with its items
 */
class MenusEndpoint
{
    private const REST_NAMESPACE = 'spoko/v1';
    private const OPTION_ENABLED = 'spoko_rest_menus_enabled';

    /** Language slug => nav menu term ID, e.g. ['pl' => 12, 'en' => 15]. */
    public const OPTION_NAVBAR = 'spoko_rest_menus_navbar';

    /**
     * The per-language options of 1.x, holding a menu slug. Copied into OPTION_NAVBAR on upgrade and
     * still read for a language the map lacks; saving the settings deletes them. Drop the fallback
     * in the next minor version.
     */
    private const LEGACY_OPTIONS = [
        'pl' => 'spoko_rest_menus_navbar_pl',
        'en' => 'spoko_rest_menus_navbar_en',
    ];

    /** Languages whose 1.x option sanitizeNavbarMenus() deleted in this request. */
    private static array $deletedLegacy = [];

    public function registerRestRoutes(): void
    {
        if (!get_option(self::OPTION_ENABLED, true)) {
            return;
        }

        // GET /navbar/{lang} - Get navbar menu for a language; the slug is checked in the callback,
        // so a language the site does not have gets a 404 rather than a 400.
        register_rest_route(self::REST_NAMESPACE, '/navbar/(?P<lang>[a-zA-Z0-9_-]+)', [
            'methods' => 'GET',
            'callback' => [$this, 'getNavbarMenu'],
            // Public and read-only: the site's navigation. Guests get only the menus mapped as
            // navigation (guestMenus()), without items that link to posts they may not read.
            'permission_callback' => '__return_true',
            'args' => [
                'lang' => [
                    'required' => true,
                    'type' => 'string',
                    'description' => 'Language slug, e.g. en: a Polylang language, or the site language without Polylang'
                ]
            ]
        ]);

        // GET /menus - List menus (all for theme editors, the mapped navbar menus for guests)
        register_rest_route(self::REST_NAMESPACE, '/menus', [
            'methods' => 'GET',
            'callback' => [$this, 'getAllMenus'],
            // Public and read-only, as the navbar route above.
            'permission_callback' => '__return_true'
        ]);

        // GET /menus/{slug} - Get specific menu by slug or ID
        register_rest_route(self::REST_NAMESPACE, '/menus/(?P<slug>[a-zA-Z0-9_-]+)', [
            'methods' => 'GET',
            'callback' => [$this, 'getMenu'],
            // Public and read-only, as the navbar route above.
            'permission_callback' => '__return_true',
            'args' => [
                'slug' => [
                    'required' => true,
                    'type' => 'string',
                    'description' => 'Menu slug or ID'
                ]
            ]
        ]);
    }

    /**
     * Get navbar menu for specific language based on admin configuration
     */
    public function getNavbarMenu(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $lang = (string) $request->get_param('lang');

        if (!in_array($lang, self::languages(), true)) {
            return new WP_Error(
                'language_not_found',
                sprintf('Language "%s" is not configured on this site', $lang),
                ['status' => 404]
            );
        }

        // Configured menu (term ID, or a slug from the 1.x options) for this language
        $menu_slug = self::getConfiguredMenu($lang);

        if (empty($menu_slug)) {
            return new WP_Error(
                'menu_not_configured',
                sprintf('Navbar menu for language "%s" is not configured', $lang),
                ['status' => 404]
            );
        }

        $menu = wp_get_nav_menu_object($menu_slug);

        if (!$menu) {
            return new WP_Error(
                'menu_not_found',
                sprintf('Configured menu "%s" for language "%s" not found', $menu_slug, $lang),
                ['status' => 404]
            );
        }

        return new WP_REST_Response($this->formatMenuResponse($menu, $lang), 200);
    }

    /**
     * The menus a guest may see, or null for theme editors, who see every menu. Guests get only what
     * the frontend needs: the menus mapped to the navbar in the settings (term IDs from the map, slugs
     * from the 1.x options), for languages the site still has.
     *
     * @return array<string, int|string>|null
     */
    private static function guestMenus(): ?array
    {
        if (current_user_can('edit_theme_options')) {
            return null;
        }

        return array_intersect_key(self::configuredMenus(), array_flip(self::languages()));
    }

    /**
     * @param array<string, int|string>|null $mapped guestMenus().
     */
    private static function isVisible(object $menu, ?array $mapped): bool
    {
        return $mapped === null || in_array((int) $menu->term_id, $mapped, true) || in_array($menu->slug, $mapped, true);
    }

    /**
     * Get all registered navigation menus
     */
    public function getAllMenus(WP_REST_Request $request): WP_REST_Response
    {
        $mapped = self::guestMenus();
        $menus = array_values(array_filter(wp_get_nav_menus(), fn($menu) => self::isVisible($menu, $mapped)));

        $response = array_map(fn($menu) => [
            'term_id' => $menu->term_id,
            'name' => $menu->name,
            'slug' => $menu->slug,
            'description' => $menu->description,
            'count' => $menu->count
        ], $menus);

        return new WP_REST_Response($response, 200);
    }

    /**
     * Get specific menu by slug or ID with all items
     */
    public function getMenu(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $slug = $request->get_param('slug');
        $menu = wp_get_nav_menu_object($slug);

        // The same menus as the list: an unmapped menu looks missing to guests.
        if (!$menu || !self::isVisible($menu, self::guestMenus())) {
            return new WP_Error(
                'menu_not_found',
                sprintf('Menu "%s" not found', $slug),
                ['status' => 404]
            );
        }

        return new WP_REST_Response($this->formatMenuResponse($menu), 200);
    }

    /**
     * Format menu response with hierarchical items
     */
    private function formatMenuResponse(object $menu, ?string $lang = null): array
    {
        $menu_items = wp_get_nav_menu_items($menu->term_id);

        $response = [
            'term_id' => $menu->term_id,
            'name' => $menu->name,
            'slug' => $menu->slug,
            'description' => $menu->description,
            'count' => $menu->count,
            'items' => $menu_items ? $this->buildHierarchy($menu_items) : []
        ];

        if ($lang) {
            $response['lang'] = $lang;
        }

        return $response;
    }

    /**
     * Build hierarchical menu structure with child_items
     */
    private function buildHierarchy(array $items): array
    {
        $items_by_id = [];
        $root_items = [];

        // An item that links to a post the visitor may not see (a draft, a private post) is left out;
        // its children move up like other orphans.
        $items = array_filter($items, static function ($item): bool {
            if ($item->type !== 'post_type') {
                return true;
            }
            $post = get_post($item->object_id);
            return $post && PostAccess::canSee($post);
        });

        // First pass: index all items and format them
        foreach ($items as $item) {
            $formatted = $this->formatMenuItem($item);
            $formatted['child_items'] = [];
            $items_by_id[$item->ID] = $formatted;
        }

        // Second pass: build hierarchy
        foreach ($items as $item) {
            $parent_id = (int) $item->menu_item_parent;

            if ($parent_id === 0) {
                $root_items[] = &$items_by_id[$item->ID];
            } elseif (isset($items_by_id[$parent_id])) {
                $items_by_id[$parent_id]['child_items'][] = &$items_by_id[$item->ID];
            } else {
                // Orphaned item - add to root
                $root_items[] = &$items_by_id[$item->ID];
            }
        }

        return $root_items;
    }

    /**
     * Format single menu item
     */
    private function formatMenuItem(object $item): array
    {
        $formatted = [
            'id' => $item->ID,
            'title' => $item->title,
            'url' => $item->url,
            'relative_url' => wp_make_link_relative($item->url),
            'target' => $item->target ?: '_self',
            'attr_title' => $item->attr_title,
            'description' => $item->description,
            'classes' => array_filter($item->classes),
            'xfn' => $item->xfn,
            'menu_order' => $item->menu_order,
            'object_type' => $item->type,
            'object' => $item->object,
            'object_id' => (int) $item->object_id
        ];

        // Add slug for posts/pages/taxonomies
        if (in_array($item->type, ['post_type', 'taxonomy'], true)) {
            $formatted['slug'] = $this->getObjectSlug($item);
        }

        $acf_fields = self::publicAcfFields((int) $item->ID);
        if ($acf_fields) {
            $formatted['acf'] = $acf_fields;
        }

        return $formatted;
    }

    /**
     * The ACF fields of a menu item that ACF itself would show in the REST API. The menu endpoints
     * are public, so they follow ACF's own rules: the REST API is on in ACF, the field group has
     * "Show in REST API" switched on, and the field type may appear there. ACF's REST format also
     * keeps user data and linked posts out (they come as IDs).
     *
     * Only ACF 5.11 and newer has these settings; an older version shows no fields.
     *
     * @return array<string, mixed>
     */
    private static function publicAcfFields(int $itemId): array
    {
        if (!function_exists('acf_format_value_for_rest') || !acf_get_setting('rest_api_enabled')) {
            return [];
        }

        $public = [];
        // Raw values (false): ACF formats them for REST below.
        foreach (get_field_objects($itemId, false) ?: [] as $name => $field) {
            $group = acf_get_field_group($field['parent']);
            $type = acf_get_field_type($field['type']);

            if (!empty($group['show_in_rest']) && !empty($type->show_in_rest)) {
                $public[$name] = acf_format_value_for_rest($field['value'], $itemId, $field, acf_get_setting('rest_api_format'));
            }
        }

        return $public;
    }

    /**
     * Get slug for linked object (post, page, term)
     */
    private function getObjectSlug(object $item): ?string
    {
        if ($item->type === 'post_type') {
            $post = get_post($item->object_id);
            return $post ? $post->post_name : null;
        }

        if ($item->type === 'taxonomy') {
            $term = get_term($item->object_id, $item->object);
            return ($term && !is_wp_error($term)) ? $term->slug : null;
        }

        return null;
    }

    /**
     * Get available menus for admin dropdown: term ID => name
     *
     * @return array<int|string, string>
     */
    public static function getMenusForSelect(): array
    {
        $options = ['' => __('— Select menu —', 'spoko-headless-rest-api')];

        foreach (wp_get_nav_menus() as $menu) {
            $options[(int) $menu->term_id] = $menu->name;
        }

        return $options;
    }

    /**
     * Language slugs the navbar route serves. With Polylang: its languages. Without it there is
     * nothing to check against, so: the site language (from the locale, `de_DE` gives `de`) plus
     * every language that already has a menu, e.g. `pl` and `en` kept from 1.x.
     *
     * @return string[]
     */
    public static function languages(): array
    {
        if (function_exists('pll_languages_list')) {
            return array_map('strval', (array) pll_languages_list(['fields' => 'slug']));
        }

        $site = strtolower(explode('_', get_locale())[0]);

        return array_values(array_unique([$site, ...array_map('strval', array_keys(self::configuredMenus()))]));
    }

    /**
     * Rows of the settings screen: language slug => name (Polylang's name, or the slug in capitals).
     *
     * @return array<string, string>
     */
    public static function languageNames(): array
    {
        $slugs = self::languages();
        $names = function_exists('pll_languages_list') ? (array) pll_languages_list(['fields' => 'name']) : [];

        return array_combine(
            $slugs,
            count($names) === count($slugs) ? array_map('strval', $names) : array_map('strtoupper', $slugs)
        );
    }

    /**
     * The navbar menus: language slug => menu term ID, or a menu slug for a language the map lacks
     * but a 1.x option still sets.
     *
     * @return array<string, int|string>
     */
    public static function configuredMenus(): array
    {
        $map = self::menuIds(get_option(self::OPTION_NAVBAR, []));

        foreach (self::LEGACY_OPTIONS as $lang => $option) {
            $legacy = (string) get_option($option, '');
            if (!isset($map[$lang]) && $legacy !== '') {
                $map[$lang] = $legacy;
            }
        }

        return $map;
    }

    /**
     * Configured menu for a language: a term ID, a slug from a 1.x option, or '' when none.
     */
    public static function getConfiguredMenu(string $lang): int|string
    {
        return self::configuredMenus()[$lang] ?? '';
    }

    /**
     * Term ID of the configured menu for a language, 0 when none or when its 1.x slug names no menu.
     * The settings screen selects by ID, so a menu still read from a 1.x option shows as chosen.
     */
    public static function configuredMenuId(string $lang): int
    {
        $menu = self::getConfiguredMenu($lang);

        return is_int($menu) ? $menu : self::menuIdFromSlug($menu);
    }

    /**
     * Sanitize callback of OPTION_NAVBAR (registered by the settings screen): the posted rows, language
     * slug => term ID, kept for the site's languages only, 0 for none dropped. The map then holds every
     * choice, so the 1.x options are deleted.
     *
     * WordPress runs this twice on the first save (update_option() falls through to add_option()). By
     * the second run the 1.x options are gone, and without Polylang languages() no longer lists their
     * languages, so the languages whose 1.x option this request deleted stay allowed.
     *
     * @param mixed $value
     * @return array<string, int>
     */
    public static function sanitizeNavbarMenus($value): array
    {
        $languages = self::languages();
        if (!function_exists('pll_languages_list')) {
            $languages = [...$languages, ...self::$deletedLegacy];
        }
        $map = array_intersect_key(self::menuIds($value), array_flip($languages));

        foreach (self::LEGACY_OPTIONS as $lang => $option) {
            if (get_option($option, '') !== '') {
                self::$deletedLegacy[] = $lang;
            }
            delete_option($option);
        }

        return $map;
    }

    /**
     * A stored or posted map with positive term IDs only.
     *
     * @param mixed $value
     * @return array<string, int>
     */
    private static function menuIds($value): array
    {
        return is_array($value) ? array_filter(array_map('absint', $value)) : [];
    }

    /**
     * Term ID of the menu a 1.x option names by slug, 0 when there is none.
     */
    private static function menuIdFromSlug(string $slug): int
    {
        $menu = $slug !== '' ? wp_get_nav_menu_object($slug) : false;

        return $menu ? (int) $menu->term_id : 0;
    }

    /**
     * Upgrade from 1.x: copy the per-language options into the map, when the map is still empty.
     * A slug that names no menu is not copied; the fallback in configuredMenus() keeps answering
     * for it exactly as 1.x did.
     */
    public static function migrateLegacyOptions(): void
    {
        if (get_option(self::OPTION_NAVBAR)) {
            return;
        }

        $map = [];
        foreach (self::LEGACY_OPTIONS as $lang => $option) {
            $map[$lang] = self::menuIdFromSlug((string) get_option($option, ''));
        }
        $map = array_filter($map);

        if ($map) {
            update_option(self::OPTION_NAVBAR, $map);
        }
    }
}
