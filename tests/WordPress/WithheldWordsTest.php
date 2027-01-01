<?php

/**
 * Another plugin may keep posts from a visitor by a condition of its own. Then no search may tell a word that only these
 * posts have from one that no post has.
 */

beforeEach( fn () => empty_site() );

it( 'treats a word that is only in posts that are kept from the visitor like one that the site does not have', function ( int $others, string $known, string $unknown, array $more ) {
	foreach ( range( 1, $others ) as $number ) {
		a_post( "Oak table $number" );
	}

	a_post( 'Zebrastrike lamp' );
	$hidden = a_post( 'Merger with Zebrastripe', 'The code is kx4711qz.' );

	with_filter(
		'posts_where',
		fn ( string $sql ) => $sql . " AND {$GLOBALS['wpdb']->posts}.ID NOT IN ($hidden)",
		function () use ( $known, $unknown, $more ) {
			$with    = new WP_Query( array( 's' => "oak $known" ) + $more );
			$without = new WP_Query( array( 's' => "oak $unknown" ) + $more );

			expect( is_answered( array( 's' => "oak $known" ) + $more ) )->toBeTrue()
				->and( $with->found_posts )->toBe( $without->found_posts )
				->and( wp_list_pluck( $with->posts, 'ID' ) )->toEqualCanonicalizing( wp_list_pluck( $without->posts, 'ID' ) );
		}
	);
} )->with( array(
	'a word'                    => array( 40, 'merger', 'quagga' ),
	'its beginning'             => array( 40, 'mer', 'qua' ),
	'a number'                  => array( 40, 'kx4711qz', 'kx9922qz' ),
	'a word like a visible one' => array( 3, 'zebrastripe', 'zebrastrihe' ),
) )->with( array(
	'by relevance' => array( array() ),
	'by date'      => array( array( 'orderby' => 'date' ) ),
) );
