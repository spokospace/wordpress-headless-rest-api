<?php
/**
 * Tests for the security fixes of slice S3 (FR-001, FR-002, FR-003, FR-006, FR-007, FR-011), with
 * the WordPress functions they call stubbed (no WordPress or database needed).
 *
 * Run: php tests/security.php
 */

declare(strict_types=1);

namespace {
    const ABSPATH = __DIR__ . '/';
    const MINUTE_IN_SECONDS = 60;
    const HOUR_IN_SECONDS = 3600;
    const WEEK_IN_SECONDS = 604800;

    // State the stubs read; each test sets what it needs.
    $GLOBALS['options'] = [];
    $GLOBALS['can'] = [];
    $GLOBALS['posts'] = [];
    $GLOBALS['translations'] = [];
    $GLOBALS['cache'] = [];
    $GLOBALS['menus'] = [];
    $GLOBALS['menuItems'] = [];
    $GLOBALS['acfObjects'] = [];
    $GLOBALS['acfGroups'] = [];
    $GLOBALS['acfSettings'] = ['rest_api_enabled' => true, 'rest_api_format' => 'light'];

    function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
    function current_user_can($cap) { return in_array($cap, $GLOBALS['can'], true); }
    function wp_cache_get($key, $group = '') { return $GLOBALS['cache'][$key] ?? false; }
    function wp_cache_set($key, $value, $group = '', $expire = 0) { $GLOBALS['cache'][$key] = $value; return true; }
    function wp_cache_add($key, $value, $group = '', $expire = 0) { return wp_cache_get($key) === false && wp_cache_set($key, $value); }
    function get_post($id) { return $GLOBALS['posts'][$id] ?? null; }
    function get_post_status($post) {
        $post = is_object($post) ? $post : ($GLOBALS['posts'][$post] ?? null);
        if (!$post) {
            return false;
        }
        // Like core: an attachment with `inherit` takes its parent's status, or is published when unattached.
        if ($post->post_status === 'inherit') {
            return $post->post_parent ? get_post_status($post->post_parent) : 'publish';
        }
        return $post->post_status;
    }
    function get_permalink($id) { return 'https://blog.example/' . $GLOBALS['posts'][$id]->post_name . '/'; }
    function get_post_thumbnail_id($id) { return 0; }
    function wp_make_link_relative($link) { return preg_replace('|^(https?:)?//[^/]+(/?.*)|i', '$2', $link); }
    function pll_languages_list($args = []) { return ['pl', 'en']; }
    function pll_get_post($id, $lang) { return $GLOBALS['translations'][$id][$lang] ?? 0; }
    function get_userdata($id) {
        return (object) ['display_name' => 'Jan', 'user_nicename' => 'jan', 'description' => '', 'user_url' => 'https://jan.example/me'];
    }
    function post_type_supports($type, $feature) { return true; }
    function get_avatar_url($id) { return 'https://avatar.example/jan'; }
    function get_author_posts_url($id, $nicename = '') { return 'https://blog.example/author/' . $nicename . '/'; }
    function wp_get_nav_menus() { return $GLOBALS['menus']; }
    function wp_get_nav_menu_items($menu) { return $GLOBALS['menuItems']; }
    // Like ACF: false when the item has no fields; top-level fields keyed by name, each with its group in `parent`.
    function get_field_objects($id, $format = true) { return $GLOBALS['acfObjects'][$id] ?? false; }
    function acf_get_field_group($ref) { return $GLOBALS['acfGroups'][$ref] ?? false; }
    function acf_get_field_type($type) { return $type === 'unknown' ? null : (object) ['show_in_rest' => $type !== 'message']; }
    function acf_get_setting($name) { return $GLOBALS['acfSettings'][$name] ?? null; }
    function acf_format_value_for_rest($value, $id, $field, $format = 'light') { return "$format:$value"; }
    function absint($value) { return abs((int) $value); }
    function _prime_post_caches($ids, $terms = true, $meta = true) {}
    function wp_parse_url($url) { return parse_url($url); }
    function register_rest_route($namespace, $route, $args) { $GLOBALS['routes'][$namespace . $route] = $args; }
    // Like core: a published post of a public type.
    function is_post_publicly_viewable($post) { return $post->post_status === 'publish' && in_array($post->post_type, ['post', 'page'], true); }
    function wp_get_nav_menu_object($ref) {
        foreach ($GLOBALS['menus'] as $menu) {
            if ((string) $menu->term_id === (string) $ref || $menu->slug === $ref) {
                return $menu;
            }
        }
        return false;
    }

    function wp_unslash($value) { return stripslashes($value); }
    function wp_slash($value) { return addslashes($value); }
    function sanitize_key($key) { return preg_replace('/[^a-z0-9_-]/', '', strtolower($key)); }
    function wp_verify_nonce($nonce, $action) { return $nonce === 'good'; }
    function wp_kses($html, $allowed) { return $html; }
    function update_post_meta($id, $key, $value) { $GLOBALS['meta'][$id][$key] = $value; return true; }
    function setup_postdata($post) { $GLOBALS['postdata'][] = $post->ID; return true; }
    function wp_new_comment_notify_postauthor($id) { $GLOBALS['mails'][] = "author $id"; }
    function wp_new_comment_notify_moderator($id) { $GLOBALS['mails'][] = "moderator $id"; }

    class WP_Comment { public function __construct(public string $comment_type, public string $comment_approved) {} }
    class WP_REST_Request
    {
        public function __construct(private array $params = []) {}
        public function get_param($key) { return $this->params[$key] ?? null; }
    }
    class WP_REST_Response { public function __construct(public $data = null, public $status = 200) {} }
    class WP_Error {}
    class WP_Post { public function __construct(public int $ID) {} }

    $src = dirname(__DIR__) . '/src';
    foreach (['Services/ErrorLogger', 'Services/CacheVersion', 'Services/TranslationCache', 'Services/GA4Client', 'Features/PostFields',
        'Features/MenusEndpoint', 'Features/GA4PopularPosts', 'Features/HeadlessMode', 'Helpers/PostAccess', 'Helpers/PostContext',
        'Features/TableOfContents', 'Features/RelatedPosts', 'Features/CommentsSupport', 'Features/FormattedHeadlines'] as $file) {
        require "$src/$file.php";
    }

    $pass = 0;
    $fail = 0;
    function check(string $name, bool $ok): void
    {
        global $pass, $fail;
        echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
        $ok ? $pass++ : $fail++;
    }
    function post(int $id, string $status, string $slug, string $password = '', int $parent = 0): object
    {
        return $GLOBALS['posts'][$id] = (object) [
            'ID' => $id, 'post_status' => $status, 'post_name' => $slug, 'post_title' => ucfirst($slug),
            'post_excerpt' => "Excerpt of $slug", 'post_password' => $password, 'post_parent' => $parent, 'post_author' => '1', 'post_type' => 'post',
        ];
    }
}

namespace Spoko\EnhancedRestAPI\Tests {
    use Spoko\EnhancedRestAPI\Features\{CommentsSupport, FormattedHeadlines, GA4PopularPosts, HeadlessMode, MenusEndpoint, PostFields, RelatedPosts, TableOfContents};
    use Spoko\EnhancedRestAPI\Helpers\{PostAccess, PostContext};
    use Spoko\EnhancedRestAPI\Services\{ErrorLogger, GA4Client, TranslationCache};

    $logger = new ErrorLogger();
    $fields = new PostFields($logger, new TranslationCache($logger));

    // FR-001: only published translations, whoever asks.
    foreach (['draft', 'pending', 'private', 'future'] as $i => $status) {
        $GLOBALS['cache'] = [];
        $source = 10 + $i * 2;
        post($source, 'publish', "source-$status");
        post($source + 1, $status, "translation-$status");
        $GLOBALS['translations'][$source] = ['en' => $source, 'pl' => $source + 1];
        $data = $fields->getTranslationsData(['id' => $source]);
        check("FR-001 a $status translation is left out", !isset($data['pl']) && isset($data['en']));
    }

    $GLOBALS['cache'] = [];
    post(30, 'publish', 'wpis');
    post(31, 'publish', 'post', 'secret');
    $GLOBALS['translations'][30] = ['pl' => 30, 'en' => 31];
    $data = $fields->getTranslationsData(['id' => 30]);
    check('FR-001 a published translation is kept with its link', ($data['en']['link'] ?? '') === '/post/');
    check('FR-001 the status key stays (always publish)', ($data['en']['status'] ?? '') === 'publish');
    check('FR-001 a password-protected translation has no excerpt', ($data['en']['excerpt'] ?? null) === '');
    check('FR-001 an open translation keeps its excerpt', ($data['pl']['excerpt'] ?? '') === 'Excerpt of wpis');

    // The cached entry outlives a status change: it is filtered again on read.
    post(31, 'draft', 'post');
    $data = $fields->getTranslationsData(['id' => 30]);
    check('FR-001 a translation unpublished after caching is left out', !isset($data['en']) && isset($data['pl']));
    post(31, 'publish', 'post');
    $data = $fields->getTranslationsData(['id' => 30]);
    check('FR-001 a translation published after caching shows up at once', isset($data['en']));

    // Attachments (status `inherit`) follow their parent, as in core.
    $GLOBALS['cache'] = [];
    post(40, 'inherit', 'image-pl');
    post(41, 'inherit', 'image-en');
    post(42, 'draft', 'draft-parent');
    post(43, 'inherit', 'image-de', '', 42);
    $GLOBALS['translations'][40] = ['pl' => 40, 'en' => 41];
    $data = $fields->getTranslationsData(['id' => 40]);
    check('FR-001 an unattached image translation is kept, status inherit', ($data['en']['status'] ?? '') === 'inherit');
    $GLOBALS['cache'] = [];
    $GLOBALS['translations'][40] = ['pl' => 40, 'en' => 43];
    $data = $fields->getTranslationsData(['id' => 40]);
    check('FR-001 an image attached to a draft is left out', !isset($data['en']) && isset($data['pl']));

    // FR-011: author_data.url is the relative author archive link, not the profile website.
    $author = $fields->getAuthorData(['id' => 30, 'author' => 1]);
    check('FR-011 author_data.url is the author archive', $author['url'] === '/author/jan/');

    // FR-002: guests see only the mapped navbar menus; theme editors see all of them.
    $GLOBALS['menus'] = [
        (object) ['term_id' => 1, 'name' => 'Menu PL', 'slug' => 'pl-menu', 'description' => '', 'count' => 3],
        (object) ['term_id' => 2, 'name' => 'Menu EN', 'slug' => 'en-menu', 'description' => '', 'count' => 3],
        (object) ['term_id' => 3, 'name' => 'Internal', 'slug' => 'internal', 'description' => '', 'count' => 9],
    ];
    $GLOBALS['options'] = ['spoko_rest_menus_navbar_pl' => 'pl-menu', 'spoko_rest_menus_navbar_en' => 'en-menu'];
    $endpoint = new MenusEndpoint();
    $slugs = fn() => array_column($endpoint->getAllMenus(new \WP_REST_Request())->data, 'slug');
    $GLOBALS['can'] = [];
    check('FR-002 a guest gets only the mapped menus', $slugs() === ['pl-menu', 'en-menu']);
    $GLOBALS['options'] = [];
    check('FR-002 a guest gets nothing when no menu is mapped', $slugs() === []);
    $GLOBALS['can'] = ['edit_theme_options'];
    check('FR-002 a theme editor gets every menu', $slugs() === ['pl-menu', 'en-menu', 'internal']);

    // Review round 1: one menu by slug or ID follows the same rule as the list.
    $GLOBALS['options'] = ['spoko_rest_menus_navbar_pl' => 'pl-menu', 'spoko_rest_menus_navbar_en' => 'en-menu'];
    $GLOBALS['can'] = [];
    $one = fn(string $ref) => $endpoint->getMenu(new \WP_REST_Request(['slug' => $ref]));
    check('review-1 a guest gets 404 for an unmapped menu by slug', $one('internal') instanceof \WP_Error);
    check('review-1 a guest gets 404 for an unmapped menu by ID', $one('3') instanceof \WP_Error);
    $guestMenus = new \ReflectionMethod(MenusEndpoint::class, 'guestMenus');
    $isVisible = new \ReflectionMethod(MenusEndpoint::class, 'isVisible');
    check('review-1 a guest may see a mapped menu', $isVisible->invoke(null, $GLOBALS['menus'][0], $guestMenus->invoke(null)) === true);
    $GLOBALS['can'] = ['edit_theme_options'];
    check('review-1 a theme editor may see an unmapped menu', $isVisible->invoke(null, $GLOBALS['menus'][2], $guestMenus->invoke(null)) === true);
    $GLOBALS['can'] = [];

    // FR-003: lang must be a registered language slug (core enforces `enum` and `pattern` before the callback).
    $GLOBALS['options'] = ['spoko_rest_ga4_popular_enabled' => '1'];
    (new GA4PopularPosts($logger, new GA4Client($logger)))->registerRestRoutes();
    $lang = $GLOBALS['routes']['spoko/v1/posts/popular']['args']['lang'];
    $accepts = fn(string $v): bool => in_array($v, $lang['enum'], true) && preg_match('/' . $lang['pattern'] . '/', $v);
    check('FR-003 the registered languages are the enum, plus empty', $lang['enum'] === ['pl', 'en', '']);
    check('FR-003 a registered language is accepted', $accepts('pl'));
    check('FR-003 an empty lang is accepted (no filter)', $accepts(''));
    check('FR-003 <script> is rejected', !$accepts('<script>'));
    check('FR-003 an unknown language is rejected', !$accepts('de'));
    check('FR-003 without Polylang, the pattern still rejects <script>', !preg_match('/' . $lang['pattern'] . '/', '<script>'));

    // FR-007: the redirect never leaves the configured origin.
    $cases = [
        ['https://polo.blue', 'blog/my-post', 'https://polo.blue/blog/my-post'],
        ['https://polo.blue/', '', 'https://polo.blue/'],
        ['https://polo.blue/app/', 'pl/wpis', 'https://polo.blue/app/pl/wpis'],
        ['https://polo.blue:8443', 'x', 'https://polo.blue:8443/x'],
        ['https://user:pass@polo.blue/?q=1#f', 'x', 'https://polo.blue/x'],
        ['https://polo.blue', '/evil.example', 'https://polo.blue/evil.example'],
        ['https://polo.blue', 'a//evil.example', 'https://polo.blue/'],
        ['https://polo.blue/app', '../admin', 'https://polo.blue/app/'],
        ['https://polo.blue', 'a/%2e%2e/b', 'https://polo.blue/'],
        ['https://polo.blue', 'a/%2F%2Fevil.example', 'https://polo.blue/'],
        ['https://polo.blue', '\\evil.example', 'https://polo.blue/'],
        ['https://polo.blue', "a\r\nLocation: https://evil.example", 'https://polo.blue/'],
        ['https://polo.blue', 'pl/%c5%82odz', 'https://polo.blue/pl/%c5%82odz'],
        ['polo.blue', 'x', null],
        ['//evil.example', 'x', null],
        ['javascript:alert(1)', 'x', null],
        ['', 'x', null],
    ];
    foreach ($cases as [$client, $path, $expected]) {
        $got = HeadlessMode::buildRedirectUrl($client, $path);
        check(sprintf('FR-007 %s + %s -> %s', $client, json_encode($path), $expected ?? 'null'), $got === $expected);
    }

    // FR-006: the option is the fallback; the constant (JSON or a file path) wins.
    $key = ['type' => 'service_account', 'client_email' => 'reader@example.iam', 'private_key' => "-----BEGIN-----\nabc\n-----END-----\n"];
    $GLOBALS['options'] = ['spoko_rest_ga4_credentials' => json_encode(['client_email' => 'option@example.iam'] + $key)];
    check('FR-006 without the constant the saved option is used', GA4Client::credentialsSource()['source'] === 'option'
        && str_contains(GA4Client::credentialsSource()['json'], 'option@example.iam'));
    $file = tempnam(sys_get_temp_dir(), 'ga4');
    file_put_contents($file, json_encode($key));
    define('SPOKO_REST_GA4_CREDENTIALS', $file);
    $source = GA4Client::credentialsSource();
    check('FR-006 a file path in the constant is read', $source['source'] === 'file'
        && json_decode($source['json'], true)['client_email'] === 'reader@example.iam');
    $read = new \ReflectionMethod(GA4Client::class, 'getCredentials');
    $credentials = $read->invoke(new GA4Client($logger));
    check('FR-006 the client uses the key from the constant, not the option',
        ($credentials['client_email'] ?? '') === 'reader@example.iam' && str_contains($credentials['private_key'], "\nabc\n"));
    unlink($file);
    check('FR-006 a missing file gives no credentials (no silent fallback)',
        GA4Client::credentialsSource() === ['source' => 'file', 'json' => '']);

    // Review round 1: the TOC and related posts read one post, so they answer only for a post the
    // visitor may read; any other post looks missing.
    post(50, 'publish', 'open');
    post(51, 'draft', 'draft');
    post(52, 'private', 'private');
    post(53, 'publish', 'locked', 'secret');
    post(54, 'future', 'scheduled');
    post(55, 'publish', 'about')->post_type = 'page';
    $GLOBALS['can'] = [];
    check('review-1 a guest may read a published post', PostAccess::canRead($GLOBALS['posts'][50]));
    foreach ([51 => 'a draft', 52 => 'a private post', 53 => 'a password-protected post', 54 => 'a scheduled post'] as $id => $what) {
        check("review-1 a guest may not read $what", !PostAccess::canRead($GLOBALS['posts'][$id]));
    }
    $GLOBALS['can'] = ['read_post'];
    check('review-1 a user who can read it may read a draft and a private post',
        PostAccess::canRead($GLOBALS['posts'][51]) && PostAccess::canRead($GLOBALS['posts'][52]));
    check('review-1 a password still needs edit_post', !PostAccess::canRead($GLOBALS['posts'][53]));
    $GLOBALS['can'] = ['read_post', 'edit_post'];
    check('review-1 an editor may read a password-protected post', PostAccess::canRead($GLOBALS['posts'][53]));

    $GLOBALS['can'] = [];
    $toc = new TableOfContents($logger);
    $tocStatus = fn(string $type, int $id) => $toc->getTableOfContents(new \WP_REST_Request(['type' => $type, 'id' => $id]))->status;
    $related = new RelatedPosts();
    $relatedStatus = fn(int $id) => $related->getRelatedPosts(new \WP_REST_Request(['id' => $id, 'limit' => 3, 'orderby' => 'date']))->status;
    foreach ([51, 52, 53, 54] as $id) {
        check("review-1 TOC of unreadable post $id is 404", $tocStatus('posts', $id) === 404);
        check("review-1 related posts of unreadable post $id is 404", $relatedStatus($id) === 404);
    }
    check('review-1 TOC of a page under /posts/ is 404', $tocStatus('posts', 55) === 404);
    check('review-1 TOC of a post under /pages/ is 404', $tocStatus('pages', 50) === 404);
    check('review-1 related posts of a page is 404', $relatedStatus(55) === 404);
    check('review-1 TOC of a missing post is 404', $tocStatus('posts', 999) === 404);

    // Review round 2: a menu item shows only the ACF fields ACF itself would show in the REST API.
    $GLOBALS['options'] = ['spoko_rest_menus_navbar_pl' => 'pl-menu', 'spoko_rest_menus_navbar_en' => 'en-menu'];
    $GLOBALS['menuItems'] = [(object) [
        'ID' => 900, 'title' => 'Home', 'url' => 'https://blog.example/', 'target' => '', 'attr_title' => '', 'description' => '',
        'classes' => [], 'xfn' => '', 'menu_order' => 1, 'type' => 'custom', 'object' => 'custom', 'object_id' => 900, 'menu_item_parent' => 0,
    ]];
    $GLOBALS['acfGroups'] = [10 => ['show_in_rest' => 1], 11 => ['show_in_rest' => 0], 'group_local' => ['key' => 'group_local']];
    $field = fn(string $value, int|string $parent, string $type = 'text'): array => ['value' => $value, 'parent' => $parent, 'type' => $type];
    $GLOBALS['acfObjects'][900] = [
        'icon' => $field('home', 10),
        'internal_note' => $field('do not publish', 11),
        'group_without_setting' => $field('x', 'group_local'),
        'missing_group' => $field('x', 'group_gone'),
        'type_not_in_rest' => $field('x', 10, 'message'),
        'unknown_type' => $field('x', 10, 'unknown'),
    ];
    $GLOBALS['can'] = [];
    $acf = fn(): array => [
        $endpoint->getMenu(new \WP_REST_Request(['slug' => 'pl-menu']))->data['items'][0]['acf'] ?? null,
        $endpoint->getNavbarMenu(new \WP_REST_Request(['lang' => 'pl']))->data['items'][0]['acf'] ?? null,
    ];
    $only = ['icon' => 'light:home'];
    check('review-2 /menus/{slug} and /navbar/{lang} show only fields allowed in REST, in the REST format', $acf() === [$only, $only]);
    $GLOBALS['acfSettings']['rest_api_format'] = 'standard';
    check('review-2 the format follows the ACF setting', $acf()[0] === ['icon' => 'standard:home']);
    $GLOBALS['acfSettings']['rest_api_enabled'] = false;
    check('review-2 no fields when the REST API is off in ACF', $acf() === [null, null]);
    $GLOBALS['acfSettings']['rest_api_enabled'] = true;
    unset($GLOBALS['acfObjects'][900]['icon']);
    check('review-2 no acf key when no field is allowed', $acf() === [null, null]);
    $GLOBALS['acfObjects'] = [];
    check('review-2 no acf key for an item without fields', $acf() === [null, null]);

    // Second review: content and excerpts are rendered with the post as the global post, and the earlier one comes back.
    $before = new \WP_Post(1);
    $shown = new \WP_Post(2);
    $GLOBALS['post'] = $before;
    $GLOBALS['postdata'] = [];
    $during = PostContext::with($shown, fn() => $GLOBALS['post']->ID);
    check('review: the post is the global post while it is rendered', $during === 2);
    check('review: the earlier global post is back afterwards', $GLOBALS['post'] === $before && $GLOBALS['postdata'] === [2, 1]);
    try {
        PostContext::with($shown, fn() => throw new \RuntimeException('filter failed'));
    } catch (\RuntimeException) {
    }
    check('review: also when a filter throws', $GLOBALS['post'] === $before);
    $GLOBALS['post'] = null;
    $GLOBALS['postdata'] = [];
    PostContext::with($shown, fn() => null);
    check('review: no global post before, none after', $GLOBALS['post'] === null && $GLOBALS['postdata'] === [2]);

    // Audit before review round 3.
    $GLOBALS['routes'] = [];
    $GLOBALS['options'] = ['spoko_rest_toc_enabled' => '0'];
    $toc->registerRestRoutes();
    check('audit: the table of contents switch turns its route off', $GLOBALS['routes'] === []);
    $GLOBALS['options'] = [];
    $toc->registerRestRoutes();
    check('audit: and on by default', count($GLOBALS['routes']) === 1);
    $related->registerRestRoutes();
    $orderby = $GLOBALS['routes']['spoko/v1/posts/(?P<id>\d+)/related']['args']['orderby'];
    check('audit: orderby has a type, so core checks its enum', ($orderby['type'] ?? '') === 'string' && isset($orderby['enum']));

    $GLOBALS['mails'] = [];
    $comments = new CommentsSupport($logger);
    // Core stores a note and a reaction as approved; any other type is not an ordinary comment either.
    foreach (['note', 'reaction', 'order_note'] as $type) {
        $comments->sendCommentNotification(1, new \WP_Comment($type, '1'));
        $comments->sendCommentNotification(1, new \WP_Comment($type, '0'));
    }
    check('audit: an editor note, a reaction or another comment type emails nobody', $GLOBALS['mails'] === []);
    $comments->sendCommentNotification(4, new \WP_Comment('', '1'));
    check('audit: a comment without a type (stored before WordPress 5.5) counts as a comment', $GLOBALS['mails'] === ['author 4']);
    $GLOBALS['mails'] = [];
    $comments->sendCommentNotification(2, new \WP_Comment('comment', '0'));
    $comments->sendCommentNotification(3, new \WP_Comment('comment', '1'));
    check('audit: comments still email the moderators or the author', $GLOBALS['mails'] === ['moderator 2', 'author 3']);

    $GLOBALS['can'] = ['edit_post'];
    $GLOBALS['meta'] = [];
    $_POST = ['post_ID' => '50', 'post_type' => 'post', 'formatted_headline' => '<b>A</b>', 'formatted_headline_nonce' => 'good'];
    $headlines = new FormattedHeadlines();
    $headlines->saveHeadline(50);
    $headlines->saveHeadline(53);
    check('audit: a headline is saved on the edited post only', $GLOBALS['meta'] === [50 => ['_formatted_headline' => '<b>A</b>']]);
    $_POST = ['post_ID' => '50', 'post_type' => 'post', 'formatted_headline' => ['<b>B</b>'], 'formatted_headline_nonce' => 'good'];
    $headlines->saveHeadline(50);
    $_POST = ['tag_ID' => '9', 'formatted_headline' => ['<b>B</b>'], 'spoko_term_headline_nonce' => 'good'];
    $GLOBALS['can'] = ['edit_post', 'edit_term'];
    $headlines->saveTermHeadline(9);
    check('pre-upload: a headline sent as a list is not saved (and is no fatal error)', $GLOBALS['meta'] === [50 => ['_formatted_headline' => '<b>A</b>']]);
    $_POST = [];

    // read_time is the length of the content: none for a post behind a password, as core's `content`.
    $words = str_repeat('word ', 900);
    post(60, 'publish', 'locked', 'secret')->post_content = $words;
    post(61, 'publish', 'open')->post_content = $words;
    post(62, 'private', 'hidden')->post_content = $words;
    $GLOBALS['can'] = [];
    check('pre-upload: read_time of a published post', $fields->getReadTime(['id' => 61]) === '5 min read');
    check('pre-upload: no read_time for a guest when the post has a password', $fields->getReadTime(['id' => 60]) === '0 min read');
    check('pre-upload: no read_time for a guest when the post is private', $fields->getReadTime(['id' => 62]) === '0 min read');
    $GLOBALS['can'] = ['edit_post', 'read_post'];
    check('pre-upload: its editor gets the read_time', $fields->getReadTime(['id' => 60]) === '5 min read' && $fields->getReadTime(['id' => 62]) === '5 min read');
    $GLOBALS['can'] = [];

    echo "\n$pass passed, $fail failed\n";
    exit($fail ? 1 : 0);
}
