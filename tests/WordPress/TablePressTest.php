<?php

/**
 * A post has only the number of a table of TablePress. These tests need the real TablePress on the test site, and are
 * skipped without it.
 */

beforeEach(
	function () {
		if ( ! class_exists( 'TablePress' ) ) {
			$this->markTestSkipped( 'TablePress is not on this site.' );
		}

		array_map( TablePress::$model_table->delete( ... ), TablePress::$model_table->load_all( false ) );
		empty_site();
	}
);

/**
 * @param list<list<string>> $cells
 * @param list<int>          $rows  Which of them are shown: 1 or 0.
 *
 * @return string The ID of the new table.
 */
function a_table( array $cells, array $rows = array( 1 ) ): string {
	$table = array(
		'name'       => 'Woods',
		'data'       => $cells,
		'visibility' => array( 'rows' => $rows, 'columns' => array_fill( 0, count( $cells[0] ), 1 ) ),
	);

	return TablePress::$model_table->add( $table + TablePress::$model_table->get_table_template() );
}

/**
 * What the page with the results shows. Only there TablePress looks in its tables as well.
 *
 * @param bool $looks_in_tables Whether the site wants TablePress to do so.
 *
 * @return list<int> Post IDs.
 */
function found_on_page( string $search, bool $looks_in_tables = true ): array {
	// TablePress asks for this when it starts.
	apply_filters( 'tablepress_wp_search_integration', $looks_in_tables );
	wp_reset_query();

	return $GLOBALS['wp_the_query']->query( array( 's' => $search, 'fields' => 'ids', 'posts_per_page' => 100 ) );
}

it( 'finds a post by the words that its table shows', function ( Closure $content ) {
	$table = a_table( array( array( 'Wood', 'Price' ), array( 'Walnut', '96' ), array( 'Zebrawood', '120' ) ), array( 1, 1, 0 ) );
	$id    = a_post( 'Prices', $content( $table ) );
	background_work();

	expect( found_on_page( 'walnut' ) )->toBe( array( $id ) )
		->and( found_on_page( '96' ) )->toBe( array( $id ) )
		->and( found_on_page( 'zebrawood' ) )->toBe( array() );
} )->with( array(
	'by its shortcode' => array( fn ( string $table ) => "<p>Oak</p>[table id=$table /]" ),
	'by its block'     => array( fn ( string $table ) => "<!-- wp:tablepress/table {\"id\":\"$table\"} /-->" ),
) );

it( 'leaves it to visitors to fill the cache of TablePress', function () {
	global $wpdb;
	// The index leaves this one out because of its name.
	add_shortcode( 'order_form', fn () => 'Order now' );
	$copies = fn () => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->options WHERE option_name LIKE '\_transient\_tablepress\_%'" );
	$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE '%\_tablepress\_%' AND option_name LIKE '\_transient%'" );
	wp_cache_flush();
	$show = '[table id=' . a_table( array( array( 'Walnut', '[order_form]' ) ) ) . ' /]';
	$ids  = array( a_post( 'Prices', $show ), a_post( 'Woods', $show ) );
	background_work();

	expect( found( 'walnut' ) )->toEqualCanonicalizing( $ids )
		->and( found( 'order' ) )->toBe( array() )
		->and( $copies() )->toBe( 0 )
		->and( do_shortcode( $show ) )->toContain( 'Order now' )
		->and( $copies() )->toBeGreaterThan( 0 );

	remove_shortcode( 'order_form' );
} );

it( 'looks in the tables only when WordPress answers', function () {
	$id = a_post( 'Prices', '<p>Oak</p>[table id=' . a_table( array( array( 'Walnut' ) ) ) . ' /]' );
	a_post( 'Bench', '<p>Oak</p>' );
	background_work();
	$looks = 0;
	$count = function ( mixed $given, int $post_id ) use ( &$looks ): mixed {
		$looks += get_post_type( $post_id ) === 'tablepress_table' ? 1 : 0;
		return $given;
	};

	with_filter(
		'get_post_metadata',
		$count,
		function () use ( $id, &$looks ) {
			expect( found_on_page( 'walnut' ) )->toBe( array( $id ) )->and( $looks )->toBe( 0 );
			expect( by_wordpress( fn () => found_on_page( 'walnut' ) ) )->toBe( array( $id ) )->and( $looks )->toBeGreaterThan( 0 );
			expect( by_wordpress( fn () => found_on_page( 'walnut', false ) ) )->toBe( array() );

			// As long as there is no index.
			delete_option( 'ikes_fast_site_search_index' );
			expect( is_answered( array( 's' => 'walnut' ) ) )->toBeFalse()->and( found_on_page( 'walnut' ) )->toBe( array( $id ) );
		}
	);

	expect( has_filter( 'posts_search', array( TablePress::$controller, 'posts_search_filter' ) ) )->toBeFalse();
} );

it( 'leaves an old TablePress alone, whose tables WP-Cron does not know', function () {
	$asked = $GLOBALS['wp_filters'];
	// Only since version 2 it asks for this when it starts.
	unset( $GLOBALS['wp_filters']['tablepress_exit_early'] );

	try {
		expect( apply_filters( 'tablepress_wp_search_integration', true ) )->toBeTrue()
			->and( apply_filters( 'tablepress_wp_search_integration', false ) )->toBeFalse();
	} finally {
		$GLOBALS['wp_filters'] = $asked;
	}

	expect( apply_filters( 'tablepress_wp_search_integration', true ) )->toBeFalse();
} );

it( 'follows a table through its life', function () {
	$table = a_table( array( array( 'Walnut' ) ) );
	$id    = a_post( 'Prices', "<p>Oak</p>[table id=$table /]" );
	$other = a_post( 'Bench', '[table id=' . a_table( array( array( 'Pine' ) ) ) . ' /]' );
	background_work();
	expect( found( 'walnut' ) )->toBe( array( $id ) );

	$changed         = TablePress::$model_table->load( $table );
	$changed['data'] = array( array( 'Cherry' ) );
	TablePress::$model_table->save( $changed );
	end_request();
	run_events();
	expect( found( 'walnut' ) )->toBe( array() )->and( found( 'cherry' ) )->toBe( array( $id ) );

	TablePress::$model_table->change_table_id( $table, 'woods' );
	end_request();
	run_events();
	expect( found( 'cherry' ) )->toBe( array() )->and( found( 'oak' ) )->toBe( array( $id ) );

	TablePress::$model_table->change_table_id( 'woods', $table );
	end_request();
	run_events();
	expect( found( 'cherry' ) )->toBe( array( $id ) );

	TablePress::$model_table->delete( $table );
	end_request();
	run_events();
	expect( found( 'cherry' ) )->toBe( array() )->and( found( 'pine' ) )->toBe( array( $other ) )->and( index()->waiting )->toBe( 0 );
} );
