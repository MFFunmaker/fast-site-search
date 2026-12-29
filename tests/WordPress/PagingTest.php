<?php

beforeEach( fn () => empty_site() );

/**
 * @return list<int>
 */
function many_posts( int $count, string $title = 'Oak cabinet' ): array {
	$ids = array();

	for ( $i = 0; $i < $count; $i++ ) {
		// The same text and date, so nothing about the posts says which comes first.
		$ids[] = wp_insert_post( array( 'post_title' => $title, 'post_content' => 'Solid timber.', 'post_status' => 'publish', 'post_date' => '2020-01-01 00:00:00' ) );
	}

	end_request();

	if ( index()->waiting ) {
		background_work();
	}

	return $ids;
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

it( 'gives all results at once, to code that wants to do more with them', function () {
	$ids   = many_posts( 25 );
	$query = new WP_Query( array( 's' => 'cabinte', 'fields' => 'ids', 'posts_per_page' => -1 ) );

	expect( $query->posts )->toBe( array_reverse( $ids ) );
} );

it( 'can start anywhere', function () {
	$ids = array_reverse( many_posts( 25 ) );

	expect( found( 'cabinet', array( 'offset' => 7, 'posts_per_page' => 3 ) ) )->toBe( array_slice( $ids, 7, 3 ) );
} );

it( 'fills the page when a post was deleted a moment ago', function () {
	$ids = array_reverse( many_posts( 25 ) );

	// The index doesn't know yet.
	foreach ( array( 0, 2, 3 ) as $gone ) {
		$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->posts, array( 'ID' => $ids[ $gone ] ) );
	}

	$query = new WP_Query( array( 's' => 'cabinet', 'fields' => 'ids', 'posts_per_page' => 5 ) );
	expect( $query->posts )->toBe( array( $ids[1], $ids[4], $ids[5], $ids[6], $ids[7] ) );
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
