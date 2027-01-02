<?php

use IkesFastSiteSearch\Searching\Application\SearchPosts;
use IkesFastSiteSearch\Searching\Domain\Breadth;
use IkesFastSiteSearch\Searching\Domain\Eligibility;
use IkesFastSiteSearch\Searching\Domain\Engine;
use IkesFastSiteSearch\Searching\Domain\Ranking;
use IkesFastSiteSearch\Searching\Domain\Synonyms;
use Tests\Fakes\SmallLibrary;
use Tests\Fakes\SomePosts;

/**
 * An engine with these weights, synonyms and optional words.
 */
function engine( array $weights = array( 'title' => 5, 'content' => 1 ), array $synonyms = array(), array $optional = array(), array $code_fields = array() ): Engine {
	return new Engine( $weights, Synonyms::of( $synonyms, analysis()->tokenizer, analysis()->stemmer ), $optional, $code_fields );
}

function ranking( string $search, array $posts, ?Engine $engine = null, ?Eligibility $eligibility = null, Breadth $breadth = Breadth::BEST_FIRST ): ?Ranking {
	$library = new SmallLibrary( $posts, analysis() );

	return ( new SearchPosts( analysis(), $library, $library ) )( $search, $engine ?? engine(), $eligibility ?? new SomePosts(), $breadth );
}

/**
 * @return list<int> Post IDs, the best first.
 */
function results( string $search, array $posts, ?Engine $engine = null, ?Eligibility $eligibility = null, Breadth $breadth = Breadth::BEST_FIRST ): array {
	return ranking( $search, $posts, $engine, $eligibility, $breadth )?->best( 0, null ) ?? array();
}

/**
 * Posts that have nothing to do with a search, so that its words are rare.
 */
function others( int $count, string $text = 'nothing of interest', int $first = 1000 ): array {
	return array_fill( $first, $count, $text );
}

it( 'finds a post by its words', function ( string $search, bool $is_found ) {
	expect( results( $search, array( 7 => 'The quick brown foxes had Wi-Fi and a 12/70 from 1911.', 8 => 'nothing', 9 => 'here' ) ) )->toBe( $is_found ? array( 7 ) : array() );
} )->with( array(
	'a word'                                  => array( 'brown', true ),
	'another form'                            => array( 'fox', true ),
	'in capitals'                             => array( 'QUICK', true ),
	'a number'                                => array( '1911', true ),
	'another number'                          => array( '1917', false ),
	'the beginning of a word'                 => array( 'bro', true ),
	'one letter is not enough of a beginning' => array( 'b', false ),
	'a misspelled word'                       => array( 'brwon', true ),
	'a short word is not corrected'           => array( 'hed', false ),
	'a hyphenated word in one'                => array( 'wifi', true ),
	'a hyphenated word'                       => array( 'wi-fi', true ),
	'a hyphenated word in two'                => array( 'wi fi', true ),
	'a gauge'                                 => array( '12/70', true ),
	'another gauge'                           => array( '12/76', true ),
	'something else'                          => array( 'elephant', false ),
) );

it( 'tells a search without words from one that finds nothing', function () {
	expect( ranking( '???', array( 1 => 'oak' ) ) )->toBeNull()
		->and( ranking( 'elephant', array( 1 => 'oak' ) )->total() )->toBe( 0 );
} );

it( 'finds an ISBN with and without its hyphens', function ( string $written, string $typed ) {
	expect( results( $typed, array( 1 => array( 'content' => "The book has the number $written." ) ) + others( 20 ) ) )->toBe( array( 1 ) );
} )->with( array( '978-3-16-148410-0', '9783161484100' ) )->with( array( '978-3-16-148410-0', '9783161484100' ) );

it( 'puts the better post first', function ( string $search, array $better, array $worse ) {
	// Also when it has the lower ID, which decides between equals.
	expect( results( $search, array( 1 => $better, 2 => $worse ) + others( 20 ) ) )->toBe( array( 1, 2 ) )
		->and( results( $search, array( 1 => $worse, 2 => $better ) + others( 20 ) ) )->toBe( array( 2, 1 ) );
} )->with( array(
	'the word in the title'                    => array( 'oak', array( 'title' => 'oak', 'content' => 'some wood' ), array( 'title' => 'wood', 'content' => 'some oak' ) ),
	'the word more often'                      => array( 'oak', array( 'content' => 'oak and oak and pine' ), array( 'content' => 'oak and elm and pine' ) ),
	'the word in a shorter text'               => array( 'oak', array( 'content' => 'oak and pine' ), array( 'content' => 'oak and pine and elm and birch and cedar and ash' ) ),
	'both words, not one of them often'        => array( 'oak table', array( 'content' => 'oak table for ten' ), array( 'content' => 'table table table table' ) ),
	'the word itself, not another form'        => array( 'cabinet', array( 'content' => 'cabinet' ), array( 'content' => 'cabinets' ) ),
	'the word itself, not one that starts so'  => array( 'cab', array( 'content' => 'cab' ), array( 'content' => 'cabinet' ) ),
	'the word in the text, not a longer one in the title' => array( 'oak', array( 'title' => 'wood', 'content' => 'oak' ), array( 'title' => 'oakley', 'content' => 'wood' ) ),
	'another form, not a longer word'          => array( 'cabinet', array( 'content' => 'cabinets' ), array( 'content' => 'cabinetry' ) ),
) );

it( 'tells a plain word from a product number', function ( string $search, array $better, array $worse ) {
	$engine = engine( array( 'title' => 5, 'content' => 1, 'meta:_sku' => 5 ), code_fields: array( 'meta:_sku' ) );

	expect( array_slice( results( $search, array( 1 => $better, 2 => $worse ) + others( 20 ), $engine ), 0, 2 ) )->toBe( array( 1, 2 ) )
		->and( array_slice( results( $search, array( 1 => $worse, 2 => $better ) + others( 20 ), $engine ), 0, 2 ) )->toBe( array( 2, 1 ) );
} )->with( array(
	'a word that is a part of one'         => array(
		'sleeping bag',
		array( 'title' => 'Down sleeping bag for cold nights', 'content' => 'Warm.', 'meta:_sku' => 'DWN-201' ),
		array( 'title' => 'Sleeping pad', 'content' => 'Goes under any sleeping bag.', 'meta:_sku' => 'BAG-104' ),
	),
	'a word that a hundred of them have'   => array(
		'bag',
		array( 'title' => 'Duffel', 'content' => 'A waterproof bag for boats, and for everything else that should stay dry on a long trip.', 'meta:_sku' => 'DFL-7' ),
		array( 'title' => 'Pad', 'meta:_sku' => implode( ' ', array_map( fn ( int $i ) => "BAG-104-C$i BAG$i", range( 1, 100 ) ) ) ),
	),
	'a size'                               => array(
		'boots 42',
		array( 'title' => 'Boots in size 42', 'meta:_sku' => 'BTS-900' ),
		array( 'title' => 'Boots', 'meta:_sku' => 'BTS-42' ),
	),
	'a whole one'                          => array(
		'BAG-104',
		array( 'title' => 'Sleeping pad', 'meta:_sku' => 'BAG-104' ),
		array( 'title' => 'Duffel bag', 'content' => 'It holds 104 litres.', 'meta:_sku' => 'DFL-7' ),
	),
	'a whole one without its dash'         => array(
		'bag104',
		array( 'title' => 'Sleeping pad', 'meta:_sku' => 'BAG-104' ),
		array( 'title' => 'Duffel', 'content' => 'Better than the bag104.', 'meta:_sku' => 'DFL-7' ),
	),
	'a whole one with many parts'          => array(
		'BAG-1-RED-XL-UK',
		array( 'title' => 'Sleeping pad', 'meta:_sku' => 'BAG-1-RED-XL-UK' ),
		array( 'title' => 'Duffel', 'content' => 'This red bag in size XL is number 1 in the UK.', 'meta:_sku' => 'DFL-7' ),
	),
	'a whole one in Japanese'              => array(
		'茶12',
		array( 'title' => '湯呑', 'meta:_sku' => '茶12' ),
		array( 'title' => '急須', 'content' => '茶 12', 'meta:_sku' => 'DFL-7' ),
	),
	'a whole one in Arabic digits'         => array(
		'١٢/٧٠',
		array( 'title' => 'Sleeping pad', 'meta:_sku' => '١٢/٧٠' ),
		array( 'title' => 'Duffel', 'content' => '١٢ ٧٠', 'meta:_sku' => 'DFL-7' ),
	),
	'the number in one'                    => array(
		'104',
		array( 'title' => 'Sleeping pad', 'meta:_sku' => 'BAG-104' ),
		array( 'title' => 'Duffel', 'content' => '104 litres', 'meta:_sku' => 'DFL-7' ),
	),
	'one that is not typed to its end yet' => array(
		'bag-10',
		array( 'title' => 'Sleeping pad', 'meta:_sku' => 'BAG-104' ),
		array( 'title' => 'Duffel bag', 'meta:_sku' => 'DFL-7' ),
	),
	'a whole one that has no digits'       => array(
		'woo-hoodie',
		array( 'title' => 'Sweater', 'meta:_sku' => 'woo-hoodie' ),
		array( 'title' => 'Hoodie', 'meta:_sku' => 'woo-hoodie-logo' ),
	),
) );

it( 'puts the rarer of two words first', function () {
	$posts = array( 1 => 'oak', 2 => 'table', 3 => 'table', 4 => 'table' ) + others( 10 );

	expect( results( 'table oak', $posts ) )->toBe( array( 1, 4, 3, 2 ) );
} );

it( 'puts the newer of two equal posts first', function () {
	expect( results( 'oak', array( 1 => 'oak', 3 => 'oak', 2 => 'oak' ) + others( 10 ) ) )->toBe( array( 3, 2, 1 ) );
} );

/**
 * The formula once more, as the paper has it and without any of the shortcuts.
 *
 * @param array<int, array<string, string>> $posts Of single words with spaces between them.
 * @param list<string>                      $words None of which is the beginning of another.
 *
 * @return array<int, float> The score of each post that has any of the words.
 */
function bm25f( array $posts, array $words, array $weights, array $corrections ): array {
	$scores  = array();
	$average = array();

	foreach ( array_keys( $weights ) as $field ) {
		$average[ $field ] = array_sum( array_map( fn ( array $post ) => count( explode( ' ', $post[ $field ] ) ), $posts ) ) / count( $posts );
	}

	foreach ( $words as $word ) {
		$with   = count( array_filter( $posts, fn ( array $post ) => in_array( $word, explode( ' ', implode( ' ', $post ) ), true ) ) );
		$rarity = log( 1 + ( count( $posts ) - $with + 0.5 ) / ( $with + 0.5 ) );

		foreach ( $posts as $post_id => $post ) {
			$sum = 0;

			foreach ( $weights as $field => $weight ) {
				$in_field = explode( ' ', $post[ $field ] );
				$sum     += $weight * count( array_keys( $in_field, $word, true ) ) / ( 1 - $corrections[ $field ] + $corrections[ $field ] * count( $in_field ) / $average[ $field ] );
			}

			if ( $sum > 0 ) {
				$scores[ $post_id ] = ( $scores[ $post_id ] ?? 0 ) + $rarity * $sum / ( 1.2 + $sum );
			}
		}
	}

	return $scores;
}

it( 'ranks as BM25F does', function ( array $words, bool $needs_all ) {
	mt_srand( 20260 );
	$often = array( 'zebra' => 400, 'mango' => 30, 'quilt' => 12, 'ferry' => 9, 'cello' => 3, 'badge' => 1 );
	$bag   = array_merge( ...array_map( fn ( string $word, int $times ) => array_fill( 0, $times, $word ), array_keys( $often ), $often ) );
	$posts = array();

	for ( $post_id = 1; $post_id <= 400; $post_id++ ) {
		foreach ( array( 'title' => 6, 'content' => 60 ) as $field => $most ) {
			$posts[ $post_id ][ $field ] = implode( ' ', array_map( fn () => $bag[ mt_rand( 0, count( $bag ) - 1 ) ], range( 1, mt_rand( 1, $most ) ) ) );
		}
	}

	$expected = bm25f( $posts, $words, array( 'title' => 5, 'content' => 1 ), array( 'title' => 0.5, 'content' => 0.75 ) );

	if ( $needs_all ) {
		$expected = array_filter( $expected, fn ( int $post_id ) => ! array_diff( $words, explode( ' ', implode( ' ', $posts[ $post_id ] ) ) ), ARRAY_FILTER_USE_KEY );
	}

	krsort( $expected );
	arsort( $expected );

	expect( count( $expected ) )->toBeGreaterThan( 20 )
		->and( results( implode( ' ', $words ), $posts ) )->toBe( array_keys( $expected ) );
} )->with( array(
	'one word'                          => array( array( 'ferry' ), true ),
	'two that many posts have'          => array( array( 'quilt', 'ferry' ), true ),
	'two that hardly any post has'      => array( array( 'badge', 'cello' ), false ),
	'three'                             => array( array( 'cello', 'badge', 'ferry' ), false ),
) );

it( 'asks for all words when enough posts have them', function ( int $with_both, int $found ) {
	$posts = array_fill( 1, $with_both, 'oak table' ) + array_fill( 100, 10, 'oak' ) + array_fill( 200, 10, 'table' ) + others( 200 );

	expect( results( 'oak table', $posts ) )->toHaveCount( $found );
} )->with( array(
	'enough'     => array( 30, 30 ),
	'not enough' => array( 29, 49 ),
	'none'       => array( 0, 20 ),
) );

it( 'asks for all words when the order is not by relevance', function ( int $with_both, int $found ) {
	$posts = array_fill( 1, $with_both, 'oak table' ) + array_fill( 100, 10, 'oak' ) + array_fill( 200, 10, 'table' ) + others( 200 );

	expect( results( 'oak table', $posts, breadth: Breadth::OTHER_ORDER ) )->toHaveCount( $found );
} )->with( array(
	'one post has them'  => array( 1, 1 ),
	'no post has them'   => array( 0, 20 ),
) );

it( 'finds all that have any of the words when asked to', function () {
	$posts = array_fill( 1, 40, 'oak table' ) + array_fill( 100, 10, 'oak' ) + array_fill( 200, 10, 'table' ) + others( 200 );

	expect( results( 'oak table', $posts, breadth: Breadth::WIDEST ) )->toHaveCount( 60 );
} );

it( 'does not let a word that is nowhere keep the others from being found', function () {
	expect( results( 'oak qqqqqqq', array( 1 => 'oak', 2 => 'table' ) + others( 5 ) ) )->toBe( array( 1 ) );
} );

it( 'does not need the words on the list, but counts them', function () {
	$posts = array( 1 => 'the oak', 2 => 'some oak', 3 => 'the table' ) + others( 5, 'the end' );

	expect( results( 'the oak', $posts, engine( optional: array( 'the' ) ) ) )->toBe( array( 1, 2 ) );
} );

it( 'needs such a word when there is no other', function () {
	$posts = array( 1 => 'the oak', 2 => 'the table', 3 => 'oak' );

	expect( results( 'the', $posts, engine( optional: array( 'the' ) ) ) )->toEqualCanonicalizing( array( 1, 2 ) );
} );

it( 'needs an ordinary word, however many posts have it', function () {
	$posts = array( 1 => 'walnut table', 2 => 'oak table' ) + others( 20, 'walnut shelf', 100 );

	expect( results( 'walnut table', $posts, breadth: Breadth::OTHER_ORDER ) )->toBe( array( 1 ) );
} );

it( 'takes only the last word as unfinished', function () {
	$library = new SmallLibrary( array( 1 => 'oakley cabinet' ), analysis() );
	( new SearchPosts( analysis(), $library, $library ) )( 'oak cab', engine(), new SomePosts() );

	expect( $library->beginnings )->toBe( array( 'cab' ) );
} );

it( 'corrects a word when the site has it only where nobody looks', function () {
	$posts = array( 1 => 'walnut', 2 => array( 'content' => 'walnot', 'status' => 'draft' ), 3 => array( 'meta:x' => 'walnot' ) );

	expect( results( 'walnot', $posts ) )->toBe( array( 1 ) );
} );

it( 'does not correct a word that the site has', function () {
	expect( results( 'walnot', array( 1 => 'walnut', 2 => 'walnot' ) ) )->toBe( array( 2 ) );
} );

it( 'finds every form of a word that was misspelled, as if it had been typed right', function () {
	$posts = array( 1 => 'jackets', 2 => 'jacket', 3 => 'a jacketed bullet', 4 => 'racket' ) + others( 5 );

	expect( results( 'jaket', $posts ) )->toEqualCanonicalizing( results( 'jacket', $posts ) )
		->and( results( 'jakets', $posts ) )->toEqualCanonicalizing( results( 'jackets', $posts ) )
		->and( ranking( 'jaket', $posts )->corrections() )->toHaveKey( 'jaket' );
} );

it( 'finds synonyms', function ( string $search, array $synonyms, array $found ) {
	$posts = array( 1 => 'a cupboard', 2 => 'a cabinet', 3 => 'wifi' ) + others( 5 );

	expect( results( $search, $posts, engine( synonyms: $synonyms ) ) )->toBe( $found );
} )->with( array(
	'the word itself first'       => array( 'cupboard', array( 'cupboard' => array( 'cabinet' ) ), array( 1, 2 ) ),
	'not the other way round'     => array( 'cabinet', array( 'cupboard' => array( 'cabinet' ) ), array( 2 ) ),
	'for every form of the word'  => array( 'cupboards', array( 'cupboard' => array( 'Cabinets' ) ), array( 2, 1 ) ),
	'of a word that is nowhere'   => array( 'armoire', array( 'armoire' => array( 'cabinet' ) ), array( 2 ) ),
	'with a hyphen'               => array( 'wireless', array( 'wireless' => array( 'Wi-Fi' ) ), array( 3 ) ),
	'of several words: ignored'   => array( 'cabinet', array( 'cabinet' => array( 'cup board' ) ), array( 2 ) ),
) );

it( 'counts a word once that is typed in two forms', function () {
	$posts = array( 1 => 'gun gun gun', 2 => 'gun safe' ) + others( 20 );

	expect( results( 'gun guns safe', $posts ) )->toBe( results( 'gun safe', $posts ) );
} );

it( 'looks for twenty words at most', function () {
	$words = array_map( fn ( int $i ) => "x{$i}y", range( 1, 25 ) );
	$posts = array_combine( range( 1, 25 ), $words );

	$found = results( implode( ' ', $words ), $posts );

	// The last words of so many have hardly any part in the ranking, and bring in no posts of their own.
	expect( $found )->toContain( ...range( 1, 17 ) )->and( array_intersect( $found, range( 21, 25 ) ) )->toBe( array() );
} );

it( 'finds only posts that can be results', function () {
	$posts = array(
		1 => array( 'content' => 'oak', 'type' => 'post' ),
		2 => array( 'content' => 'oak', 'type' => 'page' ),
		3 => array( 'content' => 'oak', 'type' => 'post', 'status' => 'archived' ),
		4 => array( 'content' => 'oak', 'type' => 'post' ),
	);

	expect( results( 'oak', $posts, eligibility: new SomePosts( types: array( 'post' ) ) ) )->toBe( array( 4, 1 ) )
		->and( results( 'oak', $posts, eligibility: new SomePosts( left_out: array( 4 ) ) ) )->toBe( array( 2, 1 ) )
		->and( results( 'oak', $posts, eligibility: new SomePosts( statuses: array( 'publish', 'archived' ) ) ) )->toBe( array( 4, 3, 2, 1 ) );
} );

it( 'counts only posts that can be results when it looks for enough of them', function () {
	$posts = array_fill( 1, 40, array( 'content' => 'oak table', 'type' => 'page' ) ) + array( 50 => 'oak', 51 => 'table' ) + others( 100 );

	expect( results( 'oak table', $posts, eligibility: new SomePosts( types: array( 'post' ) ) ) )->toEqualCanonicalizing( array( 50, 51 ) );
} );

it( 'does not search a field without weight', function () {
	$posts = array( 1 => array( 'title' => 'oak' ), 2 => array( 'content' => 'oak' ) );

	expect( results( 'oak', $posts, engine( array( 'title' => 1 ) ) ) )->toBe( array( 1 ) )
		->and( results( 'oak', $posts, engine( array( 'title' => 0, 'content' => 1 ) ) ) )->toBe( array( 2 ) );
} );

it( 'finds a Japanese word by a single character', function () {
	expect( results( '東', array( 1 => '東京都', 2 => '京都' ) ) )->toBe( array( 1 ) )
		->and( results( '都', array( 1 => '東京都', 2 => '都庁', 3 => 'x' ) ) )->toEqualCanonicalizing( array( 1, 2 ) );
} );
