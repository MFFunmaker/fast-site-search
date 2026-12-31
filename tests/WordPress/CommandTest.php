<?php

/**
 * "wp ikes-fast-site-search" says what is true, and fails when something is wrong, so that a script can notice.
 */

use IkesFastSiteSearch\Indexing\Application\DescribeIndex;
use IkesFastSiteSearch\Indexing\Infrastructure\OptionIndexStates;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbStorage;
use IkesFastSiteSearch\Indexing\WordPress\IndexCommand;
use IkesFastSiteSearch\Indexing\WordPress\Worker;
use IkesFastSiteSearch\Language\Domain\EnglishStemmer;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

if ( ! class_exists( 'WP_CLI' ) ) {
	/**
	 * What the command needs of WP-CLI, which is not there in the tests.
	 */
	final class WP_CLI { // phpcs:ignore

		/** @var list<string> */
		public static array $said = array();

		public static function log( string $message ): void {
			self::$said[] = $message;
		}

		public static function success( string $message ): void {
			self::$said[] = "Success: $message";
		}

		public static function warning( string $message ): void {
			self::$said[] = "Warning: $message";
		}

		public static function error( string $message ): never {
			self::$said[] = "Error: $message";
			self::halt( 1 );
		}

		public static function halt( int $code ): never {
			throw new DomainException( 'The command ends', $code );
		}
	}
}

beforeEach( fn () => empty_site() );

/**
 * @return array{int, string} The exit code and what it said.
 */
function command( string $name ): array {
	$listeners = array_column( $GLOBALS['wp_filter']['ikes_fast_site_search_work']->callbacks[10], 'function' );
	$worker    = Closure::bind( fn () => ( new ReflectionFunction( reset( $listeners ) ) )->getClosureThis(), null )();
	$db        = new Database( $GLOBALS['wpdb'] );
	$describe  = fn () => new DescribeIndex( new OptionIndexStates( $db, $GLOBALS['wpdb']->options ), new WpdbStorage( $db, $GLOBALS['wpdb'], index_lock( $db ), fn () => new EnglishStemmer() ) );

	expect( $worker )->toBeInstanceOf( Worker::class );
	WP_CLI::$said = array();
	$code         = 0;

	try {
		( new IndexCommand( $describe, $worker ) )->$name();
	} catch ( DomainException $end ) {
		$code = $end->getCode();
	}

	return array( $code, implode( "\n", WP_CLI::$said ) );
}

it( 'makes a new index', function () {
	a_post( 'Oak cabinet' );
	a_post( 'Walnut cabinet' );
	[ $code, $said ] = command( 'rebuild' );

	expect( $code )->toBe( 0 )
		->and( $said )->toContain( 'Success: Indexed 2 posts' )
		->and( command( 'status' ) )->toBe( array( 0, "The index answers searches.\nPosts: 2\nChanged and not read again yet: 0" ) );
} );

it( 'fails when a post could not be indexed, and names it', function ( int $others, bool $is_used ) {
	for ( $i = 0; $i < $others; $i++ ) {
		wp_insert_post( array( 'post_title' => "Cabinet $i", 'post_status' => 'publish' ) );
	}

	$id = a_post( 'Oak cabinet' );
	$fail = function ( array $fields, int $post_id ) use ( $id ) {
		return $post_id === $id ? throw new RuntimeException( 'No such oak' ) : $fields;
	};

	with_filter( 'ikes_fast_site_search_fields', $fail, function () use ( $id, $is_used ) {
		[ $code, $said ] = command( 'rebuild' );
		expect( $code )->toBe( 1 )
			->and( $said )->toContain( "Post $id could not be indexed", 'No such oak', $is_used ? 'All others are.' : 'the new index is not used' )
			->and( $said )->not->toContain( 'Success' );
	} );
} )->with( array(
	'one in many, which the index can do without' => array( 120, true ),
	'one of two, which it can not'                => array( 1, false ),
) );

it( 'names the posts that are indexed without what their blocks and shortcodes show', function () {
	$id = a_post( 'Oak cabinet' );
	give_up_on( $id );

	foreach ( array( 'status', 'rebuild' ) as $name ) {
		[ $code, $said ] = command( $name );
		expect( $code )->toBe( 0 )->and( $said )->toContain( "Warning: Post $id is indexed without what its blocks and shortcodes show", '[map]: No such key' );
	}
} );

it( 'makes no index for somebody who is logged in', function () {
	$id    = a_post( 'Oak cabinet' );
	$index = get_option( 'ikes_fast_site_search_index' );
	wp_set_current_user( 1 );
	[ $code, $said ] = command( 'rebuild' );

	expect( $code )->toBe( 1 )->and( $said )->toContain( 'without --user' )->and( get_option( 'ikes_fast_site_search_index' ) )->toBe( $index );
} );

it( 'fails when the database does', function () {
	a_post( 'Oak cabinet' );
	$error = null;

	while_failing( '/(INSERT|REPLACE) INTO \S*_postings/', function () use ( &$error ) {
		try {
			command( 'rebuild' );
		} catch ( RuntimeException $error ) {
			// WP-CLI shows it and ends with an error.
		}
	} );

	expect( $error )->not->toBeNull()
		->and( WP_CLI::$said )->toBe( array() )
		->and( found( 'oak' ) )->toHaveCount( 1 );
} );

it( 'fails when another process is at work', function () {
	$lock = index_lock( new Database( another_connection() ) );
	expect( $lock->acquire() )->toBeTrue();

	try {
		[ $code, $said ] = command( 'rebuild' );
		expect( $code )->toBe( 1 )->and( $said )->toContain( 'Error: Another process' );
	} finally {
		$lock->release();
	}
} );

it( 'fails when another process has taken over, because a post took too long', function () {
	global $wpdb;
	a_post( 'Oak cabinet' );
	$take = function ( array $fields ) use ( $wpdb ) {
		$wpdb->query( "UPDATE $wpdb->options SET option_value = '99999999999-other' WHERE option_name = 'ikes_fast_site_search_lock'" );
		return $fields;
	};

	with_filter(
		'ikes_fast_site_search_fields',
		$take,
		function () {
			[ $code, $said ] = command( 'rebuild' );
			expect( $code )->toBe( 1 )->and( $said )->toContain( 'Error: Another process' );
		}
	);
} );

it( 'fails as long as WordPress has to answer', function () {
	do_action( 'deactivate_ikes-fast-site-search/ikes-fast-site-search.php', false );
	[ $code, $said ] = command( 'status' );

	expect( $code )->toBe( 1 )->and( $said )->toContain( 'WordPress answers searches until the index is ready.' );
} );
