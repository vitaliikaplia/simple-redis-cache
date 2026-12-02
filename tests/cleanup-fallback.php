<?php
/**
 * Where WP-Cron does not run (DISABLE_WP_CRON without a system cron job), the
 * background cleanup must still happen and the site must be told why it lags:
 * the end of an admin or REST request runs one short step at most every ten
 * minutes, never a front-end, cron or WP-CLI request, and the status warns.
 *
 * Usage: php tests/cleanup-fallback.php
 */

declare(strict_types=1);

// A test script, not part of the plugin: never run it through a web server.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['src_test_actions']    = array();
$GLOBALS['src_test_next']       = false;
$GLOBALS['src_test_transients'] = array();
$GLOBALS['src_test_env']        = array( 'admin' => false, 'cron' => false );

function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['src_test_actions'][ $hook ][] = array( $callback, $priority );
}

function wp_next_scheduled( string $hook ): int|false {
	return 'simple_redis_cache_cleanup' === $hook ? $GLOBALS['src_test_next'] : false;
}

function get_transient( string $name ): mixed {
	return $GLOBALS['src_test_transients'][ $name ] ?? false;
}

function set_transient( string $name, mixed $value, int $expiration = 0 ): bool {
	$GLOBALS['src_test_transients'][ $name ] = $value;
	return true;
}

function delete_transient( string $name ): bool {
	unset( $GLOBALS['src_test_transients'][ $name ] );
	return true;
}

function wp_clear_scheduled_hook( string $hook ): int {
	return 0;
}

function is_admin(): bool {
	return $GLOBALS['src_test_env']['admin'];
}

function wp_doing_cron(): bool {
	return $GLOBALS['src_test_env']['cron'];
}

function is_multisite(): bool {
	return false;
}

function __( string $text, string $domain = 'default' ): string {
	return $text;
}

/** Counts the sweeps the fallback starts; copied settings make each one stop at once. */
final class Simple_Redis_Cache_Config {
	public static int $runs = 0;

	public static function get(): array {
		++self::$runs;
		return array();
	}

	public static function is_foreign( ?array $config = null ): bool {
		return true;
	}
}

require_once dirname( __DIR__ ) . '/includes/class-simple-redis-cache-cleanup.php';

$failures = array();
$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

Simple_Redis_Cache_Cleanup::init();
$registered = $GLOBALS['src_test_actions']['shutdown'][0] ?? null;
$assert( is_array( $registered ) && array( Simple_Redis_Cache_Cleanup::class, 'maybe_run_fallback' ) === $registered[0], 'The fallback is not hooked to the end of the request.' );

/** One request of the given kind; returns how many sweeps it started. */
$request = static function ( array $env ): int {
	$GLOBALS['src_test_env']        = array_replace( array( 'admin' => false, 'cron' => false ), $env );
	Simple_Redis_Cache_Config::$runs = 0;
	Simple_Redis_Cache_Cleanup::maybe_run_fallback();
	return Simple_Redis_Cache_Config::$runs;
};

// WP-Cron keeps up: nothing extra runs, and nothing warns.
$GLOBALS['src_test_next'] = time() + 600;
$assert( 0 === $request( array( 'admin' => true ) ), 'The fallback ran although WP-Cron keeps the event on time.' );
$assert( null === Simple_Redis_Cache_Cleanup::cron_warning(), 'The status warned although WP-Cron keeps the event on time.' );
$GLOBALS['src_test_next'] = time() - 1800;
$assert( 0 === $request( array( 'admin' => true ) ), 'The fallback ran for an event only half an hour late.' );
$GLOBALS['src_test_next'] = false;
$assert( 0 === $request( array( 'admin' => true ) ) && null === Simple_Redis_Cache_Cleanup::cron_warning(), 'The fallback ran, or the status warned, with no event scheduled at all.' );

// WP-Cron stopped 16 days ago, as on a site with DISABLE_WP_CRON and no system cron.
$GLOBALS['src_test_next'] = time() - 16 * 86400;
$assert( 0 === $request( array() ), 'A front-end request paid for the cleanup.' );
$assert( 0 === $request( array( 'admin' => true, 'cron' => true ) ), 'A cron request ran the fallback instead of the event.' );
$assert( 1 === $request( array( 'admin' => true ) ), 'An admin request did not run one cleanup step while WP-Cron is not running.' );
$assert( false !== get_transient( Simple_Redis_Cache_Cleanup::FALLBACK_TRANSIENT ), 'The fallback did not record when it ran.' );
$assert( 0 === $request( array( 'admin' => true ) ), 'A second admin request within ten minutes ran the cleanup again.' );
delete_transient( Simple_Redis_Cache_Cleanup::FALLBACK_TRANSIENT );
$assert( 1 === $request( array( 'admin' => true ) ), 'The fallback did not run again once its interval had passed.' );

$warning = (string) Simple_Redis_Cache_Cleanup::cron_warning();
$assert( str_contains( $warning, gmdate( 'Y-m-d', $GLOBALS['src_test_next'] ) ) && str_contains( $warning, 'wp cron event run --due-now' ) && str_contains( $warning, 'wp simple-redis-cache cleanup' ), 'The status warning does not say since when and what to do: ' . $warning );
$assert( ! str_contains( $warning, 'DISABLE_WP_CRON' ), 'The warning blamed DISABLE_WP_CRON, which this site does not set.' );

// Request kinds set by constants, in the order they are checked.
delete_transient( Simple_Redis_Cache_Cleanup::FALLBACK_TRANSIENT );
define( 'REST_REQUEST', true );
$assert( 1 === $request( array() ), 'A REST request (an agent or the block editor) did not run the fallback.' );

define( 'DISABLE_WP_CRON', true );
$assert( str_contains( (string) Simple_Redis_Cache_Cleanup::cron_warning(), 'DISABLE_WP_CRON' ), 'The warning does not name DISABLE_WP_CRON on a site that sets it.' );

delete_transient( Simple_Redis_Cache_Cleanup::FALLBACK_TRANSIENT );
define( 'WP_CLI', true );
$assert( 0 === $request( array( 'admin' => true ) ), 'A WP-CLI command ran the fallback; it has `wp simple-redis-cache cleanup` for that.' );

if ( ! empty( $failures ) ) {
	foreach ( $failures as $failure ) {
		fwrite( STDERR, 'FAIL: ' . $failure . "\n" );
	}
	exit( 1 );
}

echo "OK: without WP-Cron the cleanup runs in short steps at the end of admin and REST requests, and the status says why.\n";
