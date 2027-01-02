<?php

beforeEach( fn () => empty_site() );

/**
 * @return list<int>
 */
function many_posts( int $count, string $title = 'Oak cabinet' ): array {
	$ids = array();

	for ( $i = 0; $i < $count; $i++ ) {
		// The same text and date, so nothing about the posts says which comes first. For the same name WordPress would try one
		// number after the other.
		$ids[] = wp_insert_post( array( 'post_title' => $title, 'post_name' => wp_unique_id( 'post-' ), 'post_content' => 'Solid timber.', 'post_status' => 'publish', 'post_date' => '2020-01-01 00:00:00' ) );
	}

	end_request();

	if ( index()->waiting ) {
		background_work();
	}

	return $ids;
}

/**
 * Posts with a word that is so often in them that the index has it in several blocks.
 *
 * @return list<int>
 */
function a_lot_of_posts( int $count ): array {
	global $wpdb;
	$row = "( 1, 'publish', 'post', '2020-01-01', '2020-01-01', '2020-01-01', '2020-01-01', 'Timber', 'A board of oiled timber for the table in the small workshop, sawn by hand with care from an old tree.', '', '', '', '' )";
	$wpdb->query( "INSERT INTO $wpdb->posts ( post_author, post_status, post_type, post_date, post_date_gmt, post_modified, post_modified_gmt, post_title, post_content, post_excerpt, to_ping, pinged, post_content_filtered ) VALUES " . implode( ',', array_fill( 0, $count, $row ) ) );
	check_everything();

	return array_map( intval( ... ), $wpdb->get_col( "SELECT ID FROM $wpdb->posts WHERE post_title = 'Timber' ORDER BY ID" ) );
}

it( 'gives every result once over all pages, and counts them right', function ( string $fields ) {
	$ids  = many_posts( 25 );
	$seen = array();

	for ( $page = 1; $page <= 6; $page++ ) {
		$query = new WP_Query( array( 's' => 'cabinet', 'fields' => $fields, 'posts_per_page' => 6, 'paged' => $page ) );
		array_push( $seen, ...array_map( fn ( mixed $post ) => $post->ID ?? $post, $query->posts ) );

		// WordPress doesn't count on a page past the end either.
		if ( $page <= 5 ) {
			expect( $query->found_posts )->toBe( 25 )->and( (int) $query->max_num_pages )->toBe( 5 );
		}
	}

	expect( $seen )->toHaveCount( 25 )->and( $seen )->toEqualCanonicalizing( $ids );
} )->with( array( 'ids', '' ) );

it( 'counts all results, also right after a search that had no need to', function () {
	// The first posts are so much better that the others need not even be looked at.
	many_posts( 40, 'Cabinet' );
	many_posts( 560, 'Timber from a sawmill in the hills for shelves, doors, stairs, floors and, last of all, for a cabinet' );

	$search = array( 's' => 'cabinet', 'posts_per_page' => 5 );
	$first  = new WP_Query( $search + array( 'no_found_rows' => true ) );
	$second = new WP_Query( $search );

	expect( $second->found_posts )->toBe( 600 )
		->and( (int) $second->max_num_pages )->toBe( 120 )
		->and( wp_list_pluck( $second->posts, 'ID' ) )->toBe( wp_list_pluck( $first->posts, 'ID' ) );
} );

it( 'gives equally good results once over all pages, also when nobody counts them', function () {
	foreach ( range( 1, 40 ) as $i ) {
		a_post( "Walnut chair $i" );
	}

	// How the parts of a score are added up can differ from one block to the next.
	$ids    = a_lot_of_posts( 620 );
	$search = array( 's' => 'timber of the', 'posts_per_page' => 10, 'fields' => 'ids', 'no_found_rows' => true );
	$seen   = array();

	for ( $page = 1; $page <= 62; $page++ ) {
		array_push( $seen, ...( new WP_Query( $search + array( 'paged' => $page ) ) )->posts );
	}

	expect( $seen )->toBe( array_reverse( $ids ) );
} );

it( 'finds the newer posts when all the oldest with a word are gone', function ( array $query ) {
	$ids = a_lot_of_posts( 620 );
	$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->posts} WHERE ID <= $ids[519]" );
	check_everything();

	expect( found( 'timber', $query ) )->toBe( array_reverse( array_slice( $ids, 520 ) ) );
} )->with( array(
	'by relevance' => array( array() ),
	'by date'      => array( array( 'orderby' => 'date' ) ),
) );

it( 'has the same pages where long statements are thrown away', function ( array $query, string $remark ) {
	global $wpdb;
	$ids = a_lot_of_posts( 3200 );
	// Not in the order of their numbers, and with dates and titles of their own.
	$wpdb->query( "UPDATE $wpdb->posts SET post_date = '2020-01-01' + INTERVAL ( ID * 7919 ) % 3001 HOUR, post_title = CONCAT( post_title, ' ', ( ID * 7907 ) % 997 ) WHERE ID >= $ids[0]" );
	check_everything();

	$pages = function () use ( $query ): array {
		wp_cache_flush();
		$found = array();

		foreach ( array( 1, 2, 9 ) as $page ) {
			$search  = new WP_Query( array( 's' => 'timber', 'posts_per_page' => 10, 'paged' => $page, 'fields' => 'ids' ) + $query );
			$found[] = array( $search->posts, $search->found_posts );
		}

		return $found;
	};

	$usual                  = $pages();
	[ $same, $thrown_away ] = without_long_selects( $pages, $remark );

	expect( $thrown_away )->toBe( array() )->and( $same )->toBe( $usual )->and( $usual[2][0] )->toHaveCount( 10 )->and( $usual[2][1] )->toBeGreaterThan( 2500 );
} )->with( array(
	'by relevance'  => array( array() ),
	'by date'       => array( array( 'orderby' => 'date' ) ),
	'by title'      => array( array( 'orderby' => 'title', 'order' => 'ASC' ) ),
	'since one day' => array( array( 'orderby' => 'title', 'date_query' => array( 'column' => 'post_date', 'after' => '2020-01-20' ) ) ),
) )->with( array( 'on the web' => '/* From somewhere */', 'on the command line' => '' ) );

it( 'gives all results at once, to code that wants to do more with them', function () {
	$ids   = many_posts( 25 );
	$query = new WP_Query( array( 's' => 'cabinte', 'fields' => 'ids', 'posts_per_page' => -1 ) );

	expect( $query->posts )->toBe( array_reverse( $ids ) );
} );

it( 'can start anywhere', function () {
	$ids = array_reverse( many_posts( 25 ) );

	expect( found( 'cabinet', array( 'offset' => 7, 'posts_per_page' => 3 ) ) )->toBe( array_slice( $ids, 7, 3 ) );
} );

it( 'takes any page and any limit, however high', function ( array $query, string $limits, int $count, array $order ) {
	many_posts( 3 );
	$found  = null;
	$search = function () use ( $query, $order, &$found ) {
		$found = found( 'cabinet', $query + $order );
	};

	// When something goes wrong the plugin warns, and WordPress answers.
	expect( warnings_of( fn () => with_filter( 'post_limits', fn ( string $usual ) => $limits !== '' ? $limits : $usual, $search ) ) )->toBe( array() )
		->and( $found )->toHaveCount( $count );
} )->with( array(
	'a page that no site has'    => array( array( 'posts_per_page' => 10, 'paged' => 922337203685477580 ), '', 0 ),
	'as many as PHP can count'   => array( array( 'posts_per_page' => PHP_INT_MAX ), '', 3 ),
	'as many as MySQL can count' => array( array(), 'LIMIT 0, 18446744073709551615', 3 ),
) )->with( array(
	'by relevance' => array( array() ),
	'by date'      => array( array( 'orderby' => 'date' ) ),
) );

it( 'fills the page when a post was deleted a moment ago', function () {
	$ids = array_reverse( many_posts( 25 ) );

	// The index doesn't know yet.
	foreach ( array( 0, 2, 3 ) as $gone ) {
		$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->posts, array( 'ID' => $ids[ $gone ] ) );
	}

	$query = new WP_Query( array( 's' => 'cabinet', 'fields' => 'ids', 'posts_per_page' => 5 ) );
	expect( $query->posts )->toBe( array( $ids[1], $ids[4], $ids[5], $ids[6], $ids[7] ) );
} );

it( 'never goes through all posts of the site to fill a page', function () {
	$ids = array_reverse( many_posts( 25 ) );
	$all = array();

	// The first one to move up is gone as well, and so is the next.
	foreach ( array( 0, 5, 6 ) as $gone ) {
		$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->posts, array( 'ID' => $ids[ $gone ] ) );
	}

	$listen = function ( string $sql ) use ( &$all ): string {
		if ( str_contains( $sql, 'BIT_OR' ) ) {
			$all[] = $sql;
		}

		return $sql;
	};

	expect( with_filter( 'query', $listen, fn () => found( 'cabinet', array( 'posts_per_page' => 5 ) ) ) )->toBe( array( $ids[1], $ids[2], $ids[3], $ids[4], $ids[7] ) )
		->and( $all )->toBe( array() );
} );

it( 'does not show a post that was hidden a moment ago', function ( array $change, array $query ) {
	$ids = many_posts( 3 );
	$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, $change, array( 'ID' => $ids[1] ) );
	clean_post_cache( $ids[1] );

	expect( found( 'cabinet', $query ) )->toEqualCanonicalizing( array( $ids[0], $ids[2] ) );
} )->with( array(
	'made a draft'     => array( array( 'post_status' => 'draft' ) ),
	'given a password' => array( array( 'post_password' => 'secret' ) ),
) )->with( array(
	'by relevance'     => array( array() ),
	'by date'          => array( array( 'orderby' => 'date' ) ),
) );

it( 'does not count when nobody wants to know', function () {
	many_posts( 25 );
	$query = new WP_Query( array( 's' => 'cabinet', 'posts_per_page' => 6, 'no_found_rows' => true ) );

	expect( $query->posts )->toHaveCount( 6 )->and( $query->found_posts )->toBe( 0 );
} );

it( 'counts all posts when another plugin has changed the statement', function ( string $hook, Closure $change ) {
	foreach ( range( 1, 7 ) as $number ) {
		a_post( "Oak $number" );
	}

	with_filter(
		$hook,
		$change,
		function () {
			foreach ( array( '', 'ids' ) as $fields ) {
				foreach ( array( 1, 3 ) as $page ) {
					$query = new WP_Query( array( 's' => 'oak', 'posts_per_page' => 3, 'paged' => $page, 'fields' => $fields ) );

					expect( array( count( $query->posts ), $query->found_posts, $query->max_num_pages ) )->toBe( array( $page === 1 ? 3 : 1, 7, 3 ) );
				}
			}
		}
	);
} )->with( array(
	'only different posts' => array( 'posts_distinct', fn () => 'DISTINCT' ),
	'a remark'             => array( 'posts_request', fn ( string $sql ) => "$sql /* mine */" ),
) );

it( 'counts anew what WordPress has kept', function () {
	$posts = array_map( fn ( int $number ) => a_post( "Oak $number" ), range( 1, 7 ) );
	$count = function (): array {
		$query = new WP_Query( array( 's' => 'oak', 'posts_per_page' => 3, 'fields' => 'ids' ) );

		return array( $query->posts, $query->found_posts );
	};

	with_filter(
		'posts_distinct',
		fn () => 'DISTINCT',
		function () use ( $count, $posts ) {
			[ $page, $total ] = $count();
			expect( $total )->toBe( 7 );

			// No post changes, but what the owner leaves out.
			$other = array_values( array_diff( $posts, $page ) )[0];
			update_option( 'ikes_fast_site_search_tuning', array( 'rules' => array( "below:$other" ) ) );

			expect( $count() )->toBe( array( $page, 6 ) );
		}
	);
} );
