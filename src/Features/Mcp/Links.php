<?php

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features\Mcp;

use WP_Error;
use WP_Query;

final class Links
{
    private const ALLOWED_POST_TYPES = ['post', 'page'];

    private const ALLOWED_REL_TOKENS = ['nofollow', 'noopener', 'noreferrer', 'ugc', 'sponsored'];

    private const SUGGEST_DEFAULT_LIMIT = 30;

    private const SUGGEST_CANDIDATE_POOL = 200;

    public static function register(): void
    {
        wp_register_ability('spoko/posts-links-list', [
            'label'               => __('List internal links in post', 'spoko-headless-rest-api'),
            'description'         => __('Audit every <a> in a post or page (paragraphs and list items only). Returns href, anchor text, whether it is internal, and a best-effort target_post_id resolved against the post slug — useful before suggesting more internal links.', 'spoko-headless-rest-api'),
            'category'            => 'spoko-content',
            'input_schema'        => self::listInputSchema(),
            'output_schema'       => self::listOutputSchema(),
            'permission_callback' => [self::class, 'canRead'],
            'execute_callback'    => [self::class, 'listLinks'],
            'meta'                => ['mcp' => ['public' => true], 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        wp_register_ability('spoko/posts-links-suggest', [
            'label'               => __('Suggest internal linking opportunities', 'spoko-headless-rest-api'),
            'description'         => __('Scan a post for substrings (word-boundary, case-insensitive) matching titles of other published posts/pages in the same Polylang language, skipping headings, code blocks, and text already inside an <a>. Returns candidate anchors with target_post_id, language-correct relative URL, and occurrence index so you can pass them straight to posts-links-apply.', 'spoko-headless-rest-api'),
            'category'            => 'spoko-content',
            'input_schema'        => self::suggestInputSchema(),
            'output_schema'       => self::suggestOutputSchema(),
            'permission_callback' => [self::class, 'canRead'],
            'execute_callback'    => [self::class, 'suggest'],
            'meta'                => ['mcp' => ['public' => true], 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        wp_register_ability('spoko/posts-links-apply', [
            'label'               => __('Apply internal link edits', 'spoko-headless-rest-api'),
            'description'         => __('Insert and/or remove <a> tags in a post body via a list of operations. target_post_id is automatically resolved to the same-language Polylang counterpart (so an EN post links to the EN translation of the target). dry_run=true returns the diff and counts without saving. Headings, code blocks, captions and existing links are never touched.', 'spoko-headless-rest-api'),
            'category'            => 'spoko-content',
            'input_schema'        => self::applyInputSchema(),
            'output_schema'       => self::applyOutputSchema(),
            'permission_callback' => [self::class, 'canEdit'],
            'execute_callback'    => [self::class, 'apply'],
            'meta'                => ['mcp' => ['public' => true], 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false]],
        ]);
    }

    public static function canRead(array $input): bool|WP_Error
    {
        $id = (int) ($input['post_id'] ?? 0);
        if (!in_array(get_post_type($id), self::ALLOWED_POST_TYPES, true)) {
            return new WP_Error('not_supported', __('Target must be a post or page.', 'spoko-headless-rest-api'), ['status' => 404]);
        }
        if (!current_user_can('read_post', $id)) {
            return new WP_Error('forbidden', __('You cannot read this post.', 'spoko-headless-rest-api'), ['status' => 403]);
        }

        return true;
    }

    public static function canEdit(array $input): bool|WP_Error
    {
        $id = (int) ($input['post_id'] ?? 0);
        if (!in_array(get_post_type($id), self::ALLOWED_POST_TYPES, true)) {
            return new WP_Error('not_supported', __('Target must be a post or page.', 'spoko-headless-rest-api'), ['status' => 404]);
        }
        if (!current_user_can('edit_post', $id)) {
            return new WP_Error('forbidden', __('You cannot edit this post.', 'spoko-headless-rest-api'), ['status' => 403]);
        }

        return true;
    }

    public static function listLinks(array $input): array|WP_Error
    {
        $post = get_post((int) $input['post_id']);
        if (!$post) {
            return new WP_Error('not_found', __('Post does not exist.', 'spoko-headless-rest-api'), ['status' => 404]);
        }

        return ['links' => BlockLinker::collect($post->post_content)];
    }

    public static function suggest(array $input): array|WP_Error
    {
        $post = get_post((int) $input['post_id']);
        if (!$post) {
            return new WP_Error('not_found', __('Post does not exist.', 'spoko-headless-rest-api'), ['status' => 404]);
        }

        $limit          = max(1, min(100, (int) ($input['limit'] ?? self::SUGGEST_DEFAULT_LIMIT)));
        $excludeIds     = array_map('intval', (array) ($input['exclude_post_ids'] ?? []));
        $includeKeyword = (bool) ($input['include_focus_keyword'] ?? false);
        $minLength      = max(3, (int) ($input['min_anchor_length'] ?? 4));

        $excludeIds[] = $post->ID;
        $excludeIds   = array_values(array_unique($excludeIds));

        $candidates = self::collectCandidatePool($post->ID, $excludeIds);

        $existingHrefs    = [];
        $existingTargets  = [];
        foreach (BlockLinker::collect($post->post_content) as $link) {
            $existingHrefs[$link['href']] = true;
            if ($link['target_post_id']) {
                $existingTargets[(int) $link['target_post_id']] = true;
            }
        }

        $needles = [];
        foreach ($candidates as $candidate) {
            if (isset($existingTargets[$candidate['id']])) {
                continue;
            }
            $title = trim($candidate['title']);
            if (mb_strlen($title) >= $minLength) {
                $needles[] = ['title' => $title, 'target_post_id' => $candidate['id']];
            }
            if ($includeKeyword && $candidate['focus_keyword'] !== '') {
                foreach (self::splitFocusKeyword($candidate['focus_keyword']) as $keyword) {
                    if (mb_strlen($keyword) >= $minLength) {
                        $needles[] = ['title' => $keyword, 'target_post_id' => $candidate['id']];
                    }
                }
            }
        }

        $rawMatches = BlockLinker::findMatches($post->post_content, $needles);

        $candidatesById = [];
        foreach ($candidates as $candidate) {
            $candidatesById[$candidate['id']] = $candidate;
        }

        $suggestions = [];
        $seen        = [];
        foreach ($rawMatches as $match) {
            $targetId = (int) $match['target_post_id'];
            $key      = $targetId . '|' . $match['anchor'] . '|' . $match['occurrence_index'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $candidate = $candidatesById[$targetId] ?? null;
            if (!$candidate) {
                continue;
            }
            $resolved = LinkResolver::resolveTarget($targetId, $post->ID);
            if ($resolved['url'] === null) {
                continue;
            }
            if (isset($existingHrefs[$resolved['url']])) {
                continue;
            }

            $suggestions[] = [
                'anchor'           => $match['anchor'],
                'target_post_id'   => $resolved['id'],
                'target_title'     => $resolved['title'] !== '' ? $resolved['title'] : $candidate['title'],
                'target_url'       => $resolved['url'],
                'block_index'      => $match['block_index'],
                'occurrence_index' => $match['occurrence_index'],
                'language'         => $resolved['language'],
                'resolved_from'    => $resolved['resolved_from'],
            ];
        }

        if (count($suggestions) > $limit) {
            $suggestions = array_slice($suggestions, 0, $limit);
        }

        return [
            'post_id'               => $post->ID,
            'candidates_considered' => count($candidates),
            'suggestions'           => $suggestions,
        ];
    }

    public static function apply(array $input): array|WP_Error
    {
        $post = get_post((int) $input['post_id']);
        if (!$post) {
            return new WP_Error('not_found', __('Post does not exist.', 'spoko-headless-rest-api'), ['status' => 404]);
        }

        $operations = $input['operations'] ?? [];
        if (!is_array($operations) || empty($operations)) {
            return new WP_Error('no_operations', __('At least one operation is required.', 'spoko-headless-rest-api'), ['status' => 400]);
        }

        $dryRun       = (bool) ($input['dry_run'] ?? false);
        $content      = $post->post_content;
        $original     = $content;
        $report       = [];
        $totalInsert  = 0;
        $totalRemove  = 0;

        foreach (self::orderNthInserts($operations) as $index => $operation) {
            if (!is_array($operation)) {
                $report[] = ['index' => $index, 'skipped' => 'invalid_operation_shape'];
                continue;
            }
            $op = (string) ($operation['op'] ?? '');

            if ($op === 'insert') {
                $opReport = self::applyInsert($post, $operation, $content);
            } elseif ($op === 'remove') {
                $opReport = self::applyRemove($post, $operation, $content);
            } else {
                $opReport = ['skipped' => 'unknown_op'];
            }

            if (isset($opReport['content'])) {
                $content = $opReport['content'];
                unset($opReport['content']);
            }
            $totalInsert += (int) ($opReport['inserted'] ?? 0);
            $totalRemove += (int) ($opReport['removed'] ?? 0);

            $report[] = ['index' => $index, 'op' => $op] + $opReport;
        }

        $changed     = $content !== $original;
        $postUpdated = false;

        if ($changed && !$dryRun) {
            // wp_update_post() unslashes its input; slash first so backslashes in
            // block attributes (<…) and code survive, as core's REST controller does.
            $result = wp_update_post(wp_slash(['ID' => $post->ID, 'post_content' => $content]), true);
            if (is_wp_error($result)) {
                return $result;
            }
            $postUpdated = true;
        }

        $response = [
            'post_id'        => $post->ID,
            'dry_run'        => $dryRun,
            'post_updated'   => $postUpdated,
            'inserted_count' => $totalInsert,
            'removed_count'  => $totalRemove,
            'operations'     => $report,
        ];

        if ($dryRun && $changed) {
            $response['preview_content'] = $content;
        }

        return $response;
    }

    /**
     * Linking a match hides it from later counts (text inside <a> is skipped), which
     * shifts the nth of every later hit of that anchor. Running each anchor's nth
     * inserts highest-first keeps every nth pointing at the match suggest reported.
     * Other operations keep their slots; keys stay the caller's operation indexes.
     */
    private static function orderNthInserts(array $operations): array
    {
        $slotsByAnchor = [];
        foreach ($operations as $key => $operation) {
            if (is_array($operation) && ($operation['op'] ?? '') === 'insert' && (int) ($operation['nth'] ?? 0) > 0) {
                $slotsByAnchor[trim((string) ($operation['anchor'] ?? ''))][] = $key;
            }
        }

        $sourceForSlot = [];
        foreach ($slotsByAnchor as $slots) {
            $sorted = $slots;
            usort($sorted, static fn ($a, $b) => (int) $operations[$b]['nth'] <=> (int) $operations[$a]['nth']);
            foreach ($slots as $i => $slot) {
                $sourceForSlot[$slot] = $sorted[$i];
            }
        }

        $ordered = [];
        foreach (array_keys($operations) as $slot) {
            $source           = $sourceForSlot[$slot] ?? $slot;
            $ordered[$source] = $operations[$source];
        }

        return $ordered;
    }

    private static function applyInsert(\WP_Post $post, array $operation, string $content): array
    {
        $anchor = trim((string) ($operation['anchor'] ?? ''));
        if ($anchor === '') {
            return ['skipped' => 'missing_anchor', 'inserted' => 0];
        }

        $href             = '';
        $resolvedTargetId = null;
        $resolvedFrom     = null;
        if (!empty($operation['target_post_id'])) {
            $targetId = (int) $operation['target_post_id'];
            if (!in_array(get_post_type($targetId), self::ALLOWED_POST_TYPES, true)) {
                return ['skipped' => 'invalid_target_post_id', 'inserted' => 0, 'target_post_id' => $targetId];
            }
            $resolved = LinkResolver::resolveTarget($targetId, $post->ID);
            if ($resolved['url'] === null) {
                return ['skipped' => 'target_has_no_permalink', 'inserted' => 0, 'target_post_id' => $targetId];
            }
            $href             = $resolved['url'];
            $resolvedTargetId = $resolved['id'];
            $resolvedFrom     = $resolved['resolved_from'];
        } elseif (!empty($operation['href'])) {
            $href = self::sanitizeHref((string) $operation['href']);
            if ($href === '') {
                return ['skipped' => 'invalid_href', 'inserted' => 0];
            }
        } else {
            return ['skipped' => 'missing_target', 'inserted' => 0];
        }

        $rel = self::sanitizeRel((string) ($operation['rel'] ?? ''));
        if ($rel === false) {
            return ['skipped' => 'invalid_rel_token', 'inserted' => 0];
        }

        $result = BlockLinker::insert($content, [
            'anchor'     => $anchor,
            'href'       => $href,
            'rel'        => (string) $rel,
            'title'      => (string) ($operation['title'] ?? ''),
            'occurrence' => $operation['occurrence'] ?? 'first',
            'nth'        => $operation['nth'] ?? 0,
        ]);

        $report = [
            'inserted'   => $result['inserted'],
            'anchor'     => $anchor,
            'href'       => $href,
        ];
        if ($resolvedTargetId !== null) {
            $report['target_post_id'] = $resolvedTargetId;
            if ($resolvedFrom !== null) {
                $report['resolved_from'] = $resolvedFrom;
            }
        }
        if ($result['inserted'] === 0) {
            $report['skipped'] = 'no_anchor_match';
        }

        return $report + ['content' => $result['content']];
    }

    private static function applyRemove(\WP_Post $post, array $operation, string $content): array
    {
        $href         = (string) ($operation['href'] ?? '');
        $targetId     = (int) ($operation['target_post_id'] ?? 0);
        $anchorReq    = trim((string) ($operation['anchor'] ?? ''));

        if ($href === '' && $targetId <= 0) {
            return ['skipped' => 'missing_target_or_href', 'removed' => 0];
        }
        if ($targetId > 0 && !in_array(get_post_type($targetId), self::ALLOWED_POST_TYPES, true)) {
            return ['skipped' => 'invalid_target_post_id', 'removed' => 0, 'target_post_id' => $targetId];
        }

        // insert() links to the same-language translation, so remove must match it too.
        $targetIds = [];
        if ($targetId > 0) {
            $targetIds = array_unique([$targetId, (int) LinkResolver::resolveTarget($targetId, $post->ID)['id']]);
        }

        $result = BlockLinker::remove($content, [
            'href'            => $href,
            'target_post_ids' => $targetIds,
            'anchor'          => $anchorReq,
        ]);

        $report = ['removed' => $result['removed']];
        if ($targetId > 0) {
            $report['target_post_id'] = $targetId;
        }
        if ($href !== '') {
            $report['href'] = $href;
        }
        if ($result['removed'] === 0) {
            $report['skipped'] = 'no_link_match';
        }

        return $report + ['content' => $result['content']];
    }

    /**
     * @return list<array{id:int, title:string, focus_keyword:string}>
     */
    private static function collectCandidatePool(int $sourceId, array $excludeIds): array
    {
        $args = [
            'post_type'      => self::ALLOWED_POST_TYPES,
            'post_status'    => 'publish',
            'posts_per_page' => self::SUGGEST_CANDIDATE_POOL,
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'post__not_in'   => $excludeIds,
            'no_found_rows'  => true,
        ];

        if (function_exists('pll_get_post_language')) {
            $sourceLang = (string) pll_get_post_language($sourceId);
            if ($sourceLang !== '') {
                $args['lang'] = $sourceLang;
            }
        }

        $query     = new WP_Query($args);
        $seoActive = SeoMeta::isActive();
        $pool      = [];
        foreach ($query->posts as $candidate) {
            $pool[] = [
                'id'            => (int) $candidate->ID,
                'title'         => (string) $candidate->post_title,
                'focus_keyword' => $seoActive ? SeoMeta::focusKeyword((int) $candidate->ID) : '',
            ];
        }

        return $pool;
    }

    /**
     * @return list<string>
     */
    private static function splitFocusKeyword(string $value): array
    {
        $parts = preg_split('/\s*,\s*/u', $value) ?: [];

        return array_values(array_filter(array_map('trim', $parts), static fn ($s) => $s !== ''));
    }

    private static function sanitizeHref(string $href): string
    {
        $href = trim($href);
        if ($href === '') {
            return '';
        }
        if (str_starts_with($href, '/')) {
            return $href;
        }

        return (string) esc_url_raw($href);
    }

    /**
     * Returns sanitized rel string, false if any token is disallowed, '' if empty.
     */
    private static function sanitizeRel(string $rel): string|false
    {
        $rel = trim($rel);
        if ($rel === '') {
            return '';
        }
        $tokens = preg_split('/\s+/', $rel) ?: [];
        foreach ($tokens as $token) {
            if (!in_array(strtolower($token), self::ALLOWED_REL_TOKENS, true)) {
                return false;
            }
        }

        return implode(' ', array_map('strtolower', $tokens));
    }

    private static function listInputSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['post_id'],
            'properties' => [
                'post_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Post or page ID to inspect.'],
            ],
        ];
    }

    private static function listOutputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'links' => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'href'           => ['type' => 'string'],
                            'anchor'         => ['type' => 'string'],
                            'is_internal'    => ['type' => 'boolean'],
                            'target_post_id' => ['type' => ['integer', 'null']],
                            'block_index'    => ['type' => 'integer'],
                        ],
                    ],
                ],
            ],
        ];
    }

    private static function suggestInputSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['post_id'],
            'properties' => [
                'post_id'               => ['type' => 'integer', 'minimum' => 1],
                'limit'                 => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => self::SUGGEST_DEFAULT_LIMIT],
                'min_anchor_length'     => ['type' => 'integer', 'minimum' => 3, 'default' => 4, 'description' => 'Skip candidate titles shorter than this many characters to avoid spammy matches like "AI" or "WP".'],
                'include_focus_keyword' => ['type' => 'boolean', 'default' => false, 'description' => 'Also match against the Rank Math focus_keyword of each candidate (comma-separated values are split).'],
                'exclude_post_ids'      => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Candidate post IDs to skip.'],
            ],
        ];
    }

    private static function suggestOutputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'post_id'               => ['type' => 'integer'],
                'candidates_considered' => ['type' => 'integer'],
                'suggestions'           => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'anchor'           => ['type' => 'string'],
                            'target_post_id'   => ['type' => 'integer'],
                            'target_title'     => ['type' => 'string'],
                            'target_url'       => ['type' => 'string'],
                            'block_index'      => ['type' => 'integer'],
                            'occurrence_index' => ['type' => 'integer', 'description' => 'Pass this back as posts-links-apply.operations[].nth to link exactly this match. Counts case-sensitive hits of this anchor in the current content; several nth inserts for one anchor may be sent in any order in one call.'],
                            'language'         => ['type' => ['string', 'null']],
                            'resolved_from'    => ['type' => ['integer', 'null'], 'description' => 'Set when the suggested target_post_id was redirected to a same-language Polylang translation.'],
                        ],
                    ],
                ],
            ],
        ];
    }

    private static function applyInputSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['post_id', 'operations'],
            'properties' => [
                'post_id'    => ['type' => 'integer', 'minimum' => 1],
                'dry_run'    => ['type' => 'boolean', 'default' => false, 'description' => 'When true, return inserted/removed counts and preview_content without saving. Use to validate operations before committing.'],
                'operations' => [
                    'type'        => 'array',
                    'minItems'    => 1,
                    'description' => 'Insert/remove operations applied sequentially. Each operation runs on the result of the previous one.',
                    'items'       => [
                        'type'       => 'object',
                        'required'   => ['op'],
                        'properties' => [
                            'op'             => ['type' => 'string', 'enum' => ['insert', 'remove']],
                            'anchor'         => ['type' => 'string', 'description' => 'Required for insert. For remove, optional disambiguator: only remove links whose visible text matches.'],
                            'target_post_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Post/page to link to. Resolved to same-language Polylang counterpart when available.'],
                            'href'           => ['type' => 'string', 'description' => 'Raw URL alternative to target_post_id. Use only for external links or when you intentionally want the URL to bypass translation resolution.'],
                            'occurrence'     => [
                                // WP's rest_validate_value_from_schema ignores oneOf/anyOf,
                                // so type:[string,integer] is the safe contract here; PHP
                                // coerces "first"/"all"/N/"3" in BlockLinker::occurrenceCount.
                                'type'        => ['string', 'integer'],
                                'description' => 'Accepts "first" (default), "all", or an integer N for "first N occurrences". Ignored when nth is set.',
                            ],
                            'nth'            => ['type' => 'integer', 'minimum' => 1, 'description' => 'Link only the Nth case-sensitive occurrence of anchor (the occurrence_index returned by posts-links-suggest).'],
                            'rel'            => ['type' => 'string', 'description' => 'Space-separated rel tokens. Allowed: nofollow, noopener, noreferrer, ugc, sponsored.'],
                            'title'          => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];
    }

    private static function applyOutputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'post_id'        => ['type' => 'integer'],
                'dry_run'        => ['type' => 'boolean'],
                'post_updated'   => ['type' => 'boolean'],
                'inserted_count' => ['type' => 'integer'],
                'removed_count'  => ['type' => 'integer'],
                'operations'     => [
                    'type'  => 'array',
                    'items' => ['type' => 'object'],
                ],
                'preview_content' => ['type' => 'string', 'description' => 'Only present when dry_run=true and the operations would have changed the post.'],
            ],
        ];
    }
}
