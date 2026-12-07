<?php
/**
 * Tests for the sanitize callbacks of the settings screen (Settings → Headless REST API): what each
 * option stores from a posted value, what is kept when a value is refused, and that a refusal shows
 * one notice although WordPress runs a sanitizer twice on the first save. WordPress functions are
 * stubbed (no WordPress or database needed).
 *
 * Run: php tests/settings.php
 */

declare(strict_types=1);

namespace {
    const ABSPATH = __DIR__ . '/';

    $GLOBALS['options'] = [];
    $GLOBALS['notices'] = [];

    function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
    function __($text, $domain = 'default') { return $text; }
    function absint($value) { return abs((int) $value); }
    function sanitize_text_field($text) { return trim(preg_replace('/[\r\n\t ]+/', ' ', strip_tags((string) $text))); }
    function wp_parse_url($url) { return parse_url($url); }
    function wp_json_encode($data) { return json_encode($data); }
    function get_settings_errors($setting = '') {
        return array_values(array_filter($GLOBALS['notices'], fn($n) => $setting === '' || $n['setting'] === $setting));
    }
    function add_settings_error($setting, $code, $message, $type = 'error') {
        $GLOBALS['notices'][] = ['setting' => $setting, 'code' => $code, 'message' => $message, 'type' => $type];
    }

    $src = dirname(__DIR__) . '/src';
    foreach (['Features/HeadlessMode', 'Features/AdminInterface'] as $file) {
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
}

namespace Spoko\EnhancedRestAPI\Tests {
    use Spoko\EnhancedRestAPI\Features\AdminInterface as A;

    // Switches: a ticked box posts '1', an unticked one nothing (null).
    check('switch: ticked is 1', A::sanitizeSwitch('1') === '1');
    check('switch: not sent is 0', A::sanitizeSwitch(null) === '0' && A::sanitizeSwitch('') === '0');

    // GA4 property ID and cache hours.
    check('property ID: digits only', A::sanitizePropertyId(' G-123 456 ') === '123456');
    check('property ID: an array is empty', A::sanitizePropertyId(['1']) === '');
    check('cache hours: 1 to 24', A::sanitizeCacheHours('0') === 1 && A::sanitizeCacheHours('99') === 24 && A::sanitizeCacheHours('12') === 12);
    check('cache hours: 6 when not sent', A::sanitizeCacheHours(null) === 6);

    // Frontend URL: trailing slash dropped, empty clears, a bad URL keeps the saved one with one notice.
    $GLOBALS['options']['spoko_rest_headless_client_url'] = 'https://old.example';
    check('client URL: trailing slash dropped', A::sanitizeClientUrl(' https://new.example/ ') === 'https://new.example');
    check('client URL: empty clears it', A::sanitizeClientUrl('') === '');
    $kept = A::sanitizeClientUrl('javascript:alert(1)');
    A::sanitizeClientUrl('javascript:alert(1)');
    check('client URL: a bad URL keeps the saved one', $kept === 'https://old.example');
    check('client URL: one notice for two runs', count($GLOBALS['notices']) === 1 && $GLOBALS['notices'][0]['code'] === 'bad_client_url');

    // Service account key: empty keeps, bad JSON keeps with a notice, a good key is stored re-encoded.
    $GLOBALS['notices'] = [];
    $saved = json_encode(['client_email' => 'old@example.iam', 'private_key' => "-----BEGIN-----\nAAA\n-----END-----\n"]);
    $GLOBALS['options']['spoko_rest_ga4_credentials'] = $saved;
    check('credentials: empty keeps the saved key', A::sanitizeCredentials('  ') === $saved && A::sanitizeCredentials(null) === $saved);
    check('credentials: not JSON keeps the saved key', A::sanitizeCredentials('{nope') === $saved);
    check('credentials: no private_key keeps the saved key', A::sanitizeCredentials('{"client_email":"x@example.iam"}') === $saved);
    check('credentials: one notice per kind of error', count($GLOBALS['notices']) === 1 && $GLOBALS['notices'][0]['code'] === 'bad_credentials');
    $new = A::sanitizeCredentials(json_encode(['client_email' => 'new@example.iam', 'private_key' => "-----BEGIN-----\nBBB\n-----END-----\n"], JSON_PRETTY_PRINT));
    check('credentials: a good key is stored, its newlines intact', json_decode($new, true)['private_key'] === "-----BEGIN-----\nBBB\n-----END-----\n");

    echo "\n$pass passed, $fail failed\n";
    exit($fail ? 1 : 0);
}
