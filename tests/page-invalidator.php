<?php
/** Dependency-light WordPress/WPML/Polylang invalidator regression test. */

declare(strict_types=1);

// A test script, not part of the plugin: never run it through a web server.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['src_test_actions'] = array();
$GLOBALS['src_test_config']  = array(
	'page' => array(
		'enabled'                                  => true,
		'invalidate_on_post_update'                => true,
		'invalidate_term_archives_on_post_update' => true,
	),
);

function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['src_test_actions'][ $hook ][] = array( $callback, $priority, $accepted_args );
}

function wp_is_post_revision( int $post_id ): bool {
	return false;
}

function wp_is_post_autosave( int $post_id ): bool {
	return false;
}

function get_post_type_object( string $post_type ): object {
	return (object) array( 'name' => $post_type, 'publicly_queryable' => 'private_type' !== $post_type );
}

function is_post_type_viewable( object $post_type ): bool {
	return ! empty( $post_type->publicly_queryable );
}

function get_post_type( int $post_id ): string|false {
	return $post_id > 0 ? 'post' : false;
}

function get_taxonomy( string $taxonomy ): object|false {
	if ( '' === $taxonomy ) {
		return false;
	}

	// "profile" stands for a public taxonomy registered against something other than
	// a post type, which set_object_terms also fires for.
	return (object) array(
		'name'               => $taxonomy,
		'publicly_queryable' => 'internal' !== $taxonomy,
		'object_type'        => 'profile' === $taxonomy ? array( 'user' ) : array( 'post', 'page' ),
	);
}

function is_taxonomy_viewable( object $taxonomy ): bool {
	return ! empty( $taxonomy->publicly_queryable );
}

function get_object_taxonomies( string $post_type, string $output = 'names' ): array {
	unset( $post_type );
	$objects = array(
		'category' => get_taxonomy( 'category' ),
		'topic'    => get_taxonomy( 'topic' ),
		'internal' => get_taxonomy( 'internal' ),
	);
	return 'objects' === $output ? $objects : array_keys( $objects );
}

function wp_get_object_terms( int $post_id, string|array $taxonomy, array $args = array() ): array {
	unset( $args );
	$taxonomy = is_array( $taxonomy ) ? (string) reset( $taxonomy ) : $taxonomy;
	$map      = array(
		1 => array(
			'category' => array( (object) array( 'term_id' => 11, 'taxonomy' => 'category', 'term_taxonomy_id' => 111 ) ),
			'topic'    => array( (object) array( 'term_id' => 21, 'taxonomy' => 'topic', 'term_taxonomy_id' => 211 ) ),
			'internal' => array( (object) array( 'term_id' => 91, 'taxonomy' => 'internal', 'term_taxonomy_id' => 911 ) ),
		),
		2 => array(
			'category' => array( (object) array( 'term_id' => 12, 'taxonomy' => 'category', 'term_taxonomy_id' => 121 ) ),
			'topic'    => array(),
			'internal' => array(),
		),
		3 => array(
			'category' => array( (object) array( 'term_id' => 13, 'taxonomy' => 'category', 'term_taxonomy_id' => 131 ) ),
			'topic'    => array(),
			'internal' => array(),
		),
	);
	return $map[ $post_id ][ $taxonomy ] ?? array();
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

function get_ancestors( int $object_id, string $object_type = '', string $resource_type = '' ): array {
	unset( $object_type, $resource_type );
	return in_array( $object_id, array( 11, 12, 13, 14 ), true ) ? array( 10 ) : array();
}

function get_term( int $term_id, string $taxonomy = '' ): object|false {
	if ( $term_id < 1 || '' === $taxonomy ) {
		return false;
	}
	return (object) array( 'term_id' => $term_id, 'taxonomy' => $taxonomy, 'term_taxonomy_id' => 100 );
}

function get_term_by( string $field, int|string $value, string $taxonomy = '' ): object|false {
	// WordPress allows a term_taxonomy_id lookup without naming the taxonomy.
	if ( 'term_taxonomy_id' !== $field || (int) $value < 1 ) {
		return false;
	}
	$taxonomy = '' !== $taxonomy ? $taxonomy : 'category';
	$term_ids = array( 111 => 11, 112 => 14 );
	return (object) array(
		'term_id'          => $term_ids[ (int) $value ] ?? (int) $value,
		'taxonomy'         => $taxonomy,
		'term_taxonomy_id' => (int) $value,
	);
}

function pll_get_post_translations( int $post_id ): array {
	return array( 'uk' => 1, 'en' => 2 );
}

function has_filter( string $hook ): bool {
	return in_array( $hook, array( 'wpml_element_trid', 'wpml_get_element_translations' ), true );
}

function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
	return match ( $hook ) {
		'wpml_element_type' => 'post_post',
		'wpml_element_trid' => 42,
		'wpml_get_element_translations' => array(
			'uk' => (object) array( 'element_id' => 1 ),
			'en' => (object) array( 'element_id' => 3 ),
		),
		default => $value,
	};
}

function __( string $text, string $domain = 'default' ): string {
	return $text;
}

final class Simple_Redis_Cache_Config {
	public static function get(): array {
		return $GLOBALS['src_test_config'];
	}

	public static function is_foreign( ?array $config = null ): bool {
		return ! empty( $GLOBALS['src_test_foreign'] );
	}
}

final class Simple_Redis_Cache_Redis {
	/** @var array{post?:int[],term?:int[]} */
	public static array $invalidated = array();
	public static bool $fail = false;
	/** Number of atomic bumps requested. */
	public static int $calls = 0;

	public function __construct( array $config ) {
		unset( $config );
	}

	public function bump_page_content_versions( array $resources ): int|false {
		++self::$calls;
		if ( self::$fail ) {
			return false;
		}
		self::$invalidated = $resources;
		return count( (array) ( $resources['post'] ?? array() ) ) + count( (array) ( $resources['term'] ?? array() ) );
	}

	public function display_error(): ?string {
		return self::$fail ? 'connection failed' : null;
	}
}

final class Simple_Redis_Cache_Admin {
	/** @var array<int, array{message:string,type:string}> */
	public static array $notices = array();

	public static function queue_notice( string $message, string $type = 'info' ): void {
		self::$notices[] = array( 'message' => $message, 'type' => $type );
	}
}

final class Simple_Redis_Cache_Cloudflare {
	/** @var string[]|null Last URL set handed to the edge, or null when never called. */
	public static ?array $purged = null;
	public static bool $fail = false;

	/** @param array<string, mixed>|null $config */
	public static function should_purge_for( string $trigger, ?array $config = null ): bool {
		$config = $config ?? Simple_Redis_Cache_Config::get();
		return ! empty( $config['cloudflare'][ $trigger ] );
	}

	/** @param string[] $urls */
	public static function purge_urls( array $urls, ?array $config = null ): array|WP_Error {
		self::$purged = $urls;
		return self::$fail
			? new WP_Error( 'src_cloudflare_api_error', 'Cloudflare rejected the request.' )
			: array( 'purged' => count( $urls ), 'skipped' => 0 );
	}
}

$GLOBALS['src_test_post_status'] = 'publish';

function get_post( mixed $post ): object|false {
	if ( is_object( $post ) ) {
		return $post;
	}
	$post_id = (int) $post;
	return $post_id > 0
		? (object) array( 'ID' => $post_id, 'post_status' => $GLOBALS['src_test_post_status'], 'post_type' => 'post' )
		: false;
}

function get_post_status_object( string $status ): object|false {
	$viewable = array( 'publish', 'private' );
	return '' === $status ? false : (object) array( 'name' => $status, 'viewable' => in_array( $status, $viewable, true ) );
}

function is_post_status_viewable( object $status ): bool {
	return ! empty( $status->viewable );
}

/** Mirrors core: a non-viewable status falls back to the plain ?p=ID permalink. */
function get_permalink( mixed $post ): string {
	$post = get_post( $post );
	if ( ! is_object( $post ) ) {
		return '';
	}

	$status = get_post_status_object( (string) $post->post_status );
	if ( ! is_object( $status ) || ! is_post_status_viewable( $status ) ) {
		return 'https://example.test/?p=' . (int) $post->ID;
	}

	return 'https://example.test/post-' . (int) $post->ID . '/';
}

function get_term_link( object $term ): string {
	return $GLOBALS['src_test_term_link'] ?? 'https://example.test/term-' . $term->term_taxonomy_id . '/';
}

// Loaded first by the plugin's main file, in every kind of request.
require_once dirname( __DIR__ ) . '/includes/class-simple-redis-cache-early-config.php';
require_once dirname( __DIR__ ) . '/includes/class-simple-redis-cache-page-invalidator.php';

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};

Simple_Redis_Cache_Page_Invalidator::init();
$assert( isset( $GLOBALS['src_test_actions']['post_updated'] ), 'The post_updated hook was not registered.' );
$assert( isset( $GLOBALS['src_test_actions']['set_object_terms'] ), 'The set_object_terms hook was not registered.' );
$assert( 6 === $GLOBALS['src_test_actions']['set_object_terms'][0][2], 'The complete set_object_terms argument list was not requested.' );

$post = (object) array( 'post_type' => 'post' );
Simple_Redis_Cache_Page_Invalidator::set_object_terms( 1, array(), array( 112 ), 'category', false, array( 111 ) );
Simple_Redis_Cache_Page_Invalidator::post_updated( 1, $post, $post );
$assert( isset( $GLOBALS['src_test_actions']['shutdown'] ), 'The deferred invalidation hook was not scheduled.' );

Simple_Redis_Cache_Page_Invalidator::flush();
$posts = Simple_Redis_Cache_Redis::$invalidated['post'] ?? array();
$terms = Simple_Redis_Cache_Redis::$invalidated['term'] ?? array();
sort( $posts, SORT_NUMERIC );
sort( $terms, SORT_NUMERIC );
$assert( array( 1, 2, 3 ) === $posts, 'The updated post and all WPML/Polylang translations were not invalidated together.' );
$assert( array( 100, 111, 112, 121, 131, 211 ) === $terms, 'Old, new, translated, custom-taxonomy, and hierarchical parent archives were not invalidated together.' );
$assert( ! in_array( 911, $terms, true ), 'A non-viewable taxonomy archive was invalidated.' );

// set_object_terms fires for every object type and its IDs are unique only within
// a taxonomy, so a public taxonomy attached to users must never be mistaken for a
// post relationship just because the object ID matches an existing post.
Simple_Redis_Cache_Redis::$invalidated = array();
Simple_Redis_Cache_Page_Invalidator::set_object_terms( 1, array(), array( 501 ), 'profile', false, array( 500 ) );
Simple_Redis_Cache_Page_Invalidator::flush();
$assert(
	empty( Simple_Redis_Cache_Redis::$invalidated['term'] ) && empty( Simple_Redis_Cache_Redis::$invalidated['post'] ),
	'A taxonomy that does not apply to the post type invalidated the post and its terms.'
);

$GLOBALS['src_test_config']['page']['invalidate_on_post_update'] = false;
Simple_Redis_Cache_Page_Invalidator::post_updated( 1, $post, $post );
Simple_Redis_Cache_Page_Invalidator::flush();
$assert( ! isset( Simple_Redis_Cache_Redis::$invalidated['post'] ), 'The disabled singular-page invalidation option still invalidated posts.' );
$assert( ! empty( Simple_Redis_Cache_Redis::$invalidated['term'] ), 'The independent taxonomy-archive option stopped working with singular invalidation disabled.' );

$GLOBALS['src_test_config']['page']['invalidate_on_post_update']                = true;
$GLOBALS['src_test_config']['page']['invalidate_term_archives_on_post_update'] = false;
Simple_Redis_Cache_Page_Invalidator::post_updated( 1, $post, $post );
Simple_Redis_Cache_Page_Invalidator::flush();
$assert( ! empty( Simple_Redis_Cache_Redis::$invalidated['post'] ), 'The singular-page option stopped working with taxonomy invalidation disabled.' );
$assert( ! isset( Simple_Redis_Cache_Redis::$invalidated['term'] ), 'The disabled taxonomy-archive option still invalidated terms.' );

$GLOBALS['src_test_config']['page']['invalidate_term_archives_on_post_update'] = true;

// Cloudflare purging is opt-in and mirrors exactly what the Redis side invalidated.
Simple_Redis_Cache_Redis::$invalidated  = array();
Simple_Redis_Cache_Cloudflare::$purged  = null;
Simple_Redis_Cache_Page_Invalidator::post_updated( 1, $post, $post );
Simple_Redis_Cache_Page_Invalidator::flush();
$assert( null === Simple_Redis_Cache_Cloudflare::$purged, 'Cloudflare was purged while the option was disabled.' );

$GLOBALS['src_test_config']['cloudflare'] = array( 'purge_on_post_update' => true );
Simple_Redis_Cache_Redis::$invalidated = array();
Simple_Redis_Cache_Cloudflare::$purged = null;
Simple_Redis_Cache_Page_Invalidator::set_object_terms( 1, array(), array( 112 ), 'category', false, array( 111 ) );
Simple_Redis_Cache_Page_Invalidator::post_updated( 1, $post, $post );
Simple_Redis_Cache_Page_Invalidator::flush();
$purged_urls = Simple_Redis_Cache_Cloudflare::$purged ?? array();
sort( $purged_urls, SORT_STRING );
$assert( in_array( 'https://example.test/post-1/', $purged_urls, true ), 'The updated post URL was not purged from Cloudflare.' );
$assert( in_array( 'https://example.test/term-112/', $purged_urls, true ), 'A new term archive URL was not purged from Cloudflare.' );
$assert( in_array( 'https://example.test/term-111/', $purged_urls, true ), 'The previous term archive URL was not purged from Cloudflare.' );
$assert( in_array( 'https://example.test/post-2/', $purged_urls, true ), 'A translated post URL was not purged from Cloudflare.' );

// Unpublishing is the case the edge cares about most: at shutdown the post no
// longer resolves to the address the CDN holds, so the pre-update permalink must
// have been captured while the old status was still in place.
Simple_Redis_Cache_Redis::$invalidated = array();
Simple_Redis_Cache_Cloudflare::$purged = null;
$published = (object) array( 'ID' => 1, 'post_type' => 'post', 'post_status' => 'publish' );
$drafted   = (object) array( 'ID' => 1, 'post_type' => 'post', 'post_status' => 'draft' );
$GLOBALS['src_test_post_status'] = 'draft';
Simple_Redis_Cache_Page_Invalidator::post_updated( 1, $drafted, $published );
Simple_Redis_Cache_Page_Invalidator::flush();
$unpublished_urls = Simple_Redis_Cache_Cloudflare::$purged ?? array();
$assert( in_array( 'https://example.test/post-1/', $unpublished_urls, true ), 'Unpublishing did not purge the address the CDN was actually holding.' );
$assert( ! in_array( 'https://example.test/?p=1', $unpublished_urls, true ), 'Unpublishing purged the plain ?p=ID address, which no visitor ever requested.' );

// A post that was never public has no address on the edge. Its term archives are
// still real public pages, so those may be purged — but the draft's own plain
// ?p=ID address must never be, since no visitor ever requested it.
Simple_Redis_Cache_Redis::$invalidated = array();
Simple_Redis_Cache_Cloudflare::$purged = null;
Simple_Redis_Cache_Page_Invalidator::post_updated( 1, $drafted, $drafted );
Simple_Redis_Cache_Page_Invalidator::flush();
$draft_urls = Simple_Redis_Cache_Cloudflare::$purged ?? array();
foreach ( $draft_urls as $draft_url ) {
	$assert( ! str_contains( $draft_url, '?p=' ), 'Saving a draft purged the plain ?p=ID address: ' . $draft_url );
}
$assert( ! in_array( 'https://example.test/post-1/', $draft_urls, true ), 'Saving a draft purged a published address the post no longer has.' );

$GLOBALS['src_test_post_status'] = 'publish';

// With only taxonomy invalidation enabled, the pre-update post address is not
// something this flush invalidated, so it must not consume the URL budget.
$GLOBALS['src_test_config']['page']['invalidate_on_post_update'] = false;
Simple_Redis_Cache_Redis::$invalidated = array();
Simple_Redis_Cache_Cloudflare::$purged = null;
Simple_Redis_Cache_Page_Invalidator::set_object_terms( 1, array(), array( 112 ), 'category', false, array( 111 ) );
Simple_Redis_Cache_Page_Invalidator::post_updated( 1, $published, $published );
Simple_Redis_Cache_Page_Invalidator::flush();
$terms_only = Simple_Redis_Cache_Cloudflare::$purged ?? array();
$assert( ! empty( $terms_only ), 'Taxonomy-only invalidation stopped purging term archives from Cloudflare.' );
$assert( ! in_array( 'https://example.test/post-1/', $terms_only, true ), 'A captured post address was purged although singular invalidation was disabled.' );
$GLOBALS['src_test_config']['page']['invalidate_on_post_update'] = true;

// A failed Redis bump must not trigger an edge purge: the origin would only serve
// the same stale page straight back into the CDN for a fresh lifetime.
Simple_Redis_Cache_Redis::$fail        = true;
Simple_Redis_Cache_Cloudflare::$purged = null;
Simple_Redis_Cache_Page_Invalidator::post_updated( 1, $post, $post );
Simple_Redis_Cache_Page_Invalidator::flush();
$assert( null === Simple_Redis_Cache_Cloudflare::$purged, 'Cloudflare was purged even though the Redis invalidation had failed.' );
Simple_Redis_Cache_Redis::$fail    = false;
Simple_Redis_Cache_Admin::$notices = array();

// A Cloudflare failure is fail-open: the save still succeeds and a warning is queued.
Simple_Redis_Cache_Admin::$notices      = array();
Simple_Redis_Cache_Cloudflare::$fail    = true;
Simple_Redis_Cache_Redis::$invalidated  = array();
Simple_Redis_Cache_Page_Invalidator::post_updated( 1, $post, $post );
Simple_Redis_Cache_Page_Invalidator::flush();
$assert( 1 === count( Simple_Redis_Cache_Admin::$notices ), 'A Cloudflare purge failure did not queue exactly one warning.' );
$assert( 'warning' === Simple_Redis_Cache_Admin::$notices[0]['type'], 'A Cloudflare purge failure queued the wrong notice type.' );
$assert( ! empty( Simple_Redis_Cache_Redis::$invalidated['post'] ), 'A Cloudflare failure suppressed the Redis invalidation.' );

Simple_Redis_Cache_Cloudflare::$fail = false;
unset( $GLOBALS['src_test_config']['cloudflare'] );
Simple_Redis_Cache_Admin::$notices = array();

Simple_Redis_Cache_Redis::$fail = true;
Simple_Redis_Cache_Page_Invalidator::post_updated( 1, $post, $post );
Simple_Redis_Cache_Page_Invalidator::flush();
$assert( 1 === count( Simple_Redis_Cache_Admin::$notices ), 'A Redis invalidation failure did not queue one administrator warning.' );
$assert( 'warning' === Simple_Redis_Cache_Admin::$notices[0]['type'], 'A Redis invalidation failure queued the wrong notice type.' );

/* ---- Listing, term and site-change invalidation (0.8.0) ---------------- */

function home_url( string $path = '' ): string {
	return 'https://example.test' . $path;
}

function get_option( string $name, mixed $default_value = false ): mixed {
	return array( 'show_on_front' => 'page', 'page_for_posts' => 9 )[ $name ] ?? $default_value;
}

function get_post_type_archive_link( string $post_type ): string|false {
	return 'post' === $post_type ? false : 'https://example.test/' . $post_type . '/';
}

function pll_languages_list(): array {
	return array( 'uk', 'en' );
}

function pll_home_url( string $language ): string {
	return 'https://example.test/' . $language . '/';
}

final class Simple_Redis_Cache_Purger {
	/** @var string[] */
	public static array $scopes = array();

	public static function purge( string $scope = 'all' ): array|WP_Error {
		self::$scopes[] = $scope;
		return array( 'page_generation' => 2 );
	}
}

// Simple_Redis_Cache_Page_Capture is deliberately not defined: only the page-cache
// drop-in loads it, and admin, REST, cron and WP-CLI requests run without it.

$listing_post = static function ( string $status ): object {
	return (object) array( 'ID' => 1, 'post_type' => 'post', 'post_status' => $status );
};
$reset = static function (): void {
	Simple_Redis_Cache_Redis::$fail        = false;
	Simple_Redis_Cache_Admin::$notices     = array();
	Simple_Redis_Cache_Redis::$invalidated = array();
	Simple_Redis_Cache_Cloudflare::$purged = null;
	$GLOBALS['src_test_actions']           = array();
};

$GLOBALS['src_test_config']['page'] = array(
	'enabled'                                 => true,
	'invalidate_on_post_update'               => true,
	'invalidate_term_archives_on_post_update' => true,
	'invalidate_listings_on_post_update'      => true,
	'purge_on_site_change'                    => true,
);

// Scheduled publishing changes the status without post_updated.
$reset();
Simple_Redis_Cache_Page_Invalidator::transition_post_status( 'publish', 'future', $listing_post( 'publish' ) );
$assert( isset( $GLOBALS['src_test_actions']['shutdown'] ), 'Publishing a scheduled post did not schedule an invalidation.' );
Simple_Redis_Cache_Page_Invalidator::flush();
$assert( array( 1 ) === ( Simple_Redis_Cache_Redis::$invalidated['list'] ?? null ), 'Publishing a scheduled post did not invalidate the listing pages.' );
$assert( in_array( 1, Simple_Redis_Cache_Redis::$invalidated['post'] ?? array(), true ), 'Publishing a scheduled post did not invalidate the post itself.' );
$assert( ! empty( Simple_Redis_Cache_Redis::$invalidated['term'] ), 'Publishing a scheduled post did not invalidate its term archives.' );

// A change that never touches public output leaves the listings alone.
$reset();
Simple_Redis_Cache_Page_Invalidator::transition_post_status( 'draft', 'draft', $listing_post( 'draft' ) );
$assert( ! isset( $GLOBALS['src_test_actions']['shutdown'] ), 'Saving a draft scheduled an invalidation.' );
Simple_Redis_Cache_Page_Invalidator::post_updated( 1, $listing_post( 'draft' ), $listing_post( 'draft' ) );
Simple_Redis_Cache_Page_Invalidator::flush();
$assert( ! isset( Simple_Redis_Cache_Redis::$invalidated['list'] ), 'Editing a draft invalidated the listing pages.' );

// Unpublishing through wp_update_post() does reach the listings.
$reset();
Simple_Redis_Cache_Page_Invalidator::post_updated( 1, $listing_post( 'draft' ), $listing_post( 'publish' ) );
Simple_Redis_Cache_Page_Invalidator::flush();
$assert( array( 1 ) === ( Simple_Redis_Cache_Redis::$invalidated['list'] ?? null ), 'Unpublishing a post did not invalidate the listing pages.' );

// Permanent deletion of a published post.
$reset();
Simple_Redis_Cache_Page_Invalidator::before_delete_post( 1, $listing_post( 'publish' ) );
Simple_Redis_Cache_Page_Invalidator::flush();
$assert( array( 1 ) === ( Simple_Redis_Cache_Redis::$invalidated['list'] ?? null ) && in_array( 1, Simple_Redis_Cache_Redis::$invalidated['post'] ?? array(), true ), 'Deleting a published post did not invalidate it and the listing pages.' );

// Renaming or deleting a term invalidates its archive, its parent and the listings.
$reset();
Simple_Redis_Cache_Page_Invalidator::term_changed( 12, 112, 'category' );
Simple_Redis_Cache_Page_Invalidator::flush();
$assert( in_array( 112, Simple_Redis_Cache_Redis::$invalidated['term'] ?? array(), true ), 'Editing a term did not invalidate its archive.' );
$assert( array( 1 ) === ( Simple_Redis_Cache_Redis::$invalidated['list'] ?? null ), 'Editing a term did not invalidate the listing pages.' );

$reset();
$deleted_term = (object) array( 'term_id' => 12, 'term_taxonomy_id' => 112, 'parent' => 10, 'taxonomy' => 'category' );
Simple_Redis_Cache_Page_Invalidator::term_deleted( 12, 112, 'category', $deleted_term, array() );
Simple_Redis_Cache_Page_Invalidator::flush();
$assert( in_array( 112, Simple_Redis_Cache_Redis::$invalidated['term'] ?? array(), true ), 'Deleting a term did not invalidate its archive.' );

$reset();
Simple_Redis_Cache_Page_Invalidator::term_changed( 91, 911, 'internal' );
$assert( ! isset( $GLOBALS['src_test_actions']['shutdown'] ), 'Editing a term of a non-viewable taxonomy scheduled an invalidation.' );

// The edge copy of every listing address goes too.
$reset();
$GLOBALS['src_test_config']['cloudflare'] = array( 'purge_on_post_update' => true );
Simple_Redis_Cache_Page_Invalidator::transition_post_status( 'publish', 'future', (object) array( 'ID' => 1, 'post_type' => 'post', 'post_status' => 'publish' ) );
Simple_Redis_Cache_Page_Invalidator::flush();
$purged = (array) Simple_Redis_Cache_Cloudflare::$purged;
foreach ( array( 'https://example.test/', 'https://example.test/uk/', 'https://example.test/en/' ) as $listing_url ) {
	$assert( in_array( $listing_url, $purged, true ), "Listing URL {$listing_url} was not purged from Cloudflare." );
}
unset( $GLOBALS['src_test_config']['cloudflare'] );

// The listing token only moves while its option is on.
$reset();
$GLOBALS['src_test_config']['page']['invalidate_listings_on_post_update'] = false;
Simple_Redis_Cache_Page_Invalidator::transition_post_status( 'publish', 'future', $listing_post( 'publish' ) );
Simple_Redis_Cache_Page_Invalidator::flush();
$assert( ! isset( Simple_Redis_Cache_Redis::$invalidated['list'] ), 'The listing token changed although its option was off.' );
$GLOBALS['src_test_config']['page']['invalidate_listings_on_post_update'] = true;

// Settings copied from another installation must not touch its namespace.
$reset();
$GLOBALS['src_test_foreign'] = true;
Simple_Redis_Cache_Page_Invalidator::transition_post_status( 'publish', 'future', $listing_post( 'publish' ) );
Simple_Redis_Cache_Page_Invalidator::post_updated( 1, $listing_post( 'publish' ), $listing_post( 'publish' ) );
$assert( ! isset( $GLOBALS['src_test_actions']['shutdown'] ), 'A copied site queued an invalidation of the original site\'s namespace.' );
$GLOBALS['src_test_foreign'] = false;

// Site-wide changes clear the whole page cache, once, after the request.
$reset();
Simple_Redis_Cache_Page_Invalidator::option_updated( 'rewrite_rules' );
Simple_Redis_Cache_Page_Invalidator::acf_saved( 12 );
$assert( ! isset( $GLOBALS['src_test_actions']['shutdown'] ), 'An unrelated option or a post-level ACF save cleared the page cache.' );
foreach ( array( 'blogname', 'widget_text', 'theme_mods_twentytwentyfive' ) as $site_option ) {
	$reset();
	Simple_Redis_Cache_Page_Invalidator::option_updated( $site_option );
	$assert( isset( $GLOBALS['src_test_actions']['shutdown'] ), "Changing the {$site_option} option did not clear the page cache." );
	Simple_Redis_Cache_Page_Invalidator::flush_site_change();
}
$reset();
Simple_Redis_Cache_Page_Invalidator::acf_saved( 'options' );
$assert( isset( $GLOBALS['src_test_actions']['shutdown'] ), 'Saving an ACF options page did not clear the page cache.' );
Simple_Redis_Cache_Page_Invalidator::option_updated( 'blogname' );
Simple_Redis_Cache_Page_Invalidator::site_changed();
$assert( 1 === count( $GLOBALS['src_test_actions']['shutdown'] ?? array() ), 'Several site changes in one request did not schedule exactly one page purge.' );
Simple_Redis_Cache_Purger::$scopes = array();
Simple_Redis_Cache_Page_Invalidator::flush_site_change();
$assert( array( 'page' ) === Simple_Redis_Cache_Purger::$scopes, 'A site change did not clear exactly the page cache.' );

$reset();
$GLOBALS['src_test_config']['page']['purge_on_site_change'] = false;
Simple_Redis_Cache_Page_Invalidator::site_changed();
$assert( ! isset( $GLOBALS['src_test_actions']['shutdown'] ), 'A site change cleared the page cache although the option was off.' );
foreach ( array( 'transition_post_status', 'before_delete_post', 'edited_term', 'delete_term', 'wp_update_nav_menu', 'customize_save_after', 'switch_theme', 'upgrader_process_complete', 'updated_option', 'acf/save_post' ) as $hook ) {
	$GLOBALS['src_test_actions'] = array();
	Simple_Redis_Cache_Page_Invalidator::init();
	$assert( isset( $GLOBALS['src_test_actions'][ $hook ] ), "The {$hook} hook was not registered." );
}

// Site Editor objects are not public post types but render on every page.
$GLOBALS['src_test_config']['page']['purge_on_site_change'] = true;
// A classic menu item deleted on its own fires neither menu hook, only before_delete_post.
foreach ( array( 'wp_navigation', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_block', 'nav_menu_item' ) as $site_type ) {
	$reset();
	$site_object = (object) array( 'ID' => 70, 'post_type' => $site_type, 'post_status' => 'publish' );
	Simple_Redis_Cache_Page_Invalidator::transition_post_status( 'publish', 'publish', $site_object );
	$assert( isset( $GLOBALS['src_test_actions']['shutdown'] ), "Saving a {$site_type} in the Site Editor did not clear the page cache." );
	Simple_Redis_Cache_Page_Invalidator::flush_site_change();
	$reset();
	Simple_Redis_Cache_Page_Invalidator::before_delete_post( 70, $site_object );
	$assert( isset( $GLOBALS['src_test_actions']['shutdown'] ), "Deleting a {$site_type} did not clear the page cache." );
	Simple_Redis_Cache_Page_Invalidator::flush_site_change();
}

// Installing a plugin or theme changes nothing until it is activated; updating does.
$reset();
Simple_Redis_Cache_Page_Invalidator::upgraded( null, array( 'action' => 'install', 'type' => 'plugin' ) );
$assert( ! isset( $GLOBALS['src_test_actions']['shutdown'] ), 'Installing a plugin cleared the page cache.' );
Simple_Redis_Cache_Page_Invalidator::upgraded( null, array( 'action' => 'update', 'type' => 'theme' ) );
$assert( isset( $GLOBALS['src_test_actions']['shutdown'] ), 'Updating a theme did not clear the page cache.' );
Simple_Redis_Cache_Page_Invalidator::flush_site_change();
// Replacing an installed plugin or theme with an uploaded zip is an install for the
// upgrader, but it changes running code exactly like an update.
$GLOBALS['src_test_actions'] = array();
Simple_Redis_Cache_Page_Invalidator::init();
$overwrote = $GLOBALS['src_test_actions']['upgrader_overwrote_package'][0][0] ?? null;
$assert( array( Simple_Redis_Cache_Page_Invalidator::class, 'site_changed' ) === $overwrote, 'Replacing a plugin or theme with an uploaded package is not treated as a site change.' );
$reset();
Simple_Redis_Cache_Page_Invalidator::site_changed( '/tmp/package.zip', array( 'Name' => 'Some Plugin' ), 'plugin' );
$assert( isset( $GLOBALS['src_test_actions']['shutdown'] ), 'Replacing a plugin with an uploaded package did not clear the page cache.' );
Simple_Redis_Cache_Page_Invalidator::flush_site_change();
foreach ( array( 'wp_update_nav_menu_item', 'activated_plugin', 'deactivated_plugin', 'edit_terms', 'pre_delete_term' ) as $hook ) {
	$GLOBALS['src_test_actions'] = array();
	Simple_Redis_Cache_Page_Invalidator::init();
	$assert( isset( $GLOBALS['src_test_actions'][ $hook ] ), "The {$hook} hook was not registered." );
}

// A renamed term's old address is captured before the rename and purged too.
$reset();
$GLOBALS['src_test_config']['cloudflare'] = array( 'purge_on_post_update' => true );
$GLOBALS['src_test_term_link']            = 'https://example.test/category/old-slug/';
Simple_Redis_Cache_Page_Invalidator::term_changing( 12, 'category' );
$GLOBALS['src_test_term_link']            = 'https://example.test/category/new-slug/';
Simple_Redis_Cache_Page_Invalidator::term_changed( 12, 112, 'category' );
Simple_Redis_Cache_Page_Invalidator::flush();
$purged = (array) Simple_Redis_Cache_Cloudflare::$purged;
$assert( in_array( 'https://example.test/category/old-slug/', $purged, true ), 'The pre-rename address of a term archive was not purged from Cloudflare.' );
$assert( in_array( 'https://example.test/category/new-slug/', $purged, true ), 'The new address of a renamed term archive was not purged from Cloudflare.' );
unset( $GLOBALS['src_test_config']['cloudflare'], $GLOBALS['src_test_term_link'] );

/* ---- Terms removed with wp_remove_object_terms() (#8514) ----------------- */

$GLOBALS['src_test_actions'] = array();
Simple_Redis_Cache_Page_Invalidator::init();
$assert( 3 === ( $GLOBALS['src_test_actions']['deleted_term_relationships'][0][2] ?? null ), 'The deleted_term_relationships hook was not registered with its three arguments.' );

$sorted = static function ( string $type ): array {
	$ids = (array) ( Simple_Redis_Cache_Redis::$invalidated[ $type ] ?? array() );
	sort( $ids, SORT_NUMERIC );
	return $ids;
};
$GLOBALS['src_test_post_status'] = 'publish';

// Removing a category from a published post: the post with its translations, the
// archive it left (112, not among its current terms) and that archive's parent.
$reset();
Simple_Redis_Cache_Redis::$calls = 0;
Simple_Redis_Cache_Page_Invalidator::term_relationships_deleted( 1, array( 112 ), 'category' );
$assert( isset( $GLOBALS['src_test_actions']['shutdown'] ), 'Removing a term from a published post scheduled no invalidation.' );
Simple_Redis_Cache_Page_Invalidator::flush();
$assert( array( 1, 2, 3 ) === $sorted( 'post' ), 'Removing a term did not invalidate the post and its translations.' );
$assert( in_array( 112, $sorted( 'term' ), true ), 'Removing a term did not invalidate the archive the post left.' );
$assert( in_array( 100, $sorted( 'term' ), true ), 'Removing a term did not invalidate the parent of the archive the post left.' );
$assert( ! in_array( 911, $sorted( 'term' ), true ), 'Removing a term invalidated a non-viewable taxonomy archive.' );

// The edge copies go too.
$reset();
$GLOBALS['src_test_config']['cloudflare'] = array( 'purge_on_post_update' => true );
Simple_Redis_Cache_Page_Invalidator::term_relationships_deleted( 1, array( 112 ), 'category' );
Simple_Redis_Cache_Page_Invalidator::flush();
$purged = (array) Simple_Redis_Cache_Cloudflare::$purged;
$assert( in_array( 'https://example.test/term-112/', $purged, true ), 'The archive a post left was not purged from Cloudflare.' );
$assert( in_array( 'https://example.test/post-1/', $purged, true ), 'The post whose term was removed was not purged from Cloudflare.' );
unset( $GLOBALS['src_test_config']['cloudflare'] );

// wp_set_object_terms() removes terms through wp_remove_object_terms() and then
// fires set_object_terms: still exactly one bump, of exactly the same resources.
$reset();
Simple_Redis_Cache_Redis::$calls = 0;
Simple_Redis_Cache_Page_Invalidator::set_object_terms( 1, array(), array( 112 ), 'category', false, array( 111 ) );
Simple_Redis_Cache_Page_Invalidator::flush();
$set_only = Simple_Redis_Cache_Redis::$invalidated;
$reset();
Simple_Redis_Cache_Redis::$calls = 0;
Simple_Redis_Cache_Page_Invalidator::term_relationships_deleted( 1, array( 111 ), 'category' );
Simple_Redis_Cache_Page_Invalidator::set_object_terms( 1, array(), array( 112 ), 'category', false, array( 111 ) );
$assert( 1 === count( $GLOBALS['src_test_actions']['shutdown'] ?? array() ), 'Removing and setting terms in one call scheduled more than one flush.' );
Simple_Redis_Cache_Page_Invalidator::flush();
Simple_Redis_Cache_Page_Invalidator::flush();
$assert( 1 === Simple_Redis_Cache_Redis::$calls, 'Removing and setting terms in one call bumped the versions more than once.' );
$both = Simple_Redis_Cache_Redis::$invalidated;
foreach ( array( 'post', 'term' ) as $type ) {
	sort( $set_only[ $type ], SORT_NUMERIC );
	sort( $both[ $type ], SORT_NUMERIC );
}
$assert( $set_only === $both, 'Removing terms before set_object_terms changed what was invalidated.' );

// A draft or a trashed post was in no public archive; another object type's
// taxonomy and a non-viewable taxonomy are not post archives at all.
$reset();
$GLOBALS['src_test_post_status'] = 'trash';
Simple_Redis_Cache_Page_Invalidator::term_relationships_deleted( 1, array( 112 ), 'category' );
$GLOBALS['src_test_post_status'] = 'publish';
Simple_Redis_Cache_Page_Invalidator::term_relationships_deleted( 1, array( 500 ), 'profile' );
Simple_Redis_Cache_Page_Invalidator::term_relationships_deleted( 1, array( 911 ), 'internal' );
$assert( ! isset( $GLOBALS['src_test_actions']['shutdown'] ), 'Removing terms from a non-public post, another object type or a hidden taxonomy scheduled an invalidation.' );

// The taxonomy option governs this exactly as it governs set_object_terms.
$reset();
$GLOBALS['src_test_config']['page']['invalidate_term_archives_on_post_update'] = false;
Simple_Redis_Cache_Page_Invalidator::term_relationships_deleted( 1, array( 112 ), 'category' );
$assert( ! isset( $GLOBALS['src_test_actions']['shutdown'] ), 'Removing a term invalidated archives with the taxonomy option off.' );
$GLOBALS['src_test_config']['page']['invalidate_term_archives_on_post_update'] = true;

/* ---- purge_post_now(): one post on request (the flush-post ability) -------- */

$sorted = static function ( array $values ): array {
	$values = array_map( 'intval', $values );
	sort( $values );
	return $values;
};
$GLOBALS['src_test_config']['page']       = array(
	'enabled'                                 => true,
	'invalidate_on_post_update'               => true,
	'invalidate_term_archives_on_post_update' => true,
	'invalidate_listings_on_post_update'      => true,
	'purge_on_site_change'                    => true,
);
$GLOBALS['src_test_config']['cloudflare'] = array();
$GLOBALS['src_test_post_status']          = 'publish';

// Just the post and its translations, right away, with nothing left queued.
$reset();
$result = Simple_Redis_Cache_Page_Invalidator::purge_post_now( 1 );
$assert( is_array( $result ) && 'cleared' === $result['page_cache'], 'Clearing one post did not report the page cache as cleared.' );
$assert( array( 1, 2, 3 ) === $sorted( Simple_Redis_Cache_Redis::$invalidated['post'] ?? array() ), 'Clearing one post did not invalidate it with all its translations.' );
$assert( ! isset( Simple_Redis_Cache_Redis::$invalidated['term'] ) && ! isset( Simple_Redis_Cache_Redis::$invalidated['list'] ), 'Clearing one post without related pages invalidated archives or listings.' );
$assert( ! isset( $GLOBALS['src_test_actions']['shutdown'] ), 'Clearing one post deferred work to shutdown instead of doing it now.' );
$assert( null === Simple_Redis_Cache_Cloudflare::$purged && str_starts_with( (string) $result['cloudflare'], 'not purged' ), 'Clearing one post purged Cloudflare although post-update purging is off.' );

// With related pages: the current term archives and the listing token as well,
// without disturbing terms this request had already queued.
$reset();
Simple_Redis_Cache_Page_Invalidator::set_object_terms( 1, array(), array( 112 ), 'category', false, array( 111 ) );
$queued_terms = ( new ReflectionProperty( Simple_Redis_Cache_Page_Invalidator::class, 'pending_term_taxonomy_ids' ) )->getValue();
$result       = Simple_Redis_Cache_Page_Invalidator::purge_post_now( 1, true );
$assert( array( 1 ) === ( Simple_Redis_Cache_Redis::$invalidated['list'] ?? null ), 'Clearing a post with related pages did not invalidate the listing pages.' );
$assert( in_array( 111, Simple_Redis_Cache_Redis::$invalidated['term'] ?? array(), true ) && in_array( 100, Simple_Redis_Cache_Redis::$invalidated['term'] ?? array(), true ), 'Clearing a post with related pages did not invalidate its current term archives and their parents.' );
$assert( $queued_terms === ( new ReflectionProperty( Simple_Redis_Cache_Page_Invalidator::class, 'pending_term_taxonomy_ids' ) )->getValue(), 'Clearing one post changed the term archives this request had queued.' );
$assert( true === $result['listing_pages'] && $result['term_archives'] > 0, 'The result did not say which related pages were cleared.' );
Simple_Redis_Cache_Page_Invalidator::flush();

// Related pages follow the settings that tie pages to them.
$reset();
$GLOBALS['src_test_config']['page']['invalidate_term_archives_on_post_update'] = false;
$GLOBALS['src_test_config']['page']['invalidate_listings_on_post_update']      = false;
Simple_Redis_Cache_Page_Invalidator::purge_post_now( 1, true );
$assert( ! isset( Simple_Redis_Cache_Redis::$invalidated['term'] ) && ! isset( Simple_Redis_Cache_Redis::$invalidated['list'] ), 'Clearing related pages bumped tokens no cached page is tied to.' );
$GLOBALS['src_test_config']['page']['invalidate_term_archives_on_post_update'] = true;
$GLOBALS['src_test_config']['page']['invalidate_listings_on_post_update']      = true;

// Cloudflare gets the same addresses, after Redis.
$reset();
$GLOBALS['src_test_config']['cloudflare'] = array( 'purge_on_post_update' => true );
$result = Simple_Redis_Cache_Page_Invalidator::purge_post_now( 1 );
$assert( 'purged' === $result['cloudflare'] && in_array( 'https://example.test/post-1/', Simple_Redis_Cache_Cloudflare::$purged ?? array(), true ), 'Clearing one post did not purge its address at Cloudflare.' );
$reset();
Simple_Redis_Cache_Redis::$fail = true;
$result = Simple_Redis_Cache_Page_Invalidator::purge_post_now( 1 );
$assert( is_wp_error( $result ) && null === Simple_Redis_Cache_Cloudflare::$purged, 'A failed Redis invalidation still purged the edge or reported success.' );
$reset();
Simple_Redis_Cache_Cloudflare::$fail = true;
$result                              = Simple_Redis_Cache_Page_Invalidator::purge_post_now( 1 );
Simple_Redis_Cache_Cloudflare::$fail = false;
$assert( is_array( $result ) && 'cleared' === $result['page_cache'] && str_starts_with( (string) $result['cloudflare'], 'purge failed' ), 'A Cloudflare failure hid the successful local clear or was not reported.' );

// An edge-only site purges just the addresses.
$reset();
$GLOBALS['src_test_config']['page']['enabled'] = false;
$result = Simple_Redis_Cache_Page_Invalidator::purge_post_now( 1 );
$assert( is_array( $result ) && 'not enabled' === $result['page_cache'] && 0 === count( Simple_Redis_Cache_Redis::$invalidated ) && null !== Simple_Redis_Cache_Cloudflare::$purged, 'An edge-only site did not purge just the Cloudflare addresses.' );
$GLOBALS['src_test_config']['cloudflare'] = array();
$reset();
$assert( is_wp_error( Simple_Redis_Cache_Page_Invalidator::purge_post_now( 1 ) ), 'Clearing a post with neither the page cache nor Cloudflare purging reported success.' );
$GLOBALS['src_test_config']['page']['enabled'] = true;

// Pages not tied to posts cannot be cleared one by one: say so instead of pretending.
$reset();
$GLOBALS['src_test_config']['page']['invalidate_on_post_update'] = false;
$result = Simple_Redis_Cache_Page_Invalidator::purge_post_now( 1 );
$assert( is_wp_error( $result ) && 0 === count( Simple_Redis_Cache_Redis::$invalidated ), 'Clearing one post with per-post invalidation off bumped a token no page checks, or reported success.' );
$GLOBALS['src_test_config']['page']['invalidate_on_post_update'] = true;

// A draft has no cached page; clearing it must not let an author bust site-wide caches.
$reset();
$GLOBALS['src_test_config']['cloudflare'] = array( 'purge_on_post_update' => true );
$GLOBALS['src_test_post_status']          = 'draft';
$result                                   = Simple_Redis_Cache_Page_Invalidator::purge_post_now( 1, true );
$GLOBALS['src_test_post_status']          = 'publish';
$GLOBALS['src_test_config']['cloudflare'] = array();
$assert( is_wp_error( $result ) && 0 === count( Simple_Redis_Cache_Redis::$invalidated ) && null === Simple_Redis_Cache_Cloudflare::$purged, 'Clearing a draft bumped listings or purged edge URLs.' );

// Nothing to clear for a missing post, a revision or a type without public pages,
// and never anything on settings copied from another site.
foreach ( array( 0 => 'a missing post', -3 => 'a negative ID' ) as $missing_id => $label ) {
	$reset();
	$assert( is_wp_error( Simple_Redis_Cache_Page_Invalidator::purge_post_now( $missing_id ) ) && 0 === count( Simple_Redis_Cache_Redis::$invalidated ), "Clearing {$label} did not fail cleanly." );
}
$reset();
$GLOBALS['src_test_foreign'] = true;
$assert( is_wp_error( Simple_Redis_Cache_Page_Invalidator::purge_post_now( 1 ) ) && 0 === count( Simple_Redis_Cache_Redis::$invalidated ), 'Settings copied from another site cleared a post.' );
$GLOBALS['src_test_foreign'] = false;

echo "OK: content, listing, term and site changes invalidate the right pages while failing open.\n";
