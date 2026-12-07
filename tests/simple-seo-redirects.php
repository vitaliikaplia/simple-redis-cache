<?php
/** Dependency-light test: a redirect changed in Simple SEO drops the cached 404s it now answers. */

declare(strict_types=1);

// A test script, not part of the plugin: never run it through a web server.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['src_test_actions'] = array();
$GLOBALS['src_test_config']  = array();

function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['src_test_actions'][ $hook ][] = array( $callback, $priority, $accepted_args );
}

function home_url( string $path = '' ): string {
	return 'https://example.test' . $path;
}

function wp_parse_url( string $url, int $component = -1 ): mixed {
	return parse_url( $url, $component );
}

function get_option( string $name, mixed $default = false ): mixed {
	unset( $name );

	return $default;
}

function get_post( mixed $post ): object|false {
	return is_object( $post ) ? $post : false;
}

function wp_is_post_revision( int $post_id ): bool {
	unset( $post_id );

	return false;
}

function wp_is_post_autosave( int $post_id ): bool {
	unset( $post_id );

	return false;
}

function get_post_type( int $post_id ): string|false {
	unset( $post_id );

	return 'post';
}

function get_post_type_object( string $post_type ): object {
	return (object) array( 'name' => $post_type, 'publicly_queryable' => true );
}

function is_post_type_viewable( object $post_type ): bool {
	return ! empty( $post_type->publicly_queryable );
}

function get_post_status_object( string $status ): object|false {
	return '' === $status ? false : (object) array( 'name' => $status, 'viewable' => 'publish' === $status );
}

function is_post_status_viewable( object $status ): bool {
	return ! empty( $status->viewable );
}

function get_object_taxonomies( string $post_type, string $output = 'names' ): array {
	unset( $post_type, $output );

	return array();
}

function get_permalink( mixed $post ): string {
	return is_object( $post ) ? 'https://example.test/post-' . (int) $post->ID . '/' : '';
}

function get_post_type_archive_link( string $post_type ): string|false {
	unset( $post_type );

	return false;
}

function has_filter( string $hook ): bool {
	unset( $hook );

	return false;
}

function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
	unset( $hook, $args );

	return $value;
}

function __( string $text, string $domain = 'default' ): string {
	unset( $domain );

	return $text;
}

final class WP_Error {
	/** @var string[] */
	private array $messages;

	public function __construct( string $code = '', string $message = '' ) {
		unset( $code );
		$this->messages = '' === $message ? array() : array( $message );
	}

	/** @return string[] */
	public function get_error_messages(): array {
		return $this->messages;
	}
}

function is_wp_error( mixed $value ): bool {
	return $value instanceof WP_Error;
}

final class Simple_Redis_Cache_Config {
	public static function get(): array {
		return $GLOBALS['src_test_config'];
	}

	public static function is_foreign( ?array $config = null ): bool {
		unset( $config );

		return ! empty( $GLOBALS['src_test_foreign'] );
	}
}

final class Simple_Redis_Cache_Redis {
	/** @var array<string, int[]> */
	public static array $bumped = array();
	public static int $bumps    = 0;

	public function __construct( array $config ) {
		unset( $config );
	}

	public function bump_page_content_versions( array $resources ): int|false {
		self::$bumped = $resources;
		++self::$bumps;

		return 1;
	}

	public function display_error(): ?string {
		return null;
	}
}

final class Simple_Redis_Cache_Cloudflare {
	public static int $zone_purges = 0;
	/** @var string[]|null */
	public static ?array $urls = null;

	public static function should_purge_for( string $trigger, ?array $config = null ): bool {
		$config = $config ?? Simple_Redis_Cache_Config::get();

		return ! empty( $config['cloudflare'][ $trigger ] );
	}

	public static function purge_everything( ?array $config = null ): bool|WP_Error {
		unset( $config );
		++self::$zone_purges;

		return true;
	}

	/** @param string[] $urls */
	public static function purge_urls( array $urls, ?array $config = null ): array|WP_Error {
		unset( $config );
		self::$urls = $urls;

		return array( 'purged' => count( $urls ), 'skipped' => 0 );
	}
}

/** As the real one: the page generation, then the zone when a trigger asks for it. */
final class Simple_Redis_Cache_Purger {
	/** @var array<int, array{0:string,1:string}> */
	public static array $calls = array();
	public static bool $fail   = false;

	public static function purge( string $scope = 'all', string $cloudflare_trigger = '' ): array|WP_Error {
		self::$calls[] = array( $scope, $cloudflare_trigger );
		if ( self::$fail ) {
			return new WP_Error( 'src_page_purge_failed', 'Redis is unavailable.' );
		}

		$result = array( 'page_generation' => 2 );
		if ( '' !== $cloudflare_trigger && Simple_Redis_Cache_Cloudflare::should_purge_for( $cloudflare_trigger ) ) {
			++Simple_Redis_Cache_Cloudflare::$zone_purges;
			$result['cloudflare'] = true;
		}

		return $result;
	}
}

final class Simple_Redis_Cache_Admin {
	/** @var string[] */
	public static array $notices = array();

	public static function queue_notice( string $message, string $type = 'info' ): void {
		unset( $type );
		self::$notices[] = $message;
	}
}

// Loaded first by the plugin's main file, in every kind of request.
require_once dirname( __DIR__ ) . '/includes/class-simple-redis-cache-early-config.php';
require_once dirname( __DIR__ ) . '/includes/class-simple-redis-cache-page-invalidator.php';

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};

/** A fresh request: no pending work, no scheduled callbacks, the given settings. */
$request = static function ( array $config ): void {
	$GLOBALS['src_test_config']  = $config;
	$GLOBALS['src_test_actions'] = array();
	$GLOBALS['src_test_foreign'] = false;
	Simple_Redis_Cache_Purger::$calls           = array();
	Simple_Redis_Cache_Purger::$fail            = false;
	Simple_Redis_Cache_Cloudflare::$zone_purges = 0;
	Simple_Redis_Cache_Cloudflare::$urls        = null;
	Simple_Redis_Cache_Redis::$bumped           = array();
	Simple_Redis_Cache_Redis::$bumps            = 0;
	Simple_Redis_Cache_Admin::$notices          = array();

	$class = new ReflectionClass( Simple_Redis_Cache_Page_Invalidator::class );
	foreach ( array( 'shutdown_scheduled', 'site_purge_scheduled', 'redirect_purge_scheduled', 'content_purge_scheduled', 'content_purged', 'pending_listing' ) as $flag ) {
		$class->getProperty( $flag )->setValue( null, false );
	}
	foreach ( array( 'pending_post_ids', 'pending_term_taxonomy_ids', 'pending_cloudflare_urls', 'pending_post_types', 'pending_cloudflare_term_urls', 'pending_redirect_urls' ) as $list ) {
		$class->getProperty( $list )->setValue( null, array() );
	}
};

/** Run what the request scheduled for shutdown, in the order it was scheduled. */
$shutdown = static function (): void {
	foreach ( $GLOBALS['src_test_actions']['shutdown'] ?? array() as $action ) {
		call_user_func( $action[0] );
	}
};

$scheduled = static function ( string $method ): int {
	$count = 0;
	foreach ( $GLOBALS['src_test_actions']['shutdown'] ?? array() as $action ) {
		if ( is_array( $action[0] ) && $method === $action[0][1] ) {
			++$count;
		}
	}

	return $count;
};

$settings = static function ( array $page = array(), array $cloudflare = array() ): array {
	return array(
		'page'       => array_replace(
			array(
				'enabled'                            => true,
				'cache_404'                          => true,
				'invalidate_listings_on_post_update' => true,
				'purge_on_content_change'            => 'off',
			),
			$page
		),
		'cloudflare' => $cloudflare,
	);
};

$sources = array( '/old-page', '/старе', '/blog/*', '/item?id=5' );

// The plugin listens to Simple SEO's action in every kind of request.
$GLOBALS['src_test_actions'] = array();
Simple_Redis_Cache_Page_Invalidator::init();
$listens = false;
foreach ( $GLOBALS['src_test_actions']['simple_seo_redirects_changed'] ?? array() as $action ) {
	$listens = $listens || array( Simple_Redis_Cache_Page_Invalidator::class, 'redirects_changed' ) === $action[0];
}
$assert( $listens, 'The invalidator does not listen to simple_seo_redirects_changed.' );

// No cached 404 to drop: 404 caching off, the page cache off, or settings of another site.
foreach (
	array(
		'404 caching off'     => $settings( array( 'cache_404' => false ) ),
		'the page cache off'  => $settings( array( 'enabled' => false ) ),
		'404 caching not set' => array( 'page' => array( 'enabled' => true ) ),
	) as $label => $config
) {
	$request( $config );
	Simple_Redis_Cache_Page_Invalidator::redirects_changed( $sources );
	$shutdown();
	$assert( array() === ( $GLOBALS['src_test_actions']['shutdown'] ?? array() ) && 0 === Simple_Redis_Cache_Redis::$bumps && array() === Simple_Redis_Cache_Purger::$calls, 'A changed redirect cleared something with ' . $label . '.' );
}
$request( $settings() );
$GLOBALS['src_test_foreign'] = true;
Simple_Redis_Cache_Page_Invalidator::redirects_changed( $sources );
$assert( array() === ( $GLOBALS['src_test_actions']['shutdown'] ?? array() ), 'Settings copied from another site cleared its namespace.' );

// Cached 404s share the listing token: it changes once at the end of the request, however
// many redirects changed, and nothing else is cleared.
$request( $settings() );
Simple_Redis_Cache_Page_Invalidator::redirects_changed( $sources );
Simple_Redis_Cache_Page_Invalidator::redirects_changed( array( '/another' ) );
$assert( 1 === $scheduled( 'flush' ) && 0 === $scheduled( 'flush_redirects_change' ), 'The listing token was not scheduled once.' );
$shutdown();
$assert( 1 === Simple_Redis_Cache_Redis::$bumps && array( 'list' => array( Simple_Redis_Cache_Early_Config::LISTING_RESOURCE_ID ) ) === Simple_Redis_Cache_Redis::$bumped, 'The 404s were not dropped through the listing token alone.' );
$assert( array() === Simple_Redis_Cache_Purger::$calls && null === Simple_Redis_Cache_Cloudflare::$urls, 'The whole cache or the edge was cleared without being asked.' );

// Cloudflare purging on post updates gets the exact addresses, with and without the
// trailing slash, encoded as a browser asks for them; a rule for everything under a path or
// with a query string has none.
$request( $settings( array(), array( 'purge_on_post_update' => true ) ) );
Simple_Redis_Cache_Page_Invalidator::redirects_changed( $sources );
$shutdown();
$expected = array(
	'https://example.test/old-page',
	'https://example.test/old-page/',
	'https://example.test/%D1%81%D1%82%D0%B0%D1%80%D0%B5',
	'https://example.test/%D1%81%D1%82%D0%B0%D1%80%D0%B5/',
);
$urls     = Simple_Redis_Cache_Cloudflare::$urls ?? array();
$assert( array() === array_diff( $expected, $urls ), 'Cloudflare did not get the addresses of the changed redirects: ' . implode( ' ', $urls ) );
$assert( array() === array_filter( $urls, static fn( string $url ): bool => str_contains( $url, 'blog' ) || str_contains( $url, 'item' ) ), 'Cloudflare got an address for a rule that has none.' );

// The zone instead, when Cloudflare is set to clear it on content changes.
$request( $settings( array(), array( 'purge_on_post_update' => true, 'purge_on_content_change' => true ) ) );
Simple_Redis_Cache_Page_Invalidator::redirects_changed( $sources );
$shutdown();
$assert( 1 === Simple_Redis_Cache_Cloudflare::$zone_purges && null === Simple_Redis_Cache_Cloudflare::$urls, 'The zone was not purged instead of the exact addresses.' );

// Without listing invalidation nothing ties a 404 to anything: the whole HTML page cache,
// once, and then the exact addresses at the edge.
$request( $settings( array( 'invalidate_listings_on_post_update' => false ), array( 'purge_on_post_update' => true ) ) );
Simple_Redis_Cache_Page_Invalidator::redirects_changed( $sources );
Simple_Redis_Cache_Page_Invalidator::redirects_changed( array( '/another' ) );
$assert( 1 === $scheduled( 'flush_redirects_change' ) && 0 === $scheduled( 'flush' ), 'The page cache was not scheduled once.' );
$shutdown();
$assert( array( array( 'page', 'purge_on_content_change' ) ) === Simple_Redis_Cache_Purger::$calls && 0 === Simple_Redis_Cache_Redis::$bumps, 'The page cache was not cleared once.' );
$urls = Simple_Redis_Cache_Cloudflare::$urls ?? array();
$assert( array() === array_diff( $expected, $urls ) && in_array( 'https://example.test/another/', $urls, true ) && ! in_array( 'https://example.test/', $urls, true ), 'The edge did not get just the redirected addresses: ' . implode( ' ', $urls ) );

// Without Cloudflare purging on post updates the edge is left alone.
$request( $settings( array( 'invalidate_listings_on_post_update' => false ) ) );
Simple_Redis_Cache_Page_Invalidator::redirects_changed( $sources );
$shutdown();
$assert( 1 === count( Simple_Redis_Cache_Purger::$calls ) && null === Simple_Redis_Cache_Cloudflare::$urls && 0 === Simple_Redis_Cache_Cloudflare::$zone_purges, 'The edge was cleared without being asked.' );

// The zone, when asked for, goes with the page cache, and the exact addresses are not sent.
$request( $settings( array( 'invalidate_listings_on_post_update' => false ), array( 'purge_on_post_update' => true, 'purge_on_content_change' => true ) ) );
Simple_Redis_Cache_Page_Invalidator::redirects_changed( $sources );
$shutdown();
$assert( 1 === Simple_Redis_Cache_Cloudflare::$zone_purges && null === Simple_Redis_Cache_Cloudflare::$urls, 'The exact addresses were sent after the whole zone.' );

// A whole-cache purge of the same request drops the 404s as well.
$request( $settings( array( 'invalidate_listings_on_post_update' => false, 'purge_on_content_change' => 'page' ) ) );
Simple_Redis_Cache_Page_Invalidator::site_changed();
Simple_Redis_Cache_Page_Invalidator::redirects_changed( $sources );
$shutdown();
$assert( array( array( 'page', 'purge_on_content_change' ) ) === Simple_Redis_Cache_Purger::$calls, 'The page cache was cleared twice in one request.' );

// A failed purge is reported without breaking the save of the redirect.
$request( $settings( array( 'invalidate_listings_on_post_update' => false ), array( 'purge_on_post_update' => true ) ) );
Simple_Redis_Cache_Purger::$fail = true;
Simple_Redis_Cache_Page_Invalidator::redirects_changed( $sources );
$shutdown();
$assert( 1 === count( Simple_Redis_Cache_Admin::$notices ) && str_contains( Simple_Redis_Cache_Admin::$notices[0], 'cached 404 pages' ) && str_contains( Simple_Redis_Cache_Admin::$notices[0], 'Redis is unavailable.' ), 'A failed purge was not reported.' );
$assert( null === Simple_Redis_Cache_Cloudflare::$urls, 'The edge was cleared while Redis still served the old 404s.' );

// Whatever the action is given, the 404s go.
$request( $settings() );
Simple_Redis_Cache_Page_Invalidator::redirects_changed( 'not a list' );
$shutdown();
$assert( 1 === Simple_Redis_Cache_Redis::$bumps, 'Sources that are no list stopped the invalidation.' );

echo "Simple SEO redirects test passed.\n";
