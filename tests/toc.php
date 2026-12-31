<?php
/**
 * Tests for the heading IDs the table of contents feature writes into post content, and for the
 * anchors it reads back. The plugin edits heading tags with WordPress's HTML API, so these tests load
 * the real WP_HTML_Tag_Processor from a WordPress copy; the other WordPress functions are stubbed.
 *
 * Run: WP_CORE_DIR=/path/to/wordpress php tests/toc.php
 * (the folder that holds wp-includes; without it the tests are skipped)
 */

declare(strict_types=1);

namespace {
    const ABSPATH = __DIR__ . '/';

    $core = rtrim((string) getenv('WP_CORE_DIR'), '/\\');
    if ($core === '' || !is_file("$core/wp-includes/html-api/class-wp-html-tag-processor.php")) {
        echo "SKIP: set WP_CORE_DIR to a WordPress folder (it needs wp-includes/html-api).\n";
        exit(0);
    }

    function get_option($name, $default = false) { return $default; }
    function add_filter($hook, $callback, $priority = 10, $args = 1) {}
    function __($text, $domain = 'default') { return $text; }
    function _doing_it_wrong($function, $message, $version) { throw new \LogicException("$function: $message"); }
    function wp_strip_all_tags($text) { return trim(strip_tags((string) $text)); }
    function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8', false); }
    function esc_url($url) { return $url; }
    function wp_kses_uri_attributes() { return ['href', 'src', 'action', 'cite', 'poster']; }
    // WordPress 6.9 and 7.0 call this while utf8.php loads; it lives in compat.php, which is not loaded here.
    function _wp_can_use_pcre_u($set = null) { return true; }

    foreach (['compat-utf8.php', 'utf8.php', 'class-wp-token-map.php', 'html-api/html5-named-character-references.php',
        'html-api/class-wp-html-attribute-token.php', 'html-api/class-wp-html-span.php', 'html-api/class-wp-html-text-replacement.php',
        'html-api/class-wp-html-decoder.php', 'html-api/class-wp-html-tag-processor.php'] as $file) {
        if (is_file("$core/wp-includes/$file")) {
            require "$core/wp-includes/$file";
        }
    }

    $src = dirname(__DIR__) . '/src';
    require "$src/Services/ErrorLogger.php";
    require "$src/Helpers/PostAccess.php";
    require "$src/Helpers/PostContext.php";
    require "$src/Features/TableOfContents.php";

    $pass = 0;
    $fail = 0;
    function check(string $name, bool $ok, string $got = ''): void
    {
        global $pass, $fail;
        echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $got === '' ? '' : "\n     got: $got") . "\n";
        $ok ? $pass++ : $fail++;
    }

    /** The attributes of every h1–h6 in $html, as a browser reads them. */
    function headings(string $html): array
    {
        $tags = [];
        $p = new WP_HTML_Tag_Processor($html);
        while ($p->next_tag()) {
            if (preg_match('/^H[1-6]$/', $p->get_tag())) {
                $attrs = [];
                foreach ($p->get_attribute_names_with_prefix('') ?? [] as $name) {
                    $attrs[$name] = $p->get_attribute($name);
                }
                $tags[] = $attrs;
            }
        }
        return $tags;
    }
}

namespace Spoko\EnhancedRestAPI\Tests {
    use Spoko\EnhancedRestAPI\Features\TableOfContents;
    use Spoko\EnhancedRestAPI\Services\ErrorLogger;

    $toc = new TableOfContents(new ErrorLogger());
    $anchors = fn(string $html): string => $toc->addHeaderAnchors($html);
    $read = new \ReflectionMethod($toc, 'extractHeadingsFromProcessedContent');
    $flat = function (array $items) use (&$flat): array {
        $out = [];
        foreach ($items as $item) {
            $out[] = $item['anchor'];
            array_push($out, ...$flat($item['children']));
        }
        return $out;
    };
    $tocAnchors = fn(string $html): array => $flat($read->invoke($toc, $html));

    // Ordinary content: the same bytes as every earlier version of the plugin wrote.
    $plain = '<h2>Wstęp</h2><p>a</p><h3 class="wp-block-heading">Zażółć gęślą jaźń</h3><h2>Wstęp</h2><h3>Zażółć gęślą jaźń</h3>'
        . '<h2 id="own">Own</h2><h2 id="own">Own again</h2><h4 class=\'x\' id=\'single\'>Single</h4><h4 id=\'single\'>Single 2</h4>';
    $expected = '<h2 id="wstep-2">Wstęp</h2><p>a</p><h3 class="wp-block-heading" id="wstep-zazolc-gesla-jazn-2">Zażółć gęślą jaźń</h3>'
        . '<h2 id="wstep">Wstęp</h2><h3 id="wstep-zazolc-gesla-jazn">Zażółć gęślą jaźń</h3>'
        . '<h2 id="own-2">Own</h2><h2 id="own">Own again</h2><h4 class=\'x\' id="single-2">Single</h4><h4 id=\'single\'>Single 2</h4>';
    $out = $anchors($plain);
    check('ordinary headings get the same IDs, in the same place, as before', $out === $expected, $out);
    check('the table of contents reads those IDs', $tocAnchors($out) === ['wstep-2', 'wstep-zazolc-gesla-jazn-2', 'wstep', 'wstep-zazolc-gesla-jazn', 'own-2', 'own', 'single-2', 'single'], implode(',', $tocAnchors($out)));
    check('a second run changes nothing (core REST content is filtered twice)', $anchors($out) === $out);
    // A heading without text gets an empty ID, as it always has; the next run must not add another.
    $out = $anchors('<h2 class="a"></h2><h4><br></h4><h2></h2>');
    check('headings without text: the IDs the plugin has always written', $out === '<h2 class="a" id="-3"></h2><h4 id="-2"><br></h4><h2 id=""></h2>', $out);
    check('headings without text: a second run changes nothing', $anchors($out) === $out, $anchors($out));
    check('a heading that keeps its ID is not rewritten', $anchors('<H2 Class=a ID=\'Keep\' >A</H2>') === '<H2 Class=a ID=\'Keep\' >A</H2>');

    // Review round 3: a duplicated ID in single quotes that holds a double quote. The old code wrote
    // id="dup-2" over the first part of it and left the rest in the tag as live attributes.
    $attack = '<h2 id=\'dup" onmouseover="alert(1)//\'>First</h2><p>t</p><h2 id=\'dup" onmouseover="alert(1)//\'>Second</h2><p><a href="#x">l</a></p>';
    $out = $anchors($attack);
    $tags = headings($out);
    check('round 3: both headings still have one attribute, the ID', array_map('array_keys', $tags) === [['id'], ['id']], json_encode($tags));
    check('round 3: the whole old value stays inside the ID', $tags[0]['id'] === 'dup" onmouseover="alert(1)//-2' && $tags[1]['id'] === 'dup" onmouseover="alert(1)//', json_encode($tags));
    check('round 3: the new ID is written escaped', str_contains($out, '<h2 id="dup&quot; onmouseover=&quot;alert(1)//-2">First</h2>'), $out);
    check('round 3: no event handler anywhere in the output', !preg_grep('/^on/i', array_merge(...array_map('array_keys', headings($out)))));
    check('round 3: the anchors of the table of contents are escaped too', $tocAnchors($out) === ['dup&quot; onmouseover=&quot;alert(1)//-2', 'dup&quot; onmouseover=&quot;alert(1)//'], implode(' | ', $tocAnchors($out)));
    check('round 3: stable on a second run', $anchors($out) === $out);

    // The same family: a quote of the other kind inside the value, entities, no quotes at all.
    $out = $anchors('<h2 id="it\'s">A</h2><h2 id="it\'s">B</h2>');
    check('a single quote inside a double-quoted ID', array_column(headings($out), 'id') === ["it's-2", "it's"] && array_map('count', headings($out)) === [1, 1], $out);
    $out = $anchors('<h3 id="a&amp;b">A</h3><h3 id=\'a&b\'>B</h3>');
    check('the same ID written with and without an entity is one ID', array_column(headings($out), 'id') === ['a&b-2', 'a&b'], $out);
    $out = $anchors('<h2 id=foo>A</h2><h2 id=foo title=x>B</h2>');
    check('unquoted IDs are IDs', array_column(headings($out), 'id') === ['foo-2', 'foo'] && headings($out)[1]['title'] === 'x', $out);
    $out = $anchors('<h2 id="a" data-x=\'" onclick="evil()\'>A</h2><h2 id="a" data-x=\'" onclick="evil()\'>B</h2>');
    check('other attributes of a renumbered heading are left as they were', array_map('array_keys', headings($out)) === [['id', 'data-x'], ['id', 'data-x']] && headings($out)[0]['id'] === 'a-2', $out);

    // Headings without an ID of their own.
    $out = $anchors('<h2 data-id="7">Data</h2>');
    check('data-id is not the ID: the heading gets one', $out === '<h2 data-id="7" id="data">Data</h2>' && $tocAnchors($out) === ['data'], $out);
    $out = $anchors('<h2 title=\'x" onclick="evil()\'>No id</h2>');
    check('a generated ID lands after the other attributes and adds none', headings($out) === [['title' => 'x" onclick="evil()', 'id' => 'no-id']], $out);
    $out = $anchors('<h2 class=>Empty value</h2>');
    check('an attribute left without a value does not swallow the ID', (headings($out)[0]['id'] ?? null) === 'empty-value', $out);
    $out = $anchors('<h2 id>Bare</h2><h2 id="">Empty</h2>');
    check('an empty ID is replaced by a generated one', array_column(headings($out), 'id') === ['bare', 'empty'], $out);
    $out = $anchors('<h2class="x">Not a heading</h2><h2 >Heading</h2>');
    check('text that only looks like a heading tag is left alone', $out === '<h2class="x">Not a heading</h2><h2  id="heading">Heading</h2>', $out);

    // A `>` inside a quoted attribute value is part of the value, not the end of the tag.
    $html = '<h2 id="keep" title="a > b">Heading</h2>';
    check('`>` in a quoted attribute: a heading that keeps its ID is untouched and listed', $anchors($html) === $html && $tocAnchors($html) === ['keep'], $anchors($html));
    $out = $anchors('<h2 title="a > b">One</h2><h3 data-x=\'c > d\' id="dup">Two</h3><h3 data-x = "e > f" id="dup">Three</h3>');
    check('`>` in a quoted attribute: IDs are generated and renumbered as usual', $out === '<h2 title="a > b" id="one">One</h2><h3 data-x=\'c > d\' id="dup-2">Two</h3><h3 data-x = "e > f" id="dup">Three</h3>'
        && $tocAnchors($out) === ['one', 'dup-2', 'dup'], $out);
    $out = $anchors('<h2 class=a"b>Stray</h2><h2 class=c"d>Quotes</h2>');
    check('a quote that does not open a value does not hide the end of the tag', $out === '<h2 class=a"b id="stray">Stray</h2><h2 class=c"d id="quotes">Quotes</h2>', $out);
    $html = '<h2 title="never closed>Open</h2>';
    check('an attribute value that is never closed: the text is left alone', $anchors($html) === $html && $tocAnchors($html) === [], $anchors($html));

    // The anchor is the ID as attribute text: it must decode back to the ID itself.
    $html = '<h2 id="a&amp;amp;b">Literal entity</h2><h2 id="c&amp;d">Ampersand</h2><h2 id="e&f">Raw ampersand</h2>';
    check('an ID that contains entity text keeps it in the anchor', $anchors($html) === $html
        && $tocAnchors($html) === ['a&amp;amp;b', 'c&amp;d', 'e&amp;f'], json_encode($tocAnchors($html)));
    check('every anchor decodes to its heading\'s ID', array_map('html_entity_decode', $tocAnchors($html)) === array_column(headings($html), 'id'));

    // Text that looks like a heading but is not a tag of the document: nothing is written into it.
    foreach ([
        'an attribute value' => '<div data-title="<h2>Hello</h2>">x</div>',
        'an attribute value with markup that must stay text' => '<div data-html="<h2><img src=x onerror=alert(1)></h2>">x</div>',
        'JSON in a single-quoted attribute' => '<div data-cfg=\'{"html":"<h2>Hello</h2>"}\'>x</div>',
        'a JSON script' => '<script type="application/json">{"t":"<h2>Hello</h2>"}</script>',
        'a comment' => '<p>a</p><!-- <h2>Old</h2> --><p>b</p>',
        'a textarea' => '<textarea><h2>Typed</h2></textarea>',
        'a style element' => '<style>/* <h2>x</h2> */ p { color: red }</style>',
    ] as $where => $html) {
        check("a heading inside $where is left alone and not listed", $anchors($html) === $html && $tocAnchors($html) === [], $anchors($html));
    }
    $out = $anchors('<div data-html="<h2><img src=x onerror=alert(1)></h2>">x</div>');
    $live = [];
    $p = new \WP_HTML_Tag_Processor($out);
    while ($p->next_tag()) {
        $live[] = $p->get_tag();
    }
    check('markup inside an attribute value does not become elements', $live === ['DIV'], json_encode($live));
    $out = $anchors('<div data-x="<h2>a"></div><h2>Real</h2><p title="<h3>Real</h3>">x</p><h3>Real</h3>');
    check('real headings next to such text get their usual IDs', $out === '<div data-x="<h2>a"></div><h2 id="real">Real</h2><p title="<h3>Real</h3>">x</p><h3 id="real-real">Real</h3>'
        && $tocAnchors($out) === ['real', 'real-real'], $out);
    $out = $anchors('<script>var a = "<h2>In script</h2>";</script><h2>After script</h2><textarea><h2>T</h2></textarea><h2>After textarea</h2>');
    check('headings after a closed script or textarea are headings', array_column(headings($out), 'id') === ['after-script', 'after-textarea'], $out);
    check('not text: returned as it came', $toc->addHeaderAnchors(null) === null && $toc->addHeaderAnchors('') === '');

    echo "\n$pass passed, $fail failed\n";
    exit($fail === 0 ? 0 : 1);
}
