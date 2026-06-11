<?php

declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features\Mcp;

/**
 * Gutenberg-block-safe insert/remove/inspect of <a> in post content.
 *
 * We only mutate paragraph and list-item leaf blocks. Headings, code,
 * preformatted, images, captions and embeds are skipped on purpose so
 * the model cannot accidentally inject anchors into SEO-sensitive
 * or rendered-as-code regions. The transform skips text inside an
 * existing <a>/<code>/<kbd> tag (so we never double-link or break a
 * code snippet that happens to mention a post title).
 */
final class BlockLinker
{
    private const LEAF_BLOCK_NAMES = ['core/paragraph', 'core/list-item'];

    private const SKIP_TAGS = ['a', 'code', 'kbd'];

    public static function insert(string $content, array $args): array
    {
        $anchor = trim((string) ($args['anchor'] ?? ''));
        $href   = (string) ($args['href'] ?? '');
        if ($anchor === '' || $href === '') {
            return ['content' => $content, 'inserted' => 0];
        }

        $needed = self::occurrenceCount($args['occurrence'] ?? 'first');
        if ($needed <= 0) {
            return ['content' => $content, 'inserted' => 0];
        }

        $rel        = isset($args['rel']) ? (string) $args['rel'] : '';
        $titleAttr  = isset($args['title']) ? (string) $args['title'] : '';
        $inserted   = 0;
        $pattern    = '/(?<![\p{L}\p{N}_])' . preg_quote($anchor, '/') . '(?![\p{L}\p{N}_])/u';

        $blocks    = parse_blocks($content);
        $newBlocks = self::walkLeafBlocks(
            $blocks,
            static function (string $html) use ($pattern, &$needed, &$inserted, $href, $rel, $titleAttr): string {
                return self::transformText(
                    $html,
                    static function (string $text) use ($pattern, &$needed, &$inserted, $href, $rel, $titleAttr): string {
                        if ($needed <= 0) {
                            return $text;
                        }

                        return preg_replace_callback(
                            $pattern,
                            static function ($match) use (&$needed, &$inserted, $href, $rel, $titleAttr): string {
                                if ($needed <= 0) {
                                    return $match[0];
                                }
                                $needed--;
                                $inserted++;

                                $attrs = sprintf(' href="%s"', esc_url($href));
                                if ($rel !== '') {
                                    $attrs .= sprintf(' rel="%s"', esc_attr($rel));
                                }
                                if ($titleAttr !== '') {
                                    $attrs .= sprintf(' title="%s"', esc_attr($titleAttr));
                                }

                                return '<a' . $attrs . '>' . $match[0] . '</a>';
                            },
                            $text
                        ) ?? $text;
                    }
                );
            }
        );

        return [
            'content'  => serialize_blocks($newBlocks),
            'inserted' => $inserted,
        ];
    }

    public static function remove(string $content, array $args): array
    {
        $href      = (string) ($args['href'] ?? '');
        $targetId  = (int) ($args['target_post_id'] ?? 0);
        $anchorReq = trim((string) ($args['anchor'] ?? ''));

        if ($href === '' && $targetId <= 0) {
            return ['content' => $content, 'removed' => 0];
        }

        $removed   = 0;
        $blocks    = parse_blocks($content);
        $newBlocks = self::walkLeafBlocks(
            $blocks,
            static function (string $html) use ($href, $targetId, $anchorReq, &$removed): string {
                return preg_replace_callback(
                    '#<a\b([^>]*)>(.*?)</a>#is',
                    static function (array $m) use ($href, $targetId, $anchorReq, &$removed): string {
                        $attrs   = $m[1];
                        $inner   = $m[2];
                        $hrefVal = self::extractHref($attrs);
                        if ($hrefVal === '') {
                            return $m[0];
                        }

                        $hrefHit   = $href !== '' && $hrefVal === $href;
                        $targetHit = false;
                        if (!$hrefHit && $targetId > 0) {
                            $resolved  = LinkResolver::postIdFromUrl($hrefVal);
                            $targetHit = $resolved === $targetId;
                        }
                        if (!$hrefHit && !$targetHit) {
                            return $m[0];
                        }

                        if ($anchorReq !== '') {
                            $plainAnchor = trim(html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                            if (strcasecmp($plainAnchor, $anchorReq) !== 0) {
                                return $m[0];
                            }
                        }

                        $removed++;

                        return $inner;
                    },
                    $html
                ) ?? $html;
            }
        );

        return [
            'content' => serialize_blocks($newBlocks),
            'removed' => $removed,
        ];
    }

    public static function collect(string $content): array
    {
        $links     = [];
        $blockIdx  = -1;
        $blocks    = parse_blocks($content);

        self::walkLeafBlocks(
            $blocks,
            static function (string $html) use (&$links, &$blockIdx): string {
                $blockIdx++;
                if (preg_match_all('#<a\b([^>]*)>(.*?)</a>#is', $html, $matches, PREG_SET_ORDER)) {
                    foreach ($matches as $m) {
                        $href = self::extractHref($m[1]);
                        if ($href === '') {
                            continue;
                        }
                        $anchor   = trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                        $internal = LinkResolver::isInternalUrl($href);
                        $links[]  = [
                            'href'           => $href,
                            'anchor'         => $anchor,
                            'is_internal'    => $internal,
                            'target_post_id' => $internal ? LinkResolver::postIdFromUrl($href) : null,
                            'block_index'    => $blockIdx,
                        ];
                    }
                }

                return $html;
            }
        );

        return $links;
    }

    public static function findMatches(string $content, array $needles): array
    {
        if (empty($needles)) {
            return [];
        }

        // Sorting by title length desc + ordered alternation means PCRE prefers
        // longer matches first ("iPhone 15" before "iPhone"). Same-title
        // candidates collapse — last writer wins, but the lookup intentionally
        // keeps the first-seen ID so input order is the tiebreaker.
        $needleList = [];
        foreach ($needles as $needle) {
            $title = trim((string) ($needle['title'] ?? ''));
            $id    = (int) ($needle['target_post_id'] ?? 0);
            if ($title === '' || $id <= 0 || mb_strlen($title) < 3) {
                continue;
            }
            $needleList[] = ['title' => $title, 'id' => $id];
        }
        if (empty($needleList)) {
            return [];
        }
        usort($needleList, static fn ($a, $b) => mb_strlen($b['title']) <=> mb_strlen($a['title']));

        $lookup = [];
        $alts   = [];
        foreach ($needleList as $entry) {
            $key = mb_strtolower($entry['title']);
            if (!isset($lookup[$key])) {
                $lookup[$key] = $entry['id'];
            }
            $alts[] = preg_quote($entry['title'], '/');
        }
        $pattern = '/(?<![\p{L}\p{N}_])(?:' . implode('|', $alts) . ')(?![\p{L}\p{N}_])/iu';

        $matches     = [];
        $occurrences = [];
        $blockIdx    = -1;
        $blocks      = parse_blocks($content);

        self::walkLeafBlocks(
            $blocks,
            static function (string $html) use ($pattern, $lookup, &$matches, &$occurrences, &$blockIdx): string {
                $blockIdx++;
                self::transformText(
                    $html,
                    static function (string $text) use ($pattern, $lookup, &$matches, &$occurrences, $blockIdx): string {
                        if (preg_match_all($pattern, $text, $mm)) {
                            foreach ($mm[0] as $hit) {
                                $id = $lookup[mb_strtolower($hit)] ?? null;
                                if ($id === null) {
                                    continue;
                                }
                                $occurrences[$id] = ($occurrences[$id] ?? 0) + 1;
                                $matches[]        = [
                                    'anchor'           => $hit,
                                    'target_post_id'   => $id,
                                    'block_index'      => $blockIdx,
                                    'occurrence_index' => $occurrences[$id],
                                ];
                            }
                        }

                        return $text;
                    }
                );

                return $html;
            }
        );

        return $matches;
    }

    // serialize_blocks() reconstructs leaf blocks from innerContent and ignores
    // innerHTML in some WP versions; we update both to stay safe across versions.
    private static function walkLeafBlocks(array $blocks, callable $transform): array
    {
        foreach ($blocks as &$block) {
            $name = $block['blockName'] ?? null;

            if (in_array($name, self::LEAF_BLOCK_NAMES, true)) {
                $html = (string) ($block['innerHTML'] ?? '');
                if ($html !== '') {
                    $newHtml             = $transform($html);
                    $block['innerHTML']  = $newHtml;
                    if (isset($block['innerContent']) && is_array($block['innerContent'])) {
                        foreach ($block['innerContent'] as $i => $chunk) {
                            if (is_string($chunk) && $chunk === $html) {
                                $block['innerContent'][$i] = $newHtml;
                            }
                        }
                    }
                }
            }

            if (!empty($block['innerBlocks'])) {
                $block['innerBlocks'] = self::walkLeafBlocks($block['innerBlocks'], $transform);
            }
        }

        return $blocks;
    }

    // Splits on raw tag boundaries and tracks depth of <a>/<code>/<kbd> so the
    // mutator never touches text inside those — prevents double-linking and
    // accidental edits to code samples.
    private static function transformText(string $html, callable $mutator): string
    {
        $parts = preg_split('/(<[^>]+>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts)) {
            return $html;
        }
        $skipDepth = 0;

        foreach ($parts as $i => $part) {
            if ($part === '') {
                continue;
            }
            if ($part[0] === '<' && substr($part, -1) === '>') {
                $skipDepth = self::adjustSkipDepth($part, $skipDepth);
                continue;
            }
            if ($skipDepth === 0) {
                $parts[$i] = $mutator($part);
            }
        }

        return implode('', $parts);
    }

    private static function adjustSkipDepth(string $tag, int $depth): int
    {
        if (preg_match('#^<\s*/\s*([a-zA-Z0-9]+)\s*>#', $tag, $m)) {
            if (in_array(strtolower($m[1]), self::SKIP_TAGS, true)) {
                return max(0, $depth - 1);
            }

            return $depth;
        }
        if (preg_match('#^<\s*([a-zA-Z0-9]+)\b#', $tag, $m)) {
            if (in_array(strtolower($m[1]), self::SKIP_TAGS, true) && !str_ends_with(rtrim($tag, '>'), '/')) {
                return $depth + 1;
            }
        }

        return $depth;
    }

    private static function extractHref(string $attrs): string
    {
        if (!preg_match('#\bhref\s*=\s*(["\'])(.*?)\1#i', $attrs, $hm)) {
            return '';
        }

        return html_entity_decode($hm[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function occurrenceCount(int|string $occurrence): int
    {
        if (is_int($occurrence)) {
            return max(0, $occurrence);
        }
        $value = trim($occurrence);
        if ($value === 'all') {
            return PHP_INT_MAX;
        }
        if ($value === 'first' || $value === '') {
            return 1;
        }
        if (ctype_digit($value)) {
            return max(0, (int) $value);
        }

        return 1;
    }
}
