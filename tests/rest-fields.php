<?php
/**
 * Tests for the fields and the related posts route outside the usual setup: a request whose
 * `_fields` leaves out `author`, and a site without Polylang. WordPress functions are stubbed
 * (no WordPress or database needed). Polylang's functions are declared halfway, so the first
 * half runs without Polylang and the second half with it.
 *
 * Run: php tests/rest-fields.php
 */

declare(strict_types=1);

namespace {
    const ABSPATH = __DIR__ . '/';
    const HOUR_IN_SECONDS = 3600;

    // State the stubs read; each test sets what it needs.
    $GLOBALS['options'] = [];
    $GLOBALS['posts'] = [];
    $GLOBALS['post_tags'] = [];
    $GLOBALS['post_categories'] = [];
    $GLOBALS['term_meta'] = [];
    $GLOBALS['fields'] = [];
    $GLOBALS['queries'] = [];
    $GLOBALS['languages'] = [];
    $GLOBALS['can'] = [];
    $GLOBALS['published_by'] = [];

    function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
    function register_rest_field($types, $field, $args) {
        foreach ((array) $types as $type) {
            $GLOBALS['fields'][$type][$field] = $args;
        }
    }
    function add_filter($hook, $callback, $priority = 10, $args = 1) {}
    function apply_filters($hook, $value, ...$args) { return $value; }

    function get_post($id) { return $GLOBALS['posts'][$id] ?? null; }
    function is_post_publicly_viewable($post) { return $post->post_status === 'publish'; }
    function current_user_can($cap, ...$args) { return in_array($cap, $GLOBALS['can'], true); }
    function get_post_types($args = []) { return ['post', 'page', 'attachment']; }
    function count_user_posts($id, $types = 'post') { return (string) ($GLOBALS['published_by'][$id] ?? 0); }
    function post_type_supports($type, $feature) { return $type !== 'no_author'; }
    function get_userdata($id) {
        return in_array($id, [7, 8], true) ? (object) ['display_name' => 'Jan', 'user_nicename' => 'jan', 'description' => ''] : false;
    }
    function get_avatar_url($id) { return 'https://avatar.example/jan'; }
    function get_author_posts_url($id, $nicename = '') { return 'https://blog.example/author/' . $nicename . '/'; }
    function wp_make_link_relative($link) { return preg_replace('|^(https?:)?//[^/]+(/?.*)|i', '$2', $link); }
    function get_permalink($post) { return 'https://blog.example/' . get_post(is_object($post) ? $post->ID : $post)->post_name . '/'; }
    function has_post_thumbnail($id) { return false; }
    function get_post_thumbnail_id($id) { return 0; }
    function get_post_meta($id, $key, $single = false) { return ''; }
    function get_post_datetime($post) { return new DateTimeImmutable('2026-12-01T10:00:00+00:00'); }
    function get_the_title($post) { return $post->post_title; }
    function get_the_excerpt($post) { return ''; }
    function setup_postdata($post) { return true; }
    function get_current_user_id() { return $GLOBALS['user'] ?? 0; }
    function get_current_blog_id() { return 1; }
    function wp_get_post_categories($id, $args = []) { return []; }
    function get_the_category($id) { return $GLOBALS['post_categories'][$id] ?? []; }
    function wp_list_pluck($list, $field) { return array_map(fn($item) => $item->$field, $list); }
    function get_posts($args) {
        $GLOBALS['queries'][] = $args;
        $terms = $args['tax_query'][0]['terms'];
        $taxonomy = $args['tax_query'][0]['taxonomy'] === 'post_tag' ? 'post_tags' : 'post_categories';
        $posts = array_values(array_filter($GLOBALS['posts'], fn($post) => $post->post_type === 'post'
            && array_intersect($terms, wp_list_pluck($GLOBALS[$taxonomy][$post->ID] ?? [], 'term_id'))));
        return array_slice($posts, 0, $args['posts_per_page']);
    }
    function get_term_meta($id, $key, $single = false) { return $GLOBALS['term_meta'][$id][$key] ?? ''; }
    function get_intermediate_image_sizes() { return ['thumbnail']; }
    function wp_get_attachment_image_src($id, $size) { return ["https://blog.example/img-$id-$size.jpg", 1, 1, false]; }

    class WP_Post
    {
        public string $post_type = 'post';
        public string $post_name = '';
        public string $post_title = '';
        public string $post_author = '0';
        public string $post_content = 'Some words';
        public string $post_status = 'publish';
        public string $post_password = '';
        public function __construct(public int $ID = 0) {}
    }
    class WP_Term_Query {
        public array $terms;
        public function __construct(array $args) { $this->terms = $GLOBALS['post_tags'][$args['object_ids']] ?? []; }
    }
    class WP_REST_Request {
        public function __construct(private array $params = []) {}
        public function get_param($name) { return $this->params[$name] ?? null; }
    }
    class WP_REST_Response { public function __construct(public $data = null, public $status = 200) {} }

    $src = dirname(__DIR__) . '/src';
    foreach (['Services/ErrorLogger', 'Services/CacheVersion', 'Services/TranslationCache',
        'Features/PostFields', 'Features/TaxonomyFields', 'Helpers/PostAccess', 'Helpers/PostContext', 'Features/RelatedPosts'] as $file) {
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
    function post(int $id, string $slug, string $type = 'post', int $author = 7): WP_Post
    {
        $post = new WP_Post($id);
        $post->post_type = $type;
        $post->post_name = $slug;
        $post->post_title = ucfirst($slug);
        $post->post_author = (string) $author;
        return $GLOBALS['posts'][$id] = $post;
    }
    /**
     * A registered field the way core reads it: its get_callback with the response data built so
     * far, which holds `id` (core always keeps it) and only the core fields `_fields` asks for.
     */
    function field(string $type, string $field, array $data)
    {
        return $GLOBALS['fields'][$type][$field]['get_callback']($data, $field, null, $type);
    }
    function related(int $id, int $limit = 8): WP_REST_Response
    {
        return (new Spoko\EnhancedRestAPI\Features\RelatedPosts())
            ->getRelatedPosts(new WP_REST_Request(['id' => $id, 'limit' => $limit, 'orderby' => 'date']));
    }
}

namespace Spoko\EnhancedRestAPI\Tests\WithoutPolylang {
    use Spoko\EnhancedRestAPI\Features\{PostFields, TaxonomyFields};
    use Spoko\EnhancedRestAPI\Services\{ErrorLogger, TranslationCache};

    $logger = new ErrorLogger();
    $cache = new TranslationCache($logger);

    // Bug 1: author_data works whatever `_fields` holds.
    post(1, 'first');
    post(2, 'page-without-author', 'no_author');
    $postFields = new PostFields($logger, $cache);
    // What registerRestFields() does for each public post type.
    $register = new \ReflectionMethod(PostFields::class, 'registerCommonFields');
    $register->invoke($postFields, 'post');
    $register->invoke($postFields, 'no_author');

    $warnings = [];
    set_error_handler(function (int $no, string $message) use (&$warnings) {
        $warnings[] = $message;
        return true;
    });

    $author = field('post', 'author_data', ['id' => 1]);
    check('_fields=author_data (no author key): author_data is read from the post', ($author['id'] ?? null) === 7
        && $author['name'] === 'Jan' && $author['url'] === '/author/jan/');
    $author = field('post', 'author_data', ['id' => 1, 'author' => 7]);
    check('without _fields: the same author_data', ($author['id'] ?? null) === 7);
    check('a post type without author support still gets null', field('no_author', 'author_data', ['id' => 2]) === null);

    // Audit: media does not show visitors a user core hides (one without a published post).
    $media = function (int $author, array $can = []) use ($logger, $cache): ?array {
        $GLOBALS['can'] = $can;
        post(3, 'image', 'attachment', $author)->post_status = 'inherit';
        $data = (new PostFields($logger, $cache))->getAuthorData(['id' => 3]);
        $GLOBALS['can'] = [];
        return $data;
    };
    $GLOBALS['published_by'] = [7 => 2];
    check('audit: media by an author with published posts shows the author', ($media(7)['id'] ?? null) === 7);
    check('audit: media by a user who published nothing hides the user from guests', $media(8) === null);
    check('audit: a user who may list users still sees that author', ($media(8, ['list_users'])['id'] ?? null) === 8);

    // Second review: the same rule for every status but `publish`, and the answer is remembered per visitor.
    $inStatus = function (string $status, int $author, array $can = [], ?PostFields $fields = null) use ($logger, $cache): ?array {
        $GLOBALS['can'] = $can;
        post(4, 'archived-post', 'post', $author)->post_status = $status;
        $data = ($fields ?? new PostFields($logger, $cache))->getAuthorData(['id' => 4]);
        $GLOBALS['can'] = [];
        return $data;
    };
    check('review: a post in another public status hides an author who published nothing', $inStatus('archived', 8) === null);
    check('review: a post in another public status shows an author with published posts', ($inStatus('archived', 7)['id'] ?? null) === 7);
    check('review: a published post shows its author without counting', ($inStatus('publish', 8)['id'] ?? null) === 8);
    $same = new PostFields($logger, $cache);
    $GLOBALS['user'] = 1;
    $asAdmin = $inStatus('archived', 8, ['list_users'], $same);
    $GLOBALS['user'] = 0;
    check('review: what an administrator may see is not remembered for a guest', ($asAdmin['id'] ?? null) === 8 && $inStatus('archived', 8, [], $same) === null);

    check('no PHP warning or notice', $warnings === []);
    restore_error_handler();

    // Bug 3: category featured_image_urls without Polylang; translations_data needs Polylang.
    $GLOBALS['fields'] = [];
    $GLOBALS['term_meta'][5] = ['featured_image' => '42'];
    (new TaxonomyFields($logger, $cache))->register();
    check('without Polylang: category featured_image_urls is registered', isset($GLOBALS['fields']['category']['featured_image_urls']));
    check('without Polylang: no translations_data', !isset($GLOBALS['fields']['category']['translations_data'])
        && !isset($GLOBALS['fields']['post_tag']['translations_data']));
    check('tags get no featured_image_urls', !isset($GLOBALS['fields']['post_tag']['featured_image_urls']));
    $urls = field('category', 'featured_image_urls', ['id' => 5]);
    check('without Polylang: featured_image_urls has the image URLs', ($urls['full'] ?? '') === 'https://blog.example/img-42-full.jpg'
        && $urls['thumbnail'] === 'https://blog.example/img-42-thumbnail.jpg');
    check('without Polylang: a category without an image gets null', field('category', 'featured_image_urls', ['id' => 6]) === null);

    // Bug 2: related posts without Polylang, by shared tags, then by shared categories.
    $tag = (object) ['term_id' => 100];
    $category = (object) ['term_id' => 200];
    post(10, 'source');
    post(11, 'same-tag');
    post(12, 'same-category');
    post(13, 'unrelated');
    $GLOBALS['post_tags'] = [10 => [$tag], 11 => [$tag]];
    $GLOBALS['post_categories'] = [10 => [$category], 12 => [$category], 20 => [$category]];
    $response = related(10);
    check('without Polylang: 200, not 400', $response->status === 200);
    check('without Polylang: the posts sharing a tag', array_column($response->data, 'id') === [11]);
    check('without Polylang: no language in the query', !isset(end($GLOBALS['queries'])['lang']));

    post(20, 'no-tags');
    $response = related(20);
    check('without Polylang: no shared tag falls back to shared categories', $response->status === 200
        && array_column($response->data, 'id') === [10, 12]);
    check('without Polylang: a post that does not exist is 404', related(999)->status === 404);

    // No post__not_in (Plugin Check: slow query): one post more is asked for and the post itself dropped.
    check('limit 1: the first related post, the post itself left out', array_column(related(10, 1)->data, 'id') === [11]
        && end($GLOBALS['queries'])['posts_per_page'] === 2 && !isset(end($GLOBALS['queries'])['post__not_in']));
    check('limit 1 when the post is not among the results: still one post', array_column(related(20, 1)->data, 'id') === [10]);
    $GLOBALS['post_tags'][21] = [(object) ['term_id' => 101]];
    $GLOBALS['post_categories'][21] = [$category];
    post(21, 'own-tag-only');
    check('a tag only the post itself has falls back to categories', array_column(related(21)->data, 'id') === [10, 12, 20]);
}

namespace {
    // From here on, Polylang is active. Declared at run time (inside `if`), so the half above
    // runs without these functions.
    if (true) {
        function pll_get_post_language($id, $field = 'slug') { return $GLOBALS['languages'][$id] ?? false; }
        function pll_get_term($id, $lang) { return 0; }
    }
}

namespace Spoko\EnhancedRestAPI\Tests\WithPolylang {
    use Spoko\EnhancedRestAPI\Features\TaxonomyFields;
    use Spoko\EnhancedRestAPI\Services\{ErrorLogger, TranslationCache};

    $logger = new ErrorLogger();

    $GLOBALS['fields'] = [];
    (new TaxonomyFields($logger, new TranslationCache($logger)))->register();
    check('with Polylang: translations_data is registered for categories and tags',
        isset($GLOBALS['fields']['category']['translations_data'], $GLOBALS['fields']['post_tag']['translations_data']));
    check('with Polylang: featured_image_urls is still registered', isset($GLOBALS['fields']['category']['featured_image_urls']));
    check('with Polylang: translations_data comes before featured_image_urls, as before',
        array_keys($GLOBALS['fields']['category']) === ['translations_data', 'featured_image_urls']);

    // Related posts with Polylang: unchanged (404 without a language, otherwise the same lookup).
    $GLOBALS['languages'] = [10 => 'pl'];
    $response = related(10);
    check('with Polylang: a post with a language gets its related posts', $response->status === 200
        && array_column($response->data, 'id') === [11]);
    $response = related(12);
    check('with Polylang: a post without a language is still 404', $response->status === 404
        && $response->data === ['error' => 'Post language not found']);

    echo "\n$pass passed, $fail failed\n";
    exit($fail ? 1 : 0);
}
