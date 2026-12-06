<?php
declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features;

defined('ABSPATH') || exit;

use Spoko\EnhancedRestAPI\Services\ErrorLogger;

class TermOrder
{
    private const TAXONOMIES = ['category', 'post_tag'];

    /** Autoloaded option that remembers whether wp_terms has a term_order column ('1' or '0'). */
    private const COLUMN_OPTION = 'spoko_rest_term_order_column';

    public function __construct(
        private ErrorLogger $logger
    ) {}

    public function register(): void
    {
        // Core has no wp_terms.term_order column; term-ordering plugins add it. Without it the
        // ordering by that column would fail in SQL, so only the field (always 0) stays.
        $hasColumn = self::hasTermOrderColumn();

        foreach (self::TAXONOMIES as $taxonomy) {
            add_filter("rest_prepare_{$taxonomy}", [$this, 'modifyTermLink'], 10, 3);
            register_rest_field($taxonomy, 'term_order', [
                'get_callback' => [$this, 'getTermOrder'],
                'schema' => [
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
     * Check the column again on the next request (after a plugin is activated or deactivated).
     */
    public static function forgetColumnCheck(): void
    {
        delete_option(self::COLUMN_OPTION);
    }

    /**
     * Whether wp_terms has a term_order column. Checked once and kept in an autoloaded option,
     * so later requests pay no query; forgetColumnCheck() clears it.
     */
    private static function hasTermOrderColumn(): bool
    {
        $cached = get_option(self::COLUMN_OPTION);
        if ($cached === '1' || $cached === '0') {
            return $cached === '1';
        }

        global $wpdb;
        // A schema check: no WordPress API covers it, and the result is stored in an option.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $exists = (bool) $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$wpdb->terms} LIKE %s", 'term_order'));
        update_option(self::COLUMN_OPTION, $exists ? '1' : '0', true);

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
     * The column's value from the cached term (term queries select t.*), 0 without the column.
     */
    public function getTermOrder(array $term): int
    {
        $object = get_term((int) $term['id']);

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