<?php

/**
 * The plugin is turned off and on again, updated, deleted, and the site gets another language.
 */

use FastSiteSearch\Indexing\Infrastructure\Tables;
use FastSiteSearch\Shared\Infrastructure\Database;

beforeEach( fn () => empty_site() );

afterEach( fn () => delete_option( 'WPLANG' ) );

/**
 * Gives the site another language, as if WordPress had its translation.
 */
function write_in( string $locale ): void {
	with_filter( 'get_available_languages', fn () => array( $locale ), fn () => update_option( 'WPLANG', $locale ) );
	new_request();
	expect( get_option( 'WPLANG' ) )->toBe( $locale );
}

function turn_off(): void {
	do_action( 'deactivate_fast-site-search/fast-site-search.php', false );
	take_plugin_away();
}

function turn_on(): void {
	new_request();
	do_action( 'activate_fast-site-search/fast-site-search.php', false );
	new_request();
	// WordPress doesn't expect to start twice.
	with_filter( 'doing_it_wrong_trigger_error', '__return_false', fn () => do_action( 'init' ) );
}

/**
 * @return list<string> The numbers of the indexes that have tables.
 */
function stored_indexes(): array {
	$tables = Tables::all( new Database( $GLOBALS['wpdb'] ), $GLOBALS['wpdb']->prefix );

	return array_values( array_unique( array_map( fn ( string $table ) => preg_replace( '/^.*fast_site_search_(\d+)_.*$/', '$1', $table ), $tables ) ) );
}

it( 'notices what changed while it was off', function ( bool $is_told ) {
	$changed = a_post( 'Oak cabinet' );
	$deleted = a_post( 'Walnut cabinet' );
	$hidden  = a_post( 'Maple cabinet' );

	if ( $is_told ) {
		turn_off();
		expect( wp_next_scheduled( 'fast_site_search_check' ) )->toBeFalse()
			->and( wp_next_scheduled( 'fast_site_search_work' ) )->toBeFalse();
	}

	take_plugin_away();
	wp_update_post( array( 'ID' => $changed, 'post_title' => 'Fir cabinet' ) );
	wp_delete_post( $deleted, true );
	wp_update_post( array( 'ID' => $hidden, 'post_status' => 'private' ) );
	$new = wp_insert_post( array( 'post_title' => 'Cherry cabinet', 'post_status' => 'publish' ) );
	turn_on();

	// The index is not what the site is, so it has nothing to say yet.
	expect( is_answered( array( 's' => 'oak' ) ) )->toBeFalse()
		->and( found( 'oak' ) )->toBe( array() )
		->and( found( 'fir' ) )->toBe( array( $changed ) );

	hourly_check();
	expect( is_answered( array( 's' => 'oak' ) ) )->toBeTrue()
		->and( found( 'oak' ) )->toBe( array() )
		->and( found( 'fir' ) )->toBe( array( $changed ) )
		->and( found( 'cherry' ) )->toBe( array( $new ) )
		->and( found( 'maple' ) )->toBe( array() )
		->and( found( 'cabinet' ) )->toEqualCanonicalizing( array( $changed, $new ) )
		->and( index()->posts )->toBe( 2 );
} )->with( array(
	'by an administrator'      => true,
	'without WordPress saying' => false,
) );

it( 'removes the index of the time before', function () {
	a_post( 'Oak cabinet' );
	turn_off();
	turn_on();
	hourly_check();
	// A search that began before the new index was ready may still be reading the old one.
	expect( stored_indexes() )->toHaveCount( 2 );

	hourly_check();
	expect( stored_indexes() )->toHaveCount( 1 );
} );

it( 'needs next to nothing of the request in which it is turned on', function () {
	expect( count( own_statements( fn () => turn_on() ) ) )->toBeLessThan( 8 );
} );

it( 'leaves nothing behind when it is deleted', function () {
	a_post( 'Oak cabinet' );
	update_option( 'fast_site_search_tuning', array( 'weights' => array( 'title' => 9 ), 'synonyms' => array() ) );
	update_option( 'fast_site_search_selection', array( 'left_out_types' => array(), 'meta_keys' => array( 'colour' ) ) );
	hourly_check();
	turn_off();
	$hooks = array_keys( $GLOBALS['wp_filter'] );

	defined( 'WP_UNINSTALL_PLUGIN' ) || define( 'WP_UNINSTALL_PLUGIN', 'fast-site-search/fast-site-search.php' );
	require dirname( __DIR__, 2 ) . '/uninstall.php';

	global $wpdb;
	expect( stored_indexes() )->toBe( array() )
		->and( $wpdb->get_col( "SELECT option_name FROM $wpdb->options WHERE option_name LIKE '%fast\\_site\\_search%' OR option_value LIKE '%fast\\_site\\_search%'" ) )->toBe( array() )
		// It must not start to work only to be deleted.
		->and( array_diff( array_keys( $GLOBALS['wp_filter'] ), $hooks ) )->toBe( array() );
} );

it( 'starts from nothing on a site that never had it', function () {
	$id = a_post( 'Oak cabinet' );
	turn_off();
	( new FastSiteSearch\Plugin() )->uninstall();
	turn_on();

	expect( found( 'oak' ) )->toBe( array( $id ) )
		->and( is_answered( array( 's' => 'oak' ) ) )->toBeFalse()
		->and( wp_next_scheduled( 'fast_site_search_check' ) )->toBeLessThanOrEqual( time() );

	hourly_check();
	expect( found( 'oak' ) )->toBe( array( $id ) )
		->and( is_answered( array( 's' => 'oak' ) ) )->toBeTrue();
} );

it( 'makes the index again that another version made, and removes the old one', function ( Closure $spoil ) {
	$id    = a_post( 'Oak cabinet' );
	$state = json_decode( get_option( 'fast_site_search_index' ), true );
	update_option( 'fast_site_search_index', $spoil( $state ) );
	new_request();

	expect( found( 'oak' ) )->toBe( array( $id ) )
		->and( is_answered( array( 's' => 'oak' ) ) )->toBeFalse();

	hourly_check();
	expect( found( 'oak' ) )->toBe( array( $id ) )
		->and( is_answered( array( 's' => 'oak' ) ) )->toBeTrue()
		->and( stored_indexes() )->toHaveCount( 1 );
} )->with( array(
	'another layout'   => array( fn ( array $state ) => wp_json_encode( array_replace_recursive( $state, array( 'live' => array( 'layout' => '1' ) ) ) ) ),
	'a missing part'   => array( fn ( array $state ) => wp_json_encode( array_replace_recursive( $state, array( 'live' => array( 'types' => null ) ) ) ) ),
	'an unknown stage' => array( fn ( array $state ) => wp_json_encode( array_replace_recursive( $state, array( 'live' => array( 'stage' => 'polishing' ) ) ) ) ),
	'broken text'      => array( fn ( array $state ) => '{"live":' ),
	'another type'     => array( fn ( array $state ) => array( 'live' => 5 ) ),
) );

it( 'reads posts and searches by the rules of the same language', function () {
	$relate = a_post( 'Relate' );
	$muller = a_post( 'Müller42' );
	expect( found( 'relational' ) )->toBe( array( $relate ) )
		->and( found( 'mueller42' ) )->toBe( array() );

	// A visitor may read the site in another language than it is written in.
	$german = fn () => array( found( 'relational' ), found( 'mueller42' ) );
	expect( with_filter( 'locale', fn () => 'de_DE', $german ) )->toBe( array( array( $relate ), array() ) );

	// Until there is a new index, searches go by the language of the old one.
	write_in( 'de_DE' );
	expect( $german() )->toBe( array( array( $relate ), array() ) )
		->and( is_answered( array( 's' => 'relational' ) ) )->toBeTrue();

	hourly_check();
	expect( $german() )->toBe( array( array(), array( $muller ) ) );
} );

it( 'finds words after a French article', function () {
	write_in( 'fr_FR' );
	hourly_check();
	$id = a_post( "L'homme et l’eau" );

	expect( found( 'homme' ) )->toBe( array( $id ) )
		->and( found( 'eau' ) )->toBe( array( $id ) )
		->and( found( "l'eau" ) )->toBe( array( $id ) );
} );

it( 'makes a new index when a plugin brings another stemmer', function () {
	$id      = a_post( 'Mice' );
	$stemmer = new class() implements FastSiteSearch\Language\Domain\Stemmer {
		public function name(): string {
			return 'mice';
		}

		public function stem( string $word ): string {
			return $word === 'mice' ? 'mouse' : $word;
		}
	};

	expect( found( 'mouse' ) )->toBe( array() );

	with_filter(
		'fast_site_search_stemmer',
		fn () => $stemmer,
		function () use ( $id ) {
			hourly_check();
			expect( found( 'mouse' ) )->toBe( array( $id ) );
		}
	);
} );
