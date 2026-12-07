<?php
/**
 * Tests for updater.php with stubbed WordPress functions. No WordPress install needed.
 *
 * Run: php tests/updater.php
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['t'] = array(
	'transients' => array(),
	'http'       => null,  // callable( $url, $args ) => response array | WP_Error
	'requests'   => array(),
	'version'    => '2.0.0',
);

class WP_Error {}
function add_filter( $tag ) { $GLOBALS['t']['filters'][ $tag ] = ( $GLOBALS['t']['filters'][ $tag ] ?? 0 ) + 1; }
function remove_filter( $tag ) { $GLOBALS['t']['filters'][ $tag ] = ( $GLOBALS['t']['filters'][ $tag ] ?? 0 ) - 1; }
// WordPress.org's answer ($GLOBALS['t']['wporg'], an object, or a WP_Error when unset); records the slug and
// whether this plugin's filter was off during the call.
function plugins_api( $action, $args ) {
	$GLOBALS['t']['wporg_calls'][] = array( $args->slug, $GLOBALS['t']['filters']['plugins_api'] ?? 0 );
	return isset( $GLOBALS['t']['wporg'] ) ? clone $GLOBALS['t']['wporg'] : new WP_Error();
}
function add_action() {}
function plugin_basename( $file ) { return 'spoko-headless-rest-api/spoko-headless-rest-api.php'; }
function get_file_data( $file, $headers ) {
	return array( 'Name' => 'Spoko Headless REST API', 'Author' => 'spoko.space', 'RequiresPHP' => '8.1' );
}
function get_transient( $k ) { return $GLOBALS['t']['transients'][ $k ] ?? false; }
function set_transient( $k, $v, $ttl ) { $GLOBALS['t']['transients'][ $k ] = $v; $GLOBALS['t']['ttl'][ $k ] = $ttl; return true; }
function delete_transient( $k ) { unset( $GLOBALS['t']['transients'][ $k ] ); return true; }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function esc_html( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
function wp_kses_post( $s ) { return preg_replace( '#<script.*?</script>#s', '', $s ); }
function wp_remote_get( $url, $args = array() ) {
	$GLOBALS['t']['requests'][] = array( $url, $args );
	return call_user_func( $GLOBALS['t']['http'], $url, $args );
}
function wp_remote_retrieve_response_code( $r ) { return $r['code'] ?? ''; }
function wp_remote_retrieve_body( $r ) { return $r['body'] ?? ''; }

require __DIR__ . '/../updater.php';
\Spoko\EnhancedRestAPI\Updater::init( '/wp/plugins/spoko-headless-rest-api/spoko-headless-rest-api.php' );

$pass = 0;
$fail = 0;
function check( $name, $ok ) {
	global $pass, $fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	$ok ? $pass++ : $fail++;
}
function release_json( $tag, $extra = array() ) {
	return json_encode(
		array_merge(
			array(
				'tag_name'     => $tag,
				'draft'        => false,
				'prerelease'   => false,
				'html_url'     => 'https://github.com/spokospace/wordpress-headless-rest-api/releases/tag/' . $tag,
				'body'         => 'Changes <b>here</b>',
				'published_at' => '2026-11-07T12:00:00Z',
				'assets'       => array(
					array( 'name' => 'other.zip', 'browser_download_url' => 'https://github.com/x' ),
					array(
						'name'                 => 'spoko-headless-rest-api.zip',
						'browser_download_url' => 'https://github.com/spokospace/wordpress-headless-rest-api/releases/download/' . $tag . '/spoko-headless-rest-api.zip',
					),
				),
			),
			$extra
		)
	);
}
function serve( $body, $code = 200 ) {
	$GLOBALS['t']['http']       = function () use ( $body, $code ) { return array( 'code' => $code, 'body' => $body ); };
	$GLOBALS['t']['transients'] = array();
	$GLOBALS['t']['requests']   = array();
}
function check_update() {
	$tr          = new stdClass();
	$tr->checked = array( 'spoko-headless-rest-api/spoko-headless-rest-api.php' => $GLOBALS['t']['version'] );
	return \Spoko\EnhancedRestAPI\Updater::inject( $tr );
}
$key = 'spoko-headless-rest-api/spoko-headless-rest-api.php';

// Newer release -> offered as an update.
serve( release_json( 'v2.1.0' ) );
$tr = check_update();
check( 'newer release is offered', isset( $tr->response[ $key ] ) && '2.1.0' === $tr->response[ $key ]->new_version );
check( 'package is the zip asset', 'https://github.com/spokospace/wordpress-headless-rest-api/releases/download/v2.1.0/spoko-headless-rest-api.zip' === $tr->response[ $key ]->package );
check( 'slug, plugin and PHP requirement set', 'spoko-headless-rest-api' === $tr->response[ $key ]->slug && $key === $tr->response[ $key ]->plugin && '8.1' === $tr->response[ $key ]->requires_php );
check( 'one GitHub API request', 1 === count( $GLOBALS['t']['requests'] ) && 'https://api.github.com/repos/spokospace/wordpress-headless-rest-api/releases/latest' === $GLOBALS['t']['requests'][0][0] );

// Cached: a second check makes no request.
$GLOBALS['t']['requests'] = array();
check_update();
check( 'release is cached', 0 === count( $GLOBALS['t']['requests'] ) );

// Same version -> no_update.
serve( release_json( '2.0.0' ) );
$tr = check_update();
check( 'same version -> no_update, no response', isset( $tr->no_update[ $key ] ) && ! isset( $tr->response[ $key ] ) );

// Older version -> no update.
serve( release_json( 'v1.2.1' ) );
check( 'older version not offered', ! isset( check_update()->response[ $key ] ) );

// API failure -> nothing, cached for an hour.
serve( '{"message":"Not Found"}', 404 );
$tr = check_update();
check( '404 -> nothing offered', empty( $tr->response ) && empty( $tr->no_update ) );
check( 'failure cached for FAIL_TTL', array() === $GLOBALS['t']['transients']['spoko_rest_github_release'] && 3600 === $GLOBALS['t']['ttl']['spoko_rest_github_release'] );
$GLOBALS['t']['requests'] = array();
check_update();
check( 'cached failure makes no request', 0 === count( $GLOBALS['t']['requests'] ) );

// "Check again" skips the cache.
$_GET['force-check'] = '1';
check_update();
check( 'force-check asks GitHub again', 1 === count( $GLOBALS['t']['requests'] ) );
unset( $_GET['force-check'] );

// Release without the zip asset, prerelease, bad tag -> ignored.
serve( release_json( 'v9.0.0', array( 'assets' => array() ) ) );
check( 'no zip asset -> ignored', empty( check_update()->response ) );
serve( release_json( 'v9.0.0', array( 'prerelease' => true ) ) );
check( 'prerelease ignored', empty( check_update()->response ) );
serve( release_json( 'latest' ) );
check( 'non-numeric tag ignored', empty( check_update()->response ) );

// A package anywhere but this repository's release downloads -> ignored.
$foreign = array(
	'other host'       => 'https://evil.example/spoko-headless-rest-api.zip',
	'plain http'       => 'http://github.com/spokospace/wordpress-headless-rest-api/releases/download/v9.0.0/spoko-headless-rest-api.zip',
	'other owner'      => 'https://github.com/someone/wordpress-headless-rest-api/releases/download/v9.0.0/spoko-headless-rest-api.zip',
	'lookalike repo'   => 'https://github.com/spokospace/wordpress-headless-rest-api-x/releases/download/v9.0.0/spoko-headless-rest-api.zip',
	'not a release'    => 'https://github.com/spokospace/wordpress-headless-rest-api/archive/refs/heads/main.zip',
	'dot segments'     => 'https://github.com/spokospace/wordpress-headless-rest-api/releases/download/../../../../evil/x/releases/download/v9.0.0/spoko-headless-rest-api.zip',
	'older tag asset'  => 'https://github.com/spokospace/wordpress-headless-rest-api/releases/download/v1.0.0/spoko-headless-rest-api.zip',
	'query string'     => 'https://github.com/spokospace/wordpress-headless-rest-api/releases/download/v9.0.0/spoko-headless-rest-api.zip?x=1',
);
foreach ( $foreign as $label => $url ) {
	serve( release_json( 'v9.0.0', array( 'assets' => array( array( 'name' => 'spoko-headless-rest-api.zip', 'browser_download_url' => $url ) ) ) ) );
	check( "package ignored: $label", empty( check_update()->response ) );
}

// A release page outside this repository falls back to the repository URL.
serve( release_json( 'v2.1.0', array( 'html_url' => 'javascript:alert(1)' ) ) );
check( 'foreign html_url replaced by the repository URL', 'https://github.com/spokospace/wordpress-headless-rest-api' === check_update()->response[ $key ]->url );
serve( release_json( 'v2.1.0', array( 'html_url' => 'https://github.com/spokospace/wordpress-headless-rest-api/releases/tag/v1.0.0' ) ) );
check( 'release page of another tag replaced by the repository URL', 'https://github.com/spokospace/wordpress-headless-rest-api' === check_update()->response[ $key ]->url );
serve( release_json( 'v2.1.0' ) );
check( 'own html_url kept', 'https://github.com/spokospace/wordpress-headless-rest-api/releases/tag/v2.1.0' === check_update()->response[ $key ]->url );

// Check without this plugin in "checked" (WordPress's first pass) -> untouched, no request.
serve( release_json( 'v9.0.0' ) );
$tr = new stdClass();
check( 'transient without checked untouched', $tr === \Spoko\EnhancedRestAPI\Updater::inject( $tr ) && ! isset( $tr->response ) && ! $GLOBALS['t']['requests'] );

// Details popup.
serve( release_json( 'v2.1.0' ) );
$info = \Spoko\EnhancedRestAPI\Updater::info( false, 'plugin_information', (object) array( 'slug' => 'spoko-headless-rest-api' ) );
check( 'info for our slug', is_object( $info ) && '2.1.0' === $info->version && 'Spoko Headless REST API' === $info->name && false !== strpos( $info->sections['changelog'], '&lt;b&gt;' ) );
check( 'info for other slug untouched', 'x' === \Spoko\EnhancedRestAPI\Updater::info( 'x', 'plugin_information', (object) array( 'slug' => 'akismet' ) ) );

// Release notes rendered by GitHub (body_html).
serve( release_json( 'v2.1.0', array( 'body_html' => "<ul>\n<li><strong>2.1.0</strong>: one<br>\ntwo <code>x</code></li>\n</ul><script>x</script>" ) ) );
$info = \Spoko\EnhancedRestAPI\Updater::info( false, 'plugin_information', (object) array( 'slug' => 'spoko-headless-rest-api' ) );
$h    = $info->sections['changelog'];
check( 'notes: body_html used, no <pre>', false === strpos( $h, '<pre>' ) && false !== strpos( $h, '<li><strong>2.1.0</strong>: one two <code>x</code></li>' ) );
check( 'notes: passed through wp_kses_post', false === strpos( $h, '<script>' ) );
check( 'notes: asks GitHub for body_html', 'application/vnd.github.full+json' === $GLOBALS['t']['requests'][0][1]['headers']['Accept'] );

// Details from WordPress.org: banner, description, screenshots and ratings, with the GitHub package.
$filters_before        = $GLOBALS['t']['filters']['plugins_api'];
$GLOBALS['t']['wporg'] = (object) array(
	'name'          => 'Spoko Headless REST API',
	'version'       => '2.1.0',
	'download_link' => 'https://downloads.wordpress.org/plugin/spoko-headless-rest-api.2.1.0.zip',
	'last_updated'  => '2026-11-01 10:00am GMT',
	'banners'       => array( 'low' => 'https://ps.w.org/spoko-headless-rest-api/assets/banner-772x250.jpg' ),
	'rating'        => 100,
	'sections'      => array( 'description' => '<p>Edit blocks.</p>', 'faq' => '<p>Q</p>', 'changelog' => '<h4>2.1.0</h4>' ),
);
serve( release_json( 'v2.1.0', array( 'body_html' => '<p>GitHub 2.1.0</p>' ) ) );
$GLOBALS['t']['wporg_calls'] = array();
$info = \Spoko\EnhancedRestAPI\Updater::info( false, 'plugin_information', (object) array( 'slug' => 'spoko-headless-rest-api', 'fields' => array( 'banners' => true ) ) );
check( 'wporg: asked for the WordPress.org slug with this filter off', array( array( 'spoko-headless-rest-api', $filters_before - 1 ) ) === $GLOBALS['t']['wporg_calls'] );
check( 'wporg: filter back on afterwards', $filters_before === $GLOBALS['t']['filters']['plugins_api'] );
check( 'wporg: banner, rating and sections kept', isset( $info->banners['low'] ) && 100 === $info->rating && '<p>Edit blocks.</p>' === $info->sections['description'] && '<h4>2.1.0</h4>' === $info->sections['changelog'] );
check( 'wporg: the package is the GitHub zip', 'https://github.com/spokospace/wordpress-headless-rest-api/releases/download/v2.1.0/spoko-headless-rest-api.zip' === $info->download_link );
serve( release_json( 'v2.2.0', array( 'body_html' => '<p>GitHub 2.2.0</p>' ) ) );
$info = \Spoko\EnhancedRestAPI\Updater::info( false, 'plugin_information', (object) array( 'slug' => 'spoko-headless-rest-api' ) );
check( 'wporg: a newer GitHub release sets the version and date', '2.2.0' === $info->version && '2026-11-07T12:00:00Z' === $info->last_updated );
check( 'wporg: its notes go on top of the changelog, tabs keep their order', '<p>GitHub 2.2.0</p><h4>2.1.0</h4>' === $info->sections['changelog'] && array( 'description', 'faq', 'changelog' ) === array_keys( $info->sections ) );
$GLOBALS['t']['wporg'] = (object) array( 'version' => '2.1.0' );
$info                  = \Spoko\EnhancedRestAPI\Updater::info( false, 'plugin_information', (object) array( 'slug' => 'spoko-headless-rest-api' ) );
check( 'wporg: an answer without sections falls back to the release', '<p>GitHub 2.2.0</p>' === $info->sections['changelog'] && 'Spoko Headless REST API' === $info->name );
unset( $GLOBALS['t']['wporg'] );

// Flush after a plugin update.
$GLOBALS['t']['transients']['spoko_rest_github_release'] = array( 'version' => '1' );
\Spoko\EnhancedRestAPI\Updater::flush( null, array( 'type' => 'plugin' ) );
check( 'cache flushed after plugin update', ! isset( $GLOBALS['t']['transients']['spoko_rest_github_release'] ) );

// uninstall.php deletes the cache by its literal key (updater.php is missing from the WordPress.org build).
check( 'uninstall.php deletes the release cache', false !== strpos( file_get_contents( __DIR__ . '/../uninstall.php' ), "delete_transient('" . \Spoko\EnhancedRestAPI\Updater::CACHE_KEY . "')" ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
