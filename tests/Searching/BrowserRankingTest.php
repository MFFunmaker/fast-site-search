<?php

/**
 * The settings page ranks results by itself while somebody drags a slider. What the server says to the same weights is in
 * scripts/rankings.json. This checks that the file is right, and scripts/ranking.test.js that the browser says the same.
 */

use IkesFastSiteSearch\Searching\Application\FindContenders;
use IkesFastSiteSearch\Searching\Application\PreviewSearch;
use IkesFastSiteSearch\Searching\Application\SearchPosts;
use IkesFastSiteSearch\Searching\Domain\PostsOfTypes;
use Tests\Fakes\SmallLibrary;

/**
 * Searches on a made-up site, each with all that the browser gets to know, and what the server finds for other weights.
 *
 * @return list<array<string, mixed>>
 */
function judged_searches(): array {
	mt_srand( 5 );
	$words = array( 'oak', 'oaks', 'cabinet', 'cabinets', 'table', 'sofa', 'couch', 'walnut', 'pine', 'wi-fi', 'chair', 'wifi', 'and', 'lamp', 'wi' );
	// The first ones are common and the last ones rare.
	$some  = fn ( int $most ) => implode( ' ', array_map( fn () => $words[ min( mt_rand( 0, 14 ), mt_rand( 0, 14 ) ) ], array_fill( 0, mt_rand( 1, $most ), 0 ) ) );
	$posts = array();

	for ( $id = 1; $id <= 70; $id++ ) {
		$posts[ $id ] = array( 'title' => $some( 4 ), 'content' => $some( 40 ), 'excerpt' => mt_rand( 0, 2 ) ? '' : $some( 8 ), 'taxonomy:category' => $some( 2 ), 'meta:_sku' => mt_rand( 0, 1 ) ? '' : strtoupper( $words[ mt_rand( 0, 14 ) ] ) . '-' . mt_rand( 100, 110 ), 'type' => mt_rand( 0, 3 ) ? 'post' : 'page' );
	}

	$usual   = array( 'title' => 5, 'content' => 1, 'excerpt' => 0, 'taxonomy:category' => 3, 'meta:_sku' => 5 );
	$library = new SmallLibrary( $posts, analysis() );
	$search  = new SearchPosts( analysis(), $library, $library );
	$preview = new PreviewSearch( $search, new FindContenders( $search ), $library );
	$all     = new PostsOfTypes( array( 'post', 'page' ) );
	$engine  = fn ( array $weights ) => engine( $weights, array( 'sofa' => array( 'couch' ), 'couch' => array( 'sofa' ) ), array( 'and' ), array( 'meta:_sku' ) );
	$cases   = array();

	foreach ( array( 'oak', 'sofa', 'oak cabinet', 'walnut table and chair', 'walnot lamp', 'pin', 'wi-fi table', 'lamp-10', 'oak 105' ) as $typed ) {
		$found = $preview( $typed, $engine( $usual ), $engine( $usual ), $all, $all, 8, array_keys( $usual ) );
		$tries = array();

		for ( $i = 0; $i < 14; $i++ ) {
			// Mostly one slider away, and sometimes all of them somewhere else.
			$weights = $i < 10 ? array( array_rand( $usual ) => $i < 3 ? 0 : mt_rand( 0, 10 ) ) + $usual : array_map( fn () => mt_rand( 0, 10 ), $usual );
			$types   = $i % 5 === 4 ? array( 'post' ) : array( 'post', 'page' );

			// Without product numbers nothing has such a number, so the server reads the search in another way, and the page asks it.
			if ( preg_match( '/\d/', $typed ) ) {
				$weights['meta:_sku'] = max( 1, $weights['meta:_sku'] );
			}

			$tries[] = array(
				'weights'  => $weights,
				'left_out' => array_values( array_diff( array( 'post', 'page' ), $types ) ),
				'posts'    => $search( $typed, $engine( $weights ), new PostsOfTypes( $types ) )->best( 0, null ),
			);
		}

		$cases[] = array(
			'search' => $typed,
			'found'  => array(
				'posts'      => array_map( fn ( object $post ) => array( 'id' => $post->id, 'type' => $posts[ $post->id ]['type'], 'evidence' => (object) $post->evidence ), $found->posts ),
				'rarities'   => $found->rarities,
				'needed'     => $found->needed,
				'leading'    => $found->leading,
				'saturation' => $found->saturation,
				'enough'     => $found->enough,
			),
			'tries'  => $tries,
		);
	}

	return $cases;
}

it( 'has told the browser how the server ranks', function () {
	$file  = dirname( __DIR__ ) . '/scripts/rankings.json';
	$cases = json_encode( judged_searches(), JSON_THROW_ON_ERROR );

	if ( getenv( 'WRITE_RANKINGS' ) ) {
		file_put_contents( $file, "$cases\n" );
	}

	// Another computer may calculate a logarithm a little differently.
	expect( json_decode( (string) file_get_contents( $file ), true ) )->toEqualWithDelta( json_decode( $cases, true ), 1e-9 );
} );
