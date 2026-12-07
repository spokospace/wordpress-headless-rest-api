<?php
/**
 * Tests for the navbar menus of any language (issue #9): the single option and the migration from the
 * 1.x options, the legacy fallback, unknown languages, a site without Polylang, and a third language
 * with Polylang. WordPress functions are stubbed (no WordPress or database needed). Polylang's
 * function is declared halfway, so the first half runs without Polylang and the second half with it.
 *
 * Run: php tests/navbar.php
 */

declare(strict_types=1);

namespace {
    const ABSPATH = __DIR__ . '/';

    // State the stubs read; each test sets what it needs.
    $GLOBALS['options'] = [];
    $GLOBALS['menus'] = [];
    $GLOBALS['items'] = [];
    $GLOBALS['locale'] = 'en_US';
    $GLOBALS['can'] = [];
    $GLOBALS['routes'] = [];
    $GLOBALS['pll'] = [];

    function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
    function update_option($name, $value, $autoload = null) { $GLOBALS['options'][$name] = $value; return true; }
    function delete_option($name) { unset($GLOBALS['options'][$name]); return true; }
    function get_locale() { return $GLOBALS['locale']; }
    function current_user_can($cap) { return in_array($cap, $GLOBALS['can'], true); }
    function __($text, $domain = 'default') { return $text; }
    function absint($value) { return abs((int) $value); }
    function register_rest_route($namespace, $route, $args) { $GLOBALS['routes'][$namespace . $route] = $args; }
    function wp_get_nav_menus() { return array_values($GLOBALS['menus']); }
    function wp_get_nav_menu_object($ref) {
        foreach ($GLOBALS['menus'] as $menu) {
            if ((is_int($ref) && $menu->term_id === $ref) || $menu->slug === $ref) {
                return $menu;
            }
        }
        return false;
    }
    function wp_get_nav_menu_items($id) { return $GLOBALS['items'][$id] ?? []; }
    function wp_make_link_relative($link) { return preg_replace('|^(https?:)?//[^/]+(/?.*)|i', '$2', $link); }

    class WP_REST_Request {
        public function __construct(private array $params = []) {}
        public function get_param($name) { return $this->params[$name] ?? null; }
    }
    class WP_REST_Response { public function __construct(public $data = null, public $status = 200) {} }
    class WP_Error {
        public function __construct(public $code = '', public $message = '', public $data = []) {}
    }

    require dirname(__DIR__) . '/src/Features/MenusEndpoint.php';

    $pass = 0;
    $fail = 0;
    function check(string $name, bool $ok): void
    {
        global $pass, $fail;
        echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
        $ok ? $pass++ : $fail++;
    }
    function menu(int $id, string $slug, string $name): void
    {
        $GLOBALS['menus'][$id] = (object) ['term_id' => $id, 'name' => $name, 'slug' => $slug, 'description' => '', 'count' => 1];
        $GLOBALS['items'][$id] = [(object) [
            'ID' => $id * 100, 'title' => "Home $name", 'url' => "https://blog.example/$slug/", 'target' => '',
            'attr_title' => '', 'description' => '', 'classes' => [''], 'xfn' => '', 'menu_order' => 1,
            'type' => 'custom', 'object' => 'custom', 'object_id' => $id * 100, 'menu_item_parent' => '0',
        ]];
    }
    /**
     * GET /navbar/{lang} as a JSON string (what the client gets), or the error code and status.
     */
    function navbar(string $lang): string
    {
        $result = (new Spoko\EnhancedRestAPI\Features\MenusEndpoint())->getNavbarMenu(new WP_REST_Request(['lang' => $lang]));
        return $result instanceof WP_Error
            ? $result->data['status'] . ' ' . $result->code . ': ' . $result->message
            : json_encode($result->data);
    }
    /**
     * Save the navbar rows as options.php does: update_option() sanitizes, and on the first save
     * add_option() sanitizes the result again.
     */
    function saveNavbar(array $posted): void
    {
        $first = !array_key_exists('spoko_rest_menus_navbar', $GLOBALS['options']);
        $value = Spoko\EnhancedRestAPI\Features\MenusEndpoint::sanitizeNavbarMenus($posted);
        if ($first) {
            $value = Spoko\EnhancedRestAPI\Features\MenusEndpoint::sanitizeNavbarMenus($value);
        }
        $GLOBALS['options']['spoko_rest_menus_navbar'] = $value;
    }
    function guestMenus(): array
    {
        $GLOBALS['can'] = [];
        return array_column((new Spoko\EnhancedRestAPI\Features\MenusEndpoint())->getAllMenus(new WP_REST_Request())->data, 'slug');
    }
}

namespace Spoko\EnhancedRestAPI\Tests\WithoutPolylang {
    use Spoko\EnhancedRestAPI\Features\MenusEndpoint;

    menu(1, 'menu-pl', 'Menu PL');
    menu(2, 'menu-en', 'Menu EN');
    menu(3, 'menu-de', 'Menu DE');
    menu(4, 'internal', 'Internal');

    // The route takes any slug; the language is checked in the callback (404, not 400).
    $GLOBALS['options'] = ['spoko_rest_menus_enabled' => '1'];
    (new MenusEndpoint())->registerRestRoutes();
    $route = array_key_first($GLOBALS['routes']);
    $regex = '#^' . substr($route, strlen('spoko/v1')) . '$#';
    check('route: /navbar/{lang} has no enum', !isset($GLOBALS['routes'][$route]['args']['lang']['enum']));
    check('route: matches pl, en, de and pt-br', preg_match($regex, '/navbar/pl') && preg_match($regex, '/navbar/de')
        && preg_match($regex, '/navbar/pt-br'));
    check('route: does not match a slash or <script>', !preg_match($regex, '/navbar/a/b') && !preg_match($regex, '/navbar/<script>'));

    // 1.x sites: only the legacy options. The fallback answers before the migration ran.
    $GLOBALS['options'] = ['spoko_rest_menus_navbar_pl' => 'menu-pl', 'spoko_rest_menus_navbar_en' => 'menu-en'];
    $before = ['pl' => navbar('pl'), 'en' => navbar('en'), 'menus' => guestMenus()];
    check('legacy fallback: navbar/pl serves the 1.x menu', str_contains($before['pl'], '"slug":"menu-pl"') && str_ends_with($before['pl'], '"lang":"pl"}'));
    check('legacy fallback: navbar/en serves the 1.x menu', str_contains($before['en'], '"slug":"menu-en"'));
    check('legacy fallback: the settings screen selects the 1.x menu by its ID', MenusEndpoint::configuredMenuId('pl') === 1
        && MenusEndpoint::configuredMenuId('en') === 2 && MenusEndpoint::configuredMenuId('de') === 0);

    // Migration: the map gets the term IDs; the responses stay byte for byte the same.
    MenusEndpoint::migrateLegacyOptions();
    check('migration: the map holds the term IDs', ($GLOBALS['options']['spoko_rest_menus_navbar'] ?? null) === ['pl' => 1, 'en' => 2]);
    check('migration: the legacy options stay (fallback, downgrade)', isset($GLOBALS['options']['spoko_rest_menus_navbar_pl']));
    check('migration: navbar/pl identical', navbar('pl') === $before['pl']);
    check('migration: navbar/en identical', navbar('en') === $before['en']);
    check('migration: guests get the same /menus list', guestMenus() === $before['menus'] && $before['menus'] === ['menu-pl', 'menu-en']);

    // The map wins over the legacy options once it exists.
    $GLOBALS['options']['spoko_rest_menus_navbar'] = ['pl' => 3, 'en' => 2];
    MenusEndpoint::migrateLegacyOptions();
    check('migration: a map that exists is not overwritten', $GLOBALS['options']['spoko_rest_menus_navbar'] === ['pl' => 3, 'en' => 2]);
    check('the map wins over a legacy option', str_contains(navbar('pl'), '"slug":"menu-de"'));

    // A legacy slug that names no menu is not migrated; the fallback answers it as 1.x did.
    $GLOBALS['options'] = ['spoko_rest_menus_navbar_pl' => 'gone', 'spoko_rest_menus_navbar_en' => 'menu-en'];
    $gone = navbar('pl');
    MenusEndpoint::migrateLegacyOptions();
    check('migration: a missing menu is not copied', $GLOBALS['options']['spoko_rest_menus_navbar'] === ['en' => 2]);
    check('legacy fallback: the missing menu keeps its 1.x error', navbar('pl') === $gone
        && $gone === '404 menu_not_found: Configured menu "gone" for language "pl" not found');

    // Fallback per language: the map has pl only, the 1.x option still names the English menu.
    $GLOBALS['options'] = ['spoko_rest_menus_navbar' => ['pl' => 1], 'spoko_rest_menus_navbar_en' => 'menu-en'];
    check('legacy fallback: a language missing from the map is read from its 1.x option', str_contains(navbar('en'), '"slug":"menu-en"'));
    check('legacy fallback: /menus lists both for guests', guestMenus() === ['menu-pl', 'menu-en']);

    // No Polylang: the site language, from the locale.
    $GLOBALS['options'] = [];
    $GLOBALS['locale'] = 'de_DE';
    check('no Polylang: the site language is the only language', MenusEndpoint::languages() === ['de']);
    check('no Polylang: one settings row, named by the slug', MenusEndpoint::languageNames() === ['de' => 'DE']);
    check('no Polylang: the site language without a menu is 404 menu_not_configured',
        navbar('de') === '404 menu_not_configured: Navbar menu for language "de" is not configured');
    check('no Polylang: another language is 404 language_not_found',
        navbar('fr') === '404 language_not_found: Language "fr" is not configured on this site');
    check('no Polylang: pl is unknown on a German site without a menu for it', str_starts_with(navbar('pl'), '404 language_not_found'));
    saveNavbar(['de' => 3, 'en' => 2]);
    check('save: a language without a row (no 1.x option, not the site language) is ignored',
        $GLOBALS['options']['spoko_rest_menus_navbar'] === ['de' => 3]);

    // Saving from the settings screen: 0 drops a row, the 1.x options go.
    $GLOBALS['options'] = ['spoko_rest_menus_navbar_pl' => 'menu-pl', 'spoko_rest_menus_navbar_en' => 'menu-en'];
    check('no Polylang: languages with a 1.x menu keep their rows', MenusEndpoint::languages() === ['de', 'pl', 'en']);
    saveNavbar(['de' => 3, 'pl' => 1, 'en' => 0, 'xx' => 4]);
    check('save: the map holds the chosen menus only (also after the second sanitize of a first save)', $GLOBALS['options']['spoko_rest_menus_navbar'] === ['de' => 3, 'pl' => 1]);
    check('save: an unknown language posted is ignored', !isset($GLOBALS['options']['spoko_rest_menus_navbar']['xx']));
    check('save: the 1.x options are deleted', !isset($GLOBALS['options']['spoko_rest_menus_navbar_pl'])
        && !isset($GLOBALS['options']['spoko_rest_menus_navbar_en']));
    check('save: a cleared language is gone, no fallback brings it back', str_starts_with(navbar('en'), '404 language_not_found'));
    check('no Polylang: navbar/de serves the German menu', str_contains(navbar('de'), '"slug":"menu-de"'));
    check('no Polylang: the site language row comes first', MenusEndpoint::languages() === ['de', 'pl']);

    // The settings dropdown: term IDs, with an empty first choice.
    check('settings dropdown: term ID => name', MenusEndpoint::getMenusForSelect() === ['' => '— Select menu —', 1 => 'Menu PL', 2 => 'Menu EN', 3 => 'Menu DE', 4 => 'Internal']);
}

namespace {
    // From here on, Polylang is active. Declared at run time (inside `if`), so the half above
    // runs without it.
    if (true) {
        function pll_languages_list($args = []) {
            return array_column($GLOBALS['pll'], ($args['fields'] ?? 'slug') === 'name' ? 'name' : 'slug');
        }
    }
}

namespace Spoko\EnhancedRestAPI\Tests\WithPolylang {
    use Spoko\EnhancedRestAPI\Features\MenusEndpoint;

    // A PL + DE + FR site (issue #9 acceptance).
    $GLOBALS['pll'] = [['slug' => 'pl', 'name' => 'Polski'], ['slug' => 'de', 'name' => 'Deutsch'], ['slug' => 'fr', 'name' => 'Français']];
    $GLOBALS['options'] = ['spoko_rest_menus_navbar' => ['pl' => 1, 'de' => 3], 'spoko_rest_menus_navbar_en' => 'menu-en'];
    check('Polylang PL+DE+FR: three settings rows', MenusEndpoint::languageNames() === ['pl' => 'Polski', 'de' => 'Deutsch', 'fr' => 'Français']);
    check('Polylang: navbar/de returns the German menu', str_contains(navbar('de'), '"slug":"menu-de"') && str_ends_with(navbar('de'), '"lang":"de"}'));
    check('Polylang: navbar/fr without a menu is 404 menu_not_configured', str_starts_with(navbar('fr'), '404 menu_not_configured'));
    check('Polylang: navbar/xx is 404 language_not_found', navbar('xx') === '404 language_not_found: Language "xx" is not configured on this site');
    check('Polylang: a language Polylang does not have is 404, even with a 1.x option', str_starts_with(navbar('en'), '404 language_not_found'));
    check('Polylang: the site locale does not matter', MenusEndpoint::languages() === ['pl', 'de', 'fr']);
    $GLOBALS['options']['spoko_rest_menus_navbar']['it'] = 4;
    check('Polylang: guests do not see the menu of a language Polylang no longer has', guestMenus() === ['menu-pl', 'menu-de']);

    // Saving drops a language no longer registered.
    saveNavbar(['pl' => 1, 'de' => 3, 'fr' => 4, 'en' => 2]);
    check('Polylang save: only registered languages are stored', $GLOBALS['options']['spoko_rest_menus_navbar'] === ['pl' => 1, 'de' => 3, 'fr' => 4]);
    check('Polylang: guests see the three mapped menus', guestMenus() === ['menu-pl', 'menu-de', 'internal']);

    echo "\n$pass passed, $fail failed\n";
    exit($fail ? 1 : 0);
}
