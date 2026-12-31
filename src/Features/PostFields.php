<?php
declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features;

defined('ABSPATH') || exit;

use Spoko\EnhancedRestAPI\Helpers\PostAccess;
use Spoko\EnhancedRestAPI\Services\{ErrorLogger, TranslationCache};

class PostFields
{
    /** Whether visitors may see an author, by user ID, for this request. */
    private array $publicAuthors = [];

    public function __construct(
        private ErrorLogger $logger,
        private TranslationCache $cache
    ) {}

    /**
     * Register REST API fields (called from rest_api_init)
     */
    public function registerRestFields(): void
    {
        $postTypes = get_post_types(['public' => true]);

        foreach ($postTypes as $postType) {
            $this->registerCommonFields($postType);
            if ($postType === 'post') {
                $this->registerPostSpecificFields();
            }
        }

        add_filter('rest_prepare_post', [$this, 'modifyPostLink'], 10, 3);
    }

    private function registerCommonFields(string $postType): void
    {
        register_rest_field($postType, 'author_data', [
            'get_callback' => [$this, 'getAuthorData'],
            'schema' => ['description' => 'Author details', 'type' => 'object']
        ]);

        register_rest_field($postType, 'featured_image_urls', [
            'get_callback' => [$this, 'getFeaturedImageUrls'],
            'schema' => ['description' => 'Featured image URLs', 'type' => 'object']
        ]);

        register_rest_field($postType, 'relative_link', [
            'get_callback' => [$this, 'getRelativeLink'],
            'schema' => ['description' => 'Relative URL', 'type' => 'string']
        ]);

        register_rest_field($postType, 'read_time', [
            'get_callback' => [$this, 'getReadTime'],
            'schema' => ['description' => 'Estimated reading time', 'type' => 'string']
        ]);

        if (function_exists('pll_get_post')) {
            register_rest_field($postType, 'translations_data', [
                'get_callback' => [$this, 'getTranslationsData'],
                'schema' => ['description' => 'Translation details', 'type' => 'object']
            ]);
        }
    }

    private function registerPostSpecificFields(): void
    {
        register_rest_field('post', 'categories_data', [
            'get_callback' => [$this, 'getCategoriesData'],
            'schema' => ['description' => 'Categories data', 'type' => 'array']
        ]);

        register_rest_field('post', 'tags_data', [
            'get_callback' => [$this, 'getTagsData'],
            'schema' => ['description' => 'Tags data', 'type' => 'array']
        ]);
    }

    /**
     * Read from the post, not from the response's `author`: `_fields` leaves that out unless it
     * asks for it (core keeps only `id`). Post types without author support have no `author` in
     * core's response either: null, as before. Null too when core would not show that user to the
     * visitor (canSeeAuthor()): the uploader of a media item, the author of a post in another status.
     */
    public function getAuthorData(array $post): ?array
    {
        try {
            $postObject = get_post($post['id']);
            if (!$postObject || !post_type_supports($postObject->post_type, 'author')) {
                return null;
            }

            $author_id = (int) $postObject->post_author;
            $author = get_userdata($author_id);

            if (!$author || ($postObject->post_status !== 'publish' && !$this->canSeeAuthor($author_id))) {
                return null;
            }

            return [
                'id' => $author_id,
                'name' => $author->display_name,
                'nicename' => $author->user_nicename,
                'slug' => $author->user_nicename,
                'avatar' => get_avatar_url($author_id),
                'description' => $author->description,
                'url' => wp_make_link_relative(get_author_posts_url($author_id, $author->user_nicename))
            ];
        } catch (\Exception $e) {
            $this->logger->logError('Error getting author data', ['post_id' => $post['id'], 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Core's rule for /wp/v2/users/{id}: visitors see only users with a published post. A published
     * post proves that by itself. Media (status `inherit`) and a post in a public status of another
     * plugin do not: their author may have published nothing. The answer depends on who asks.
     */
    private function canSeeAuthor(int $userId): bool
    {
        $key = get_current_blog_id() . ':' . get_current_user_id() . ':' . $userId;

        return $this->publicAuthors[$key] ??= current_user_can('edit_user', $userId)
            || current_user_can('list_users')
            || (int) count_user_posts($userId, get_post_types(['show_in_rest' => true])) > 0;
    }

    public function getFeaturedImageUrls(array $post): ?array
    {
        try {
            if (!has_post_thumbnail($post['id'])) {
                return null;
            }

            $thumbnailId = get_post_thumbnail_id($post['id']);
            $imageSizes = get_intermediate_image_sizes();
            $imageUrls = [];

            foreach ($imageSizes as $size) {
                $imageData = wp_get_attachment_image_src($thumbnailId, $size);
                $imageUrls[$size] = $imageData ? $imageData[0] : null;
            }

            $fullImage = wp_get_attachment_image_src($thumbnailId, 'full');
            $imageUrls['full'] = $fullImage ? $fullImage[0] : null;

            return $imageUrls;
        } catch (\Exception $e) {
            $this->logger->logError('Error getting featured image URLs', ['post_id' => $post['id'], 'error' => $e->getMessage()]);
            return null;
        }
    }

    public function getCategoriesData(array $post): array
    {
        try {
            $categories = wp_get_post_categories($post['id'], ['fields' => 'all']);

            return array_map(function ($category) {
                return [
                    'id' => $category->term_id,
                    'name' => $category->name,
                    'slug' => $category->slug,
                    'description' => $category->description,
                    'count' => $category->count,
                    'parent' => $category->parent,
                    'link' => wp_make_link_relative(get_category_link($category->term_id))
                ];
            }, $categories);
        } catch (\Exception $e) {
            $this->logger->logError('Error getting categories data', ['post_id' => $post['id'], 'error' => $e->getMessage()]);
            return [];
        }
    }

    public function getTagsData(array $post): array
    {
        try {
            $tags = wp_get_post_tags($post['id'], ['fields' => 'all']);

            return array_map(function ($tag) {
                return [
                    'id' => $tag->term_id,
                    'name' => $tag->name,
                    'slug' => $tag->slug,
                    'description' => $tag->description,
                    'count' => $tag->count,
                    'link' => wp_make_link_relative(get_tag_link($tag->term_id))
                ];
            }, $tags);
        } catch (\Exception $e) {
            $this->logger->logError('Error getting tags data', ['post_id' => $post['id'], 'error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Published translations only: drafts, pending, private and scheduled translations are left out,
     * for every reader, because the cached value is shared between users. An attachment counts as
     * published when it is unattached or its parent is (get_post_status() resolves `inherit`).
     */
    public function getTranslationsData(array $post): ?array
    {
        $translations = $this->cache->get('post', $post['id'], fn() => $this->buildTranslationsData($post));

        if ($translations === null) {
            return null;
        }

        // Filtered on read, not when cached: saves make the entry stale (CacheVersion), but a status can
        // also change without one (a direct database write), and the status is checked on every read.
        _prime_post_caches(array_column($translations, 'id'), false, false);

        return array_filter(
            $translations,
            fn(array $translation): bool => get_post_status($translation['id']) === 'publish'
        );
    }

    private function buildTranslationsData(array $post): ?array
    {
        try {
            if (!function_exists('pll_get_post')) {
                return null;
            }

            $translations = [];

            foreach (pll_languages_list() as $lang) {
                $translationId = pll_get_post($post['id'], $lang);
                $translatedPost = $translationId ? get_post($translationId) : null;

                if (!$translatedPost) {
                    continue;
                }

                $translations[$lang] = [
                    'id' => $translationId,
                    'title' => $translatedPost->post_title,
                    'slug' => $translatedPost->post_name,
                    'link' => wp_make_link_relative(get_permalink($translationId)),
                    // Core REST hides the excerpt of a password-protected post; so do we.
                    'excerpt' => $translatedPost->post_password === '' ? $translatedPost->post_excerpt : '',
                    'status' => $translatedPost->post_status,
                    'featured_image' => get_post_thumbnail_id($translationId)
                ];
            }

            return $this->cache->sanitizeData($translations);
        } catch (\Exception $e) {
            $this->logger->logError('Error getting post translations', ['post_id' => $post['id'], 'error' => $e->getMessage()]);
            return null;
        }
    }

    public function getRelativeLink(array $post): string
    {
        try {
            return wp_make_link_relative(get_permalink($post['id']));
        } catch (\Exception $e) {
            $this->logger->logError('Error getting relative link', ['post_id' => $post['id'], 'error' => $e->getMessage()]);
            return '';
        }
    }

    public function getReadTime(array $post): string
    {
        try {
            $postObject = get_post($post['id']);
            // The length of a text is part of it: none for a post whose content the visitor may not
            // read (core sends an empty `content` for a post behind a password).
            if (!$postObject || !PostAccess::canRead($postObject)) {
                return '0 min read';
            }

            $content = $postObject->post_content;
            // Not wp_strip_all_tags(): it also drops script/style text and trims, which would change read_time.
            // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
            $wordCount = count(explode(' ', strip_tags($content))) + 1;
            $readingTime = $wordCount / 200; // Average reading speed: 200 words per minute

            if (is_float($readingTime)) {
                $readingTime = ceil($readingTime);
            }

            return $readingTime . ' min read';
        } catch (\Exception $e) {
            $this->logger->logError('Error calculating read time', ['post_id' => $post['id'], 'error' => $e->getMessage()]);
            return '0 min read';
        }
    }

    public function modifyPostLink(\WP_REST_Response $response, \WP_Post $post): \WP_REST_Response
    {
        try {
            $response->data['link'] = wp_make_link_relative(get_permalink($post->ID));
            return $response;
        } catch (\Exception $e) {
            $this->logger->logError('Error modifying post link', ['post_id' => $post->ID, 'error' => $e->getMessage()]);
            return $response;
        }
    }
}