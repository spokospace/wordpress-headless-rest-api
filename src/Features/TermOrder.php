<?php
declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features;

defined('ABSPATH') || exit;

use Spoko\EnhancedRestAPI\Services\ErrorLogger;

class TermOrder
{
    private const TAXONOMIES = ['category', 'post_tag'];

    /**
     * Autoloaded option that remembers whether wp_terms has a term_order column:
     * ['column' => bool, 'checked' => unix time].
     */
    private const COLUMN_OPTION = 'spoko_rest_term_order_column';

    /** The column check is redone after this long, whatever happened in between. */
    private const COLUMN_CHECK_TTL = DAY_IN_SECONDS;

    /** Term meta read when the column is missing. */
    private const META_KEY = 'term_order';

    private ?bool $hasColumn = null;

    public function __construct(
        private ErrorLogger $logger
    ) {}

    public function register(): void
    {
        // Core has no wp_terms.term_order column; term-ordering plugins add it. Without it the
        // ordering by that column would fail in SQL, so only the field stays (read from term meta).
        $hasColumn = $this->hasColumn();

        foreach (self::TAXONOMIES as $taxonomy) {
            add_filter("rest_prepare_{$taxonomy}", [$this, 'modifyTermLink'], 10, 3);
            register_rest_field($taxonomy, 'term_order', [
                'get_callback' => [$this, 'getTermOrder'],
                'schema' => [
                    'description' => 'Term display order',
                    'type' => 'integer',
                    'default' => 0,
                    'orderby' => true
                ],
            ]);
            if ($hasColumn) {
                add_filter("rest_{$taxonomy}_collection_params", [$this, 'addOrderParam']);
            }
        }

        if ($hasColumn) {
            add_filter('terms_clauses', [$this, 'modifyTermsClauses'], 10, 3);
            add_filter('get_terms_args', [$this, 'setDefaultTermOrder'], 10, 2);
        }
    }

    /**
     * Check the column again on the next request: a plugin was activated, deactivated or deleted.
     * When that happened for the whole network (network activation, plugin deletion), every site
     * checks again, since a term-ordering plugin then changes the terms table of each one.
     *
     * @param string $plugin      Unused (the hook's plugin file).
     * @param bool   $networkWide Whether the change applies to every site of the network.
     */
    public static function forgetColumnCheck(string $plugin = '', bool $networkWide = false): void
    {
        if (!$networkWide || !is_multisite()) {
            delete_option(self::COLUMN_OPTION);
            return;
        }

        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
            switch_to_blog((int) $siteId);
            delete_option(self::COLUMN_OPTION);
            restore_current_blog();
        }
    }

    /**
     * Whether wp_terms has a term_order column. Kept in an autoloaded option, so a request pays no
     * query; checked again once a day and after forgetColumnCheck().
     */
    private function hasColumn(): bool
    {
        return $this->hasColumn ??= self::checkColumn();
    }

    private static function checkColumn(): bool
    {
        $cached = get_option(self::COLUMN_OPTION);
        if (is_array($cached) && isset($cached['column'], $cached['checked'])
            && $cached['checked'] > time() - self::COLUMN_CHECK_TTL) {
            return (bool) $cached['column'];
        }

        global $wpdb;
        // A schema check: no WordPress API covers it, and the result is stored in an option.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $exists = (bool) $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$wpdb->terms} LIKE %s", 'term_order'));
        update_option(self::COLUMN_OPTION, ['column' => $exists, 'checked' => time()], true);

        return $exists;
    }

    public function addOrderParam(array $params): array
    {
        $params['orderby']['enum'][] = 'term_order';
        return $params;
    }

    public function modifyTermsClauses(array $clauses, array $taxonomies, array $args): array
    {
        if (isset($args['orderby']) && $args['orderby'] === 'term_order') {
            $clauses['orderby'] = 'ORDER BY t.term_order, t.term_id';
        }
        return $clauses;
    }

    public function setDefaultTermOrder(array $args, array $taxonomies): array
    {
        if (empty($args['orderby']) && array_intersect(self::TAXONOMIES, (array)$taxonomies)) {
            $args['orderby'] = 'term_order';
            $args['order'] = 'ASC';
        }
        return $args;
    }

    /**
     * The column's value from the cached term (term queries select t.*), the order the
     * orderby=term_order queries sort by. Without the column: the term_order term meta, or 0.
     */
    public function getTermOrder(array $term): int
    {
        $termId = (int) $term['id'];

        if (!$this->hasColumn()) {
            return (int) get_term_meta($termId, self::META_KEY, true);
        }

        $object = get_term($termId);

        return $object instanceof \WP_Term ? (int) ($object->term_order ?? 0) : 0;
    }

    public function modifyTermLink(\WP_REST_Response $response, \WP_Term $term): \WP_REST_Response
    {
        try {
            $response->data['link'] = wp_make_link_relative(get_term_link($term));
            return $response;
        } catch (\Exception $e) {
            $this->logger->logError('Error modifying term link', ['term_id' => $term->term_id, 'error' => $e->getMessage()]);
            return $response;
        }
    }
}