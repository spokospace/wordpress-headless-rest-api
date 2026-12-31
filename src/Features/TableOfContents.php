<?php
declare(strict_types=1);

namespace Spoko\EnhancedRestAPI\Features;

defined('ABSPATH') || exit;

use Spoko\EnhancedRestAPI\Helpers\{PostAccess, PostContext};
use Spoko\EnhancedRestAPI\Services\ErrorLogger;

class TableOfContents
{
    private const REST_NAMESPACE = 'spoko/v1';
    private const REST_ROUTE = '/(?P<type>posts|pages)/(?P<id>\d+)/toc';

    public function __construct(
        private ErrorLogger $logger
    ) {}

    /**
     * Register REST API fields and filters (called from rest_api_init)
     */
    public function registerRestFields(): void
    {
        // Check if feature is enabled
        if (!get_option('spoko_rest_toc_enabled', true)) {
            return;
        }

        // Add content filter for frontend display
        add_filter('the_content', [$this, 'addHeaderAnchors']);

        // Add filter for REST API responses to ensure headings have IDs
        add_filter('rest_prepare_post', [$this, 'addHeaderAnchorsToRestAPI'], 20, 3);
        add_filter('rest_prepare_page', [$this, 'addHeaderAnchorsToRestAPI'], 20, 3);
    }

    public function registerRestRoutes(): void
    {
        if (!get_option('spoko_rest_toc_enabled', true)) {
            return;
        }

        register_rest_route(
            self::REST_NAMESPACE,
            self::REST_ROUTE,
            [
                'methods' => 'GET',
                'callback' => [$this, 'getTableOfContents'],
                // Public and read-only. What a visitor gets is decided in the callback: only the
                // headings of a post they may read (PostAccess).
                'permission_callback' => '__return_true',
                'args' => [
                    'type' => [
                        'required' => true,
                        'type' => 'string',
                        'enum' => ['posts', 'pages']
                    ],
                    'id' => [
                        'required' => true,
                        'type' => 'integer',
                        'validate_callback' => fn($param) => is_numeric($param) && $param > 0
                    ]
                ]
            ]
        );
    }

    public function getTableOfContents(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $post_id = (int) $request->get_param('id');
            $post = get_post($post_id);
            $type = $request->get_param('type') === 'pages' ? 'page' : 'post';

            // Only a post of the type in the address, and one the visitor may read: no headings of
            // drafts, private or password-protected posts. Unreadable posts look missing.
            if (!$post || $post->post_type !== $type || !PostAccess::canRead($post)) {
                return new \WP_REST_Response(['error' => 'Post not found'], 404);
            }

            // Core's filter: the TOC reads the rendered content, anchors included. With the post as the
            // global post, so a plugin that restricts the content restricts its headings too.
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            $content = PostContext::with($post, static fn() => apply_filters('the_content', $post->post_content));
            $toc = $this->extractHeadingsFromProcessedContent($content);

            return new \WP_REST_Response([
                'toc' => $toc
            ], 200);

        } catch (\Exception $e) {
            $this->logger->logError("TOC Error", [
                'post_id' => $post_id ?? null,
                'error' => $e->getMessage()
            ]);
            return new \WP_REST_Response(['error' => 'Internal server error'], 500);
        }
    }

    /**
     * A heading with its attributes (2) and inner HTML (3). A quoted attribute value may hold `>`
     * (`title="a > b"`), so the opening tag ends at the first `>` outside one. A quote opens a value
     * only right after `=`, as in a browser; anywhere else it is an ordinary character.
     */
    private const HEADING = '/<h([1-6])((?>[^>=]++|=\s*+(?:"[^"]*+"|\'[^\']*+\')|=)*+)>(.*?)<\/h\1>/i';

    /**
     * A `the_content` filter: whatever is passed that is not text goes back as it came.
     */
    public function addHeaderAnchors(mixed $content): mixed
    {
        if (!is_string($content) || $content === '') {
            return $content;
        }

        $usedIds = [];
        $idCounters = [];
        $headingHierarchy = []; // Track heading hierarchy for contextual IDs

        // Find all headers and process them sequentially
        $matches = $this->headings($content);

        // Process matches in reverse order to avoid position shifts when replacing
        $matches = array_reverse($matches);
        
        // First pass: collect all headings to understand structure
        $allHeadings = [];
        foreach (array_reverse($matches) as $match) {
            $level = (int)$match[1][0];
            $title = wp_strip_all_tags($match[3][0]);
            $baseId = $this->slugify($title);
            
            $allHeadings[] = [
                'level' => $level,
                'title' => $title,
                'baseId' => $baseId,
                'match' => $match
            ];
        }
        
        // Build hierarchy and track duplicates
        $titleCounts = [];
        $hierarchicalContext = [];
        
        foreach ($allHeadings as $i => $heading) {
            $baseId = $heading['baseId'];
            $level = $heading['level'];
            
            // Count occurrences of each title
            if (!isset($titleCounts[$baseId])) {
                $titleCounts[$baseId] = 0;
            }
            $titleCounts[$baseId]++;
            
            // Build hierarchical context - find closest parent heading
            $parentContext = '';
            for ($j = $i - 1; $j >= 0; $j--) {
                if ($allHeadings[$j]['level'] < $level) {
                    $parentContext = $allHeadings[$j]['baseId'];
                    break;
                }
            }
            
            $hierarchicalContext[$i] = $parentContext;
        }

        // Second pass: generate IDs and replace content
        foreach ($matches as $matchIndex => $match) {
            $headingIndex = count($matches) - 1 - $matchIndex;
            $fullMatch = $match[0][0];
            $offset = $match[0][1];
            $level = $match[1][0];
            $attrs = $match[2][0];
            $title = wp_strip_all_tags($match[3][0]);
            $baseId = $this->slugify($title);
            
            // The opening tag as a browser reads it.
            $tag = $match['tag'];

            // The heading's own ID: decoded, whatever its quotes, and not a `data-id`.
            $currentId = $tag->get_attribute('id');
            if (is_string($currentId) && $currentId !== '') {
                if (!isset($usedIds[$currentId])) {
                    // First occurrence of this ID: the heading stays as it is.
                    $usedIds[$currentId] = true;
                    continue;
                }

                // Used before: number it until it is unique.
                $idCounters[$currentId] ??= 1;
                do {
                    $idCounters[$currentId]++;
                    $newId = $currentId . '-' . $idCounters[$currentId];
                } while (isset($usedIds[$newId]));

                $usedIds[$newId] = true;

                // The HTML API replaces the value inside the tag and escapes it. Nothing else in the
                // tag is touched, so text that was part of the old value cannot become an attribute.
                $tag->set_attribute('id', $newId);
                $content = substr_replace($content, $tag->get_updated_html() . $match[3][0] . "</h{$level}>", $offset, strlen($fullMatch));
                continue;
            }

            // Header doesn't have ID - generate one with hierarchical context if needed
            $finalId = $baseId;

            // If this title appears multiple times, use hierarchical naming
            if ($titleCounts[$baseId] > 1) {
                $parentContext = $hierarchicalContext[$headingIndex];
                if (!empty($parentContext)) {
                    // Create flattened hierarchical ID: parent-context-title
                    $finalId = $parentContext . '-' . $baseId;
                }
            }

            // Ensure uniqueness (fallback to numbered system if hierarchical ID is still duplicate)
            $counter = 1;
            $originalId = $finalId;
            while (isset($usedIds[$finalId])) {
                $counter++;
                $finalId = $originalId . '-' . $counter;
            }

            $usedIds[$finalId] = true;

            // Replace in content using substr_replace for exact position
            $newHeader = $this->withGeneratedId($tag, $level, $attrs, $finalId) . $match[3][0] . "</h{$level}>";
            $content = substr_replace($content, $newHeader, $offset, strlen($fullMatch));
        }

        return $content;
    }

    /**
     * Add header anchors to REST API responses
     * This ensures the content.rendered field has proper heading IDs
     */
    public function addHeaderAnchorsToRestAPI(\WP_REST_Response $response, \WP_Post $post, \WP_REST_Request $request): \WP_REST_Response
    {
        $data = $response->get_data();
        
        // Process the rendered content to add header anchors
        if (isset($data['content']['rendered'])) {
            $original_content = $data['content']['rendered'];
            
            // Add header anchors directly to the already rendered content
            $content_with_anchors = $this->addHeaderAnchors($original_content);
            
            // Only update if content actually changed
            if ($content_with_anchors !== $original_content) {
                $data['content']['rendered'] = $content_with_anchors;
                $response->set_data($data);
            }
        }
        
        return $response;
    }

    /**
     * Extract headings from content that already has ID attributes added
     * This ensures the TOC uses the exact same IDs as in the processed content
     */
    private function extractHeadingsFromProcessedContent(string $content): array
    {
        $currentLevel = 0;
        $structure = [];
        $stack = [&$structure];

        // Every heading with an ID, as addHeaderAnchors() left them.
        foreach ($this->headings($content) as $match) {
            $id = $match['tag']->get_attribute('id');
            if (!is_string($id) || $id === '') {
                continue;
            }

            $level = (int)$match[1][0];
            // As it stands in an HTML attribute, which is what this field has always held. Every `&`
            // is encoded, so the text decodes back to exactly this ID: esc_attr() keeps what looks
            // like an entity, and would turn the ID `a&amp;b` into the text for the ID `a&b`.
            $id = htmlspecialchars($id, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $title = wp_strip_all_tags($match[3][0]);
            $title_html = $match[3][0]; // Preserve HTML formatting

            $item = [
                'title' => $title,
                'title_html' => $title_html,
                'anchor' => $id,
                'level' => $level,
                'children' => []
            ];

            // Adjust the stack based on heading levels
            while ($level <= $currentLevel && isset($stack[1])) {
                array_pop($stack);
                $currentLevel--;
            }

            $currentParent = &$stack[count($stack) - 1];
            $currentParent[] = $item;
            $stack[] = &$currentParent[count($currentParent) - 1]['children'];
            $currentLevel = $level;
        }

        return $structure;
    }

    /**
     * The headings of $content: the HEADING matches that are heading tags of the document. The
     * pattern alone also matches text that only looks like a heading, inside an attribute value
     * (`data-html="<h2>…</h2>"`), a script, a textarea or a comment; an ID written there would end the
     * attribute early and turn what follows into markup. So WordPress's HTML API reads the text before
     * each match: a tag can start there only when that text is complete HTML.
     *
     * @return list<array> Each as preg_match() with PREG_OFFSET_CAPTURE gives it ([text, offset] of
     *                     the heading, its level, attributes and inner HTML), plus 'tag': the opening
     *                     tag in the HTML API.
     */
    private function headings(string $content): array
    {
        $headings = [];
        $position = 0; // Where the next match is looked for.
        $complete = 0; // The content up to here is complete HTML.

        while (preg_match(self::HEADING, $content, $match, PREG_OFFSET_CAPTURE, $position)) {
            [$text, $offset] = $match[0];

            $before = new \WP_HTML_Tag_Processor(substr($content, $complete, $offset - $complete));
            while ($before->next_token()) {
                continue;
            }
            if ($before->paused_at_incomplete_token()) {
                // Inside something else. A heading of the document may start within this text.
                $position = $offset + 1;
                continue;
            }

            $complete = $offset;
            $position = $offset + strlen($text);

            // Not a heading after all (`<h2class="x">`): left alone.
            $tag = $this->openingTag($match[1][0], $match[2][0]);
            if ($tag !== null) {
                $headings[] = $match + ['tag' => $tag];
            }
        }

        return $headings;
    }

    /**
     * A heading's opening tag in WordPress's HTML API, which reads attributes as a browser does (any
     * quotes, entities decoded, `data-id` is not `id`) and escapes what it writes. Null when the text
     * is not an `<h1>`–`<h6>` tag after all, e.g. `<h2class="x">`.
     */
    private function openingTag(string $level, string $attrs): ?\WP_HTML_Tag_Processor
    {
        $tag = new \WP_HTML_Tag_Processor("<h{$level}{$attrs}>");

        return $tag->next_tag() && $tag->get_tag() === "H{$level}" ? $tag : null;
    }

    /**
     * The opening tag with a generated ID. The ID goes after the other attributes, where the plugin
     * has always put it, so existing markup stays the same byte for byte. Where the heading already
     * has an empty `id` (a second one would be ignored, and added again on every run), or the text
     * added would not become its ID (`<h2 class=>` would take it as the class), the HTML API sets it.
     */
    private function withGeneratedId(\WP_HTML_Tag_Processor $tag, string $level, string $attrs, string $id): string
    {
        $appended = $attrs . ' id="' . esc_attr($id) . '"';
        if ($tag->get_attribute('id') === null && $this->openingTag($level, $appended)?->get_attribute('id') === $id) {
            return "<h{$level}{$appended}>";
        }

        $tag->set_attribute('id', $id);

        return $tag->get_updated_html();
    }

    private function slugify(string $text): string
    {
        // Handle Polish characters manually if transliterator is not available
        $polishChars = [
            'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n',
            'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
            'Ą' => 'A', 'Ć' => 'C', 'Ę' => 'E', 'Ł' => 'L', 'Ń' => 'N',
            'Ó' => 'O', 'Ś' => 'S', 'Ź' => 'Z', 'Ż' => 'Z'
        ];
        
        // Replace Polish characters first
        $text = str_replace(array_keys($polishChars), array_values($polishChars), $text);
        
        // Try to use transliterator if available, otherwise use manual replacements
        if (class_exists('Transliterator')) {
            $text = transliterator_transliterate('Any-Latin; Latin-ASCII', $text) ?: $text; // False on broken UTF-8.
        }
        
        // Convert to lowercase
        $text = strtolower($text);
        
        // Replace spaces and other characters with hyphens
        $text = preg_replace('/[^a-z0-9-]/', '-', $text);
        
        // Remove multiple consecutive hyphens
        $text = preg_replace('/-+/', '-', $text);
        
        // Remove leading and trailing hyphens
        $text = trim($text, '-');
        
        return $text;
    }
}