<?php

it( 'gives every result once over all pages, and counts them right', function () {
	empty_site();
	$ids = array();

	// The same text and date, so nothing about the posts says which comes first.
	for ( $i = 0; $i < 25; $i++ ) {
		$ids[] = a_post( 'Oak cabinet', 'Solid timber.' );
	}

	$seen = array();

	for ( $page = 1; $page <= 5; $page++ ) {
		$query = new WP_Query( array( 's' => 'cabinet', 'fields' => 'ids', 'posts_per_page' => 6, 'paged' => $page ) );
		expect( $query->found_posts )->toBe( 25 )->and( $query->max_num_pages )->toEqual( 5 );
		array_push( $seen, ...$query->posts );
	}

	expect( $seen )->toHaveCount( 25 )->and( $seen )->toEqualCanonicalizing( $ids );
} );
