<?php
/**
 * Tests for cache invalidation (CacheVersion and the caches built on it) and for the cached
 * term_order column check, with the WordPress functions they call stubbed (no WordPress or
 * database needed).
 *
 * Run: php tests/cache.php
 */

declare(strict_types=1);

namespace {
    const ABSPATH = __DIR__ . '/';
    const MINUTE_IN_SECONDS = 60;
    const HOUR_IN_SECONDS = 3600;
    const DAY_IN_SECONDS = 86400;
    const WEEK_IN_SECONDS = 604800;

    // State the stubs read; each test sets what it needs.
    $GLOBALS['blog'] = 1;
    $GLOBALS['options'] = [1 => []];
    $GLOBALS['object_cache'] = [];
    $GLOBALS['actions'] = [];
    $GLOBALS['posts'] = [];
    $GLOBALS['term_meta'] = [];
    $GLOBALS['terms'] = [];
    $GLOBALS['multisite'] = false;
    $GLOBALS['now'] = 1_700_000_000;
    $GLOBALS['cache_ttl'] = [];
    $GLOBALS['transients'] = [];
    $GLOBALS['transient_ttl'] = [];
    $GLOBALS['logged_in'] = false;
    $GLOBALS['excerpt_suffix'] = '';

    // Options, per site, firing the same actions as core.
    function get_option($name, $default = false) { return $GLOBALS['options'][$GLOBALS['blog']][$name] ?? $default; }
    function update_option($name, $value, $autoload = null) {
        $old = get_option($name);
        $GLOBALS['options'][$GLOBALS['blog']][$name] = $value;
        do_action('updated_option', $name, $old, $value);
        return true;
    }
    function delete_option($name) {
        unset($GLOBALS['options'][$GLOBALS['blog']][$name]);
        do_action('deleted_option', $name);
        return true;
    }
    function add_action($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['actions'][$hook][] = $callback; return true; }
    function do_action($hook, ...$args) {
        foreach ($GLOBALS['actions'][$hook] ?? [] as $callback) {
            $callback(...$args);
        }
    }

    // Object cache, per site group like core; the lifetime of each entry is recorded.
    function wp_cache_get($key, $group = '') { return $GLOBALS['object_cache'][$GLOBALS['blog']][$group][$key] ?? false; }
    function wp_cache_set($key, $value, $group = '', $expire = 0) {
        $GLOBALS['object_cache'][$GLOBALS['blog']][$group][$key] = $value;
        $GLOBALS['cache_ttl'][$group][$key] = $expire;
        return true;
    }
    function wp_cache_add($key, $value, $group = '', $expire = 0) { return wp_cache_get($key, $group) === false && wp_cache_set($key, $value, $group, $expire); }
    function wp_cache_delete($key, $group = '') { unset($GLOBALS['object_cache'][$GLOBALS['blog']][$group][$key]); return true; }
    function wp_cache_supports($feature) { return false; }
    // Transients, which outlive the request also without a persistent object cache.
    function get_transient($name) { return $GLOBALS['transients'][$name] ?? false; }
    function set_transient($name, $value, $expire = 0) { $GLOBALS['transients'][$name] = $value; $GLOBALS['transient_ttl'][$name] = $expire; return true; }
    function delete_transient($name) { unset($GLOBALS['transients'][$name]); return true; }
    function is_user_logged_in() { return $GLOBALS['logged_in']; }
    function wp_date($format, $time) { return gmdate($format, $time); }
    // The actions core fires on a post save and on wp_set_object_terms() (a Polylang link).
    function save_post_stub(int $id, string $status) { $GLOBALS['posts'][$id]->post_status = $status; do_action('save_post', $id, $GLOBALS['posts'][$id], true); }
    function link_translation_stub() { do_action('set_object_terms', 10, [5], [5], 'post_translations', false, []); }
    function wp_is_post_revision($id) { return false; }
    function wp_is_post_autosave($id) { return $id === 99; }
    function _prime_post_caches($ids, $terms = true, $meta = true) {}

    function current_time($type) { return '2026-12-06 12:00:00'; }
    function time_stub() { return $GLOBALS['now']; }

    // Posts, for the popular posts mapping.
    function home_url($path = '') { return 'https://blog.example' . $path; }
    function url_to_postid($url) { return (int) basename(rtrim($url, '/')); }
    function get_post($id) { return $GLOBALS['posts'][$id] ?? null; }
    function get_the_title($post) { return $post->post_title; }
    function get_permalink($post) { return 'https://blog.example/' . $post->post_name . '/'; }
    function wp_make_link_relative($link) { return preg_replace('|^(https?:)?//[^/]+(/?.*)|i', '$2', $link); }
    function get_post_datetime($post) { return null; }
    function get_post_thumbnail_id($id) { return 0; }
    function has_post_thumbnail($id) { return false; }
    function get_the_excerpt($post) { return "Excerpt of {$post->post_name}{$GLOBALS['excerpt_suffix']}"; }
    function apply_filters($hook, $value, ...$args) { return $value; }
    function setup_postdata($post) { return true; }
    function wp_get_post_categories($id, $args = []) { return []; }

    // Terms and the database, for the term_order column check.
    function get_term_meta($id, $key, $single = false) { return $GLOBALS['term_meta'][$id][$key] ?? ''; }
    function get_term($id) { return $GLOBALS['terms'][$id] ?? null; }
    function is_multisite() { return $GLOBALS['multisite']; }
    function get_sites($args) { return [1, 2, 3]; }
    function switch_to_blog($id) { $GLOBALS['blog_stack'][] = $GLOBALS['blog']; $GLOBALS['blog'] = $id; }
    function restore_current_blog() { $GLOBALS['blog'] = array_pop($GLOBALS['blog_stack']); }

    class WP_Term { public int $term_order = 0; }
    #[AllowDynamicProperties]
    class WP_Post {}
    class WP_REST_Request {
        public function __construct(private array $params = []) {}
        public function get_param($name) { return $this->params[$name] ?? null; }
    }
    class WP_REST_Response { public function __construct(public $data = null, public $status = 200) {} }

    $GLOBALS['wpdb'] = new class {
        public string $terms = 'wp_terms';
        public int $queries = 0;
        public array $columns = [1 => true, 2 => false, 3 => false];
        public function prepare($query, ...$args) { return $query; }
        public function get_var($query) { $this->queries++; return $this->columns[$GLOBALS['blog']] ? 'term_order' : null; }
    };

    $src = dirname(__DIR__) . '/src';
    foreach (['Services/ErrorLogger', 'Services/CacheVersion', 'Services/TranslationCache',
        'Services/GA4Client', 'Helpers/PostContext', 'Features/GA4PopularPosts', 'Features/TermOrder'] as $file) {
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
    function post(int $id, string $status, string $slug): void
    {
        $post = new WP_Post();
        foreach (['ID' => $id, 'post_status' => $status, 'post_name' => $slug, 'post_title' => ucfirst($slug),
            'post_type' => 'post', 'post_password' => ''] as $field => $value) {
            $post->$field = $value;
        }
        $GLOBALS['posts'][$id] = $post;
    }
}

namespace Spoko\EnhancedRestAPI\Features {
    // TermOrder and GA4PopularPosts read the clock through time(); the stub lets a test move it.
    function time(): int { return \time_stub(); }
}

namespace Spoko\EnhancedRestAPI\Tests {
    use Spoko\EnhancedRestAPI\Features\{GA4PopularPosts, TermOrder};
    use Spoko\EnhancedRestAPI\Services\{CacheVersion, ErrorLogger, GA4Client, TranslationCache};

    $logger = new ErrorLogger();
    CacheVersion::register();

    // translations_data: one entry per post or term, rebuilt after any change of its sources.
    $cache = new TranslationCache($logger);
    $builds = 0;
    $read = function () use ($cache, &$builds): ?array {
        return $cache->get('post', 10, function () use (&$builds) {
            $builds++;
            return ['en' => ['id' => 11, 'link' => '/post/']];
        });
    };
    // Whether $change makes the entry be built again on the next read.
    $rebuilds = function (callable $change) use ($read, &$builds): bool {
        $read();
        $before = $builds;
        $change();
        $read();
        return $builds === $before + 1;
    };
    check('the cached translations are reused while nothing changes', !$rebuilds(fn() => null));
    post(11, 'publish', 'post');
    check('a saved post (any status change, trash, restore) makes them stale', $rebuilds(fn() => save_post_stub(11, 'draft')));
    check('a deleted post makes them stale', $rebuilds(fn() => do_action('deleted_post', 11, $GLOBALS['posts'][11])));
    check('a Polylang translation link (terms assigned) makes them stale', $rebuilds(fn() => link_translation_stub()));
    check('a term edit makes them stale', $rebuilds(fn() => do_action('edited_term', 5, 5, 'category', [])));
    check('a category count update makes them stale', $rebuilds(fn() => do_action('edited_term_taxonomy', 5, 'category')));
    check('an edited attachment (featured image alt) makes them stale', $rebuilds(fn() => do_action('edit_attachment', 12)));
    check('a meta-only write (the editor lock) leaves them cached',
        !$rebuilds(fn() => do_action('updated_post_meta', 1, 11, '_edit_lock', '1700000000:1')));
    check('an autosave leaves them cached', !$rebuilds(fn() => do_action('save_post', 99, null, true)));
    check('the Clear cache button makes them stale', $rebuilds(fn() => $cache->clear()));
    check('a plugin setting change makes them stale', $rebuilds(fn() => update_option('spoko_rest_relative_urls_enabled', '0')));
    check('a permalink change makes them stale', $rebuilds(fn() => update_option('permalink_structure', '/%postname%/')));
    check('a Polylang settings change makes them stale', $rebuilds(fn() => delete_option('polylang')));
    check('an unrelated option leaves them cached', !$rebuilds(fn() => update_option('blogname', 'Blog')));
    check("the plugin's bookkeeping options leave them cached", !$rebuilds(function () {
        update_option('spoko_rest_cache_last_clear', '2026-12-06 12:00:00');
        update_option('spoko_rest_term_order_column', ['column' => true, 'checked' => 1]);
    }));
    check('a featured image set alone (meta only) makes them stale',
        $rebuilds(fn() => do_action('updated_post_meta', 1, 11, '_thumbnail_id', 12)));
    check('a featured image removed makes them stale', $rebuilds(fn() => do_action('deleted_post_meta', [1], 11, '_thumbnail_id', '')));
    check("an image's alt text makes them stale", $rebuilds(fn() => do_action('added_post_meta', 2, 12, '_wp_attachment_image_alt', 'Alt')));
    check('both stamps are kept for a week (not the backend default, 6 minutes on LiteSpeed)',
        $GLOBALS['cache_ttl'][CacheVersion::GROUP]['stamp'] === WEEK_IN_SECONDS
        && $GLOBALS['cache_ttl']['spoko_rest_api_content']['stamp'] === WEEK_IN_SECONDS);
    check('an expired stamp only makes them be built again',
        $rebuilds(fn() => wp_cache_delete('stamp', 'spoko_rest_api_content')) && !$rebuilds(fn() => null));

    // Popular posts: the list follows the posts, the GA4 pageviews stay cached.
    $ga4 = new class($logger) extends GA4Client {
        public int $calls = 0;
        public array $rows = [['path' => '/20/', 'pageviews' => 50], ['path' => '/21/', 'pageviews' => 40]];
        public function fetchPageViews(string $propertyId, string $period = '30d', int $limit = 20): array
        {
            $this->calls++;
            return $this->rows;
        }
    };
    $GLOBALS['options'][1]['spoko_rest_ga4_property_id'] = '123';
    $popular = new GA4PopularPosts($logger, $ga4);
    $request = new \WP_REST_Request(['limit' => 10, 'period' => '30d']);
    $ids = fn() => array_column($popular->getPopularPosts($request)->data['posts'], 'id');
    post(20, 'publish', 'popular-one');
    post(21, 'publish', 'popular-two');
    check('the first request asks GA4 and lists both posts', $ids() === [20, 21] && $ga4->calls === 1);
    $response = $popular->getPopularPosts($request)->data;
    check('the next request is served from the cache', $response['cached'] === true && $ga4->calls === 1);
    check('cached_at is when GA4 was asked, not now', $response['cached_at'] === gmdate('c', $GLOBALS['now']));
    $GLOBALS['object_cache'] = [];
    $response = $popular->getPopularPosts($request)->data;
    check('audit: without a persistent object cache the next request does not ask GA4 either',
        $response['cached'] === true && count($response['posts']) === 2 && $ga4->calls === 1);
    // Plugins may filter an excerpt by the reader: a member's list must not reach the guests.
    $cache->clear();
    $firstExcerpt = fn() => $popular->getPopularPosts($request)->data['posts'][0]['excerpt']['rendered'];
    [$GLOBALS['logged_in'], $GLOBALS['excerpt_suffix']] = [true, ' for members'];
    $member = $firstExcerpt();
    [$GLOBALS['logged_in'], $GLOBALS['excerpt_suffix']] = [false, ''];
    check("audit: a logged-in reader's list is not cached for guests",
        $member === 'Excerpt of popular-one for members' && $firstExcerpt() === 'Excerpt of popular-one');
    $ga4->calls = 1;
    save_post_stub(21, 'private');
    check('a post made private leaves the list at once, without asking GA4 again', $ids() === [20] && $ga4->calls === 1);
    $GLOBALS['posts'][20]->post_title = 'Renamed';
    save_post_stub(20, 'publish');
    $titles = array_column(array_column($popular->getPopularPosts($request)->data['posts'], 'title'), 'rendered');
    check('a renamed post shows its new title at once', $titles === ['Renamed']);
    $cache->clear();
    $ids();
    check('the Clear cache button asks GA4 again', $ga4->calls === 2);
    update_option('spoko_rest_ga4_property_id', '456');
    $ids();
    check('a new GA4 property is asked at once', $ga4->calls === 3);
    $GLOBALS['posts'][20]->post_password = 'secret';
    save_post_stub(20, 'publish');
    $excerpts = array_column(array_column($popular->getPopularPosts($request)->data['posts'], 'excerpt'), 'rendered');
    check("a password-protected post's excerpt is not cached for everyone", $excerpts === ['']);
    $GLOBALS['posts'][20]->post_password = '';

    $ga4->rows = [];
    $cache->clear();
    $ids();
    $ids();
    $pageviewsTtl = fn() => $GLOBALS['transient_ttl'][CacheVersion::PAGEVIEWS_TRANSIENT . '30d'];
    check('a failed GA4 report is kept for 5 minutes, not asked again on every request',
        $ga4->calls === 4 && $pageviewsTtl() === 5 * MINUTE_IN_SECONDS);
    $ga4->rows = [['path' => '/20/', 'pageviews' => 50]];
    $cache->clear();
    $ids();
    check('a GA4 report is kept for the configured hours', $pageviewsTtl() === 6 * HOUR_IN_SECONDS);

    // term_order: the column check is stored, redone daily and after forgetColumnCheck().
    $GLOBALS['terms'][5] = new \WP_Term();
    $GLOBALS['terms'][5]->term_order = 7;
    $GLOBALS['term_meta'][5]['term_order'] = '3';
    $order = fn() => (new TermOrder())->getTermOrder(['id' => 5]);
    $wpdb = $GLOBALS['wpdb'];
    check('with the column, term_order is the column value', $order() === 7 && $wpdb->queries === 1);
    $order();
    check('the column check is stored, not repeated', $wpdb->queries === 1);
    $GLOBALS['now'] += DAY_IN_SECONDS + 1;
    $order();
    check('the column check is redone after a day', $wpdb->queries === 2);
    $wpdb->columns[1] = false;
    TermOrder::forgetColumnCheck('custom-taxonomy-order-ne/customtaxorder.php', false);
    check('without the column, term_order is the term meta', $order() === 3 && $wpdb->queries === 3);

    $GLOBALS['multisite'] = true;
    foreach ([2, 3] as $site) {
        switch_to_blog($site);
        $order();
        restore_current_blog();
    }
    $wpdb->columns = [1 => true, 2 => true, 3 => true];
    TermOrder::forgetColumnCheck('custom-taxonomy-order-ne/customtaxorder.php', false);
    check('a change on one site drops only that site\'s check',
        !isset($GLOBALS['options'][1]['spoko_rest_term_order_column']) && isset($GLOBALS['options'][2]['spoko_rest_term_order_column']));
    TermOrder::forgetColumnCheck('custom-taxonomy-order-ne/customtaxorder.php', true);
    check('a network-wide change drops the check on every site',
        !isset($GLOBALS['options'][2]['spoko_rest_term_order_column']) && !isset($GLOBALS['options'][3]['spoko_rest_term_order_column']));
    switch_to_blog(3);
    check('that site then sees the new column', $order() === 7);
    restore_current_blog();

    // The asset version (Plugin::VERSION) follows the release (the main file's Version header).
    $root = dirname(__DIR__);
    preg_match('/^ \* Version: (\S+)$/m', file_get_contents("$root/spoko-headless-rest-api.php"), $header);
    preg_match("/const VERSION = '([^']+)'/", file_get_contents("$root/src/Core/Plugin.php"), $constant);
    check('Plugin::VERSION equals the Version header', ($header[1] ?? 'header') === ($constant[1] ?? 'constant'));

    echo "\n$pass passed, $fail failed\n";
    exit($fail ? 1 : 0);
}
