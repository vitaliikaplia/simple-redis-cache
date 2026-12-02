<?php
/**
 * Every plugin class that the plugin's normal runtime refers to must be loaded by
 * simple-redis-cache.php itself.
 *
 * The page-cache drop-in loads extra classes (the page capture, the request
 * validator, the loader) only for front-end requests it may cache. Code that runs
 * in admin, REST, cron or WP-CLI requests and touches one of them dies with
 * "Class not found" — 0.8.0–0.10.0 did exactly that with
 * Simple_Redis_Cache_Page_Capture::LISTING_RESOURCE_ID, so every targeted
 * invalidation after a post save in the editor failed at shutdown. Unit tests that
 * stub such a class cannot see it; this static check can.
 *
 * Usage: php tests/runtime-class-references.php
 */

declare(strict_types=1);

// A test script, not part of the plugin: never run it through a web server.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

$root = dirname( __DIR__ );

$failures = array();
$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

/**
 * Plugin classes a source declares and refers to (static access, ::class, new,
 * instanceof, catch), by line.
 *
 * @return array{declared: string[], used: array<string, int>}
 */
$scan = static function ( string $code ): array {
	$tokens = array_values(
		array_filter(
			PhpToken::tokenize( $code ),
			static fn ( PhpToken $token ): bool => ! $token->is( array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ) )
		)
	);
	$declared = array();
	$used     = array();
	foreach ( $tokens as $i => $token ) {
		if ( $token->is( array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ) ) && isset( $tokens[ $i + 1 ] ) && $tokens[ $i + 1 ]->is( T_STRING ) ) {
			$previous = $tokens[ $i - 1 ] ?? null;
			// `Foo::class` and `new class` are not declarations.
			if ( ! ( $previous && ( '::' === $previous->text || $previous->is( T_NEW ) ) ) ) {
				$declared[] = $tokens[ $i + 1 ]->text;
			}
			continue;
		}
		if ( ! $token->is( array( T_STRING, T_NAME_FULLY_QUALIFIED ) ) ) {
			continue;
		}
		$name = ltrim( $token->text, '\\' );
		if ( 1 !== preg_match( '/^Simple_Redis_Cache_\w+$/D', $name ) ) {
			continue;
		}
		$next     = $tokens[ $i + 1 ] ?? null;
		$previous = $tokens[ $i - 1 ] ?? null;
		if (
			( $next && '::' === $next->text ) ||
			( $previous && $previous->is( array( T_NEW, T_INSTANCEOF ) ) ) ||
			( $previous && '(' === $previous->text && ( $tokens[ $i - 2 ] ?? null ) && $tokens[ $i - 2 ]->is( T_CATCH ) )
		) {
			$used[ $name ] = $used[ $name ] ?? $token->line;
		}
	}

	return array( 'declared' => $declared, 'used' => $used );
};

// The files the main plugin file loads, in every kind of request.
$main = (string) file_get_contents( $root . '/simple-redis-cache.php' );
preg_match_all( "/require_once\s+SIMPLE_REDIS_CACHE_DIR\s*\.\s*'([^']+)'/", $main, $matches );
$runtime_files = $matches[1];
$assert( count( $runtime_files ) >= 10, 'The main plugin file seems to load too few classes (' . count( $runtime_files ) . ').' );

$declared = array();
$uses     = array();
foreach ( $runtime_files as $relative ) {
	$found = $scan( (string) file_get_contents( $root . '/' . $relative ) );
	foreach ( $found['declared'] as $class ) {
		$declared[ $class ] = $relative;
	}
	foreach ( $found['used'] as $class => $line ) {
		$uses[] = array( $class, $relative, $line );
	}
}

foreach ( $uses as list( $class, $relative, $line ) ) {
	$assert(
		isset( $declared[ $class ] ),
		"{$relative}:{$line} uses {$class}, which simple-redis-cache.php never loads; only a drop-in may, so admin, REST, cron and WP-CLI requests fail with \"Class not found\"."
	);
}

// The scanner sees what it must, so a passing run means something.
$sample = $scan( '<?php final class Simple_Redis_Cache_A { function f() { return Simple_Redis_Cache_B::X + \\Simple_Redis_Cache_C::y() + ( new Simple_Redis_Cache_D() instanceof Simple_Redis_Cache_E ); } } $x = Simple_Redis_Cache_A::class; class_exists( "Simple_Redis_Cache_F" );' );
$assert( array( 'Simple_Redis_Cache_A' ) === $sample['declared'], 'The scanner did not find the declared class.' );
$assert( array( 'Simple_Redis_Cache_A', 'Simple_Redis_Cache_B', 'Simple_Redis_Cache_C', 'Simple_Redis_Cache_D', 'Simple_Redis_Cache_E' ) === array_keys( array_intersect_key( array_fill_keys( array( 'Simple_Redis_Cache_A', 'Simple_Redis_Cache_B', 'Simple_Redis_Cache_C', 'Simple_Redis_Cache_D', 'Simple_Redis_Cache_E' ), true ), $sample['used'] ) ), 'The scanner missed a class reference: ' . implode( ', ', array_keys( $sample['used'] ) ) );
$assert( ! isset( $sample['used']['Simple_Redis_Cache_F'] ), 'The scanner took a class name in a string for a reference.' );

if ( ! empty( $failures ) ) {
	foreach ( $failures as $failure ) {
		fwrite( STDERR, 'FAIL: ' . $failure . "\n" );
	}
	exit( 1 );
}

echo 'OK: every plugin class the runtime uses (' . count( $uses ) . " references) is loaded by the main plugin file.\n";
