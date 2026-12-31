<?php

use IkesFastSiteSearch\Searching\Domain\Clause;
use IkesFastSiteSearch\Searching\Domain\Closeness;
use IkesFastSiteSearch\Searching\Domain\Engine;
use IkesFastSiteSearch\Searching\Domain\KnownTerm;
use IkesFastSiteSearch\Searching\Domain\Occurrence;
use IkesFastSiteSearch\Searching\Domain\Ranking;
use IkesFastSiteSearch\Searching\Domain\Reading;
use IkesFastSiteSearch\Searching\Domain\Requirement;
use IkesFastSiteSearch\Searching\Domain\Spelling;
use IkesFastSiteSearch\Searching\Domain\Synonyms;

/**
 * @param array<string, array{int, Closeness}> $terms Posts and closeness by term.
 */
function clause( array $terms, float $share = 1 ): Clause {
	$reading = Reading::empty();

	foreach ( $terms as $text => [ $posts, $closeness ] ) {
		$reading = $reading->with( new KnownTerm( $text, $text, $posts ), $closeness );
	}

	return new Clause( (string) array_key_first( $terms ), array( $reading ), $share );
}

it( 'counts how many edits two words are apart', function ( string $from, string $to, int $edits ) {
	expect( ( new Spelling() )->distance( $from, $to ) )->toBe( $edits )
		->and( ( new Spelling() )->distance( $to, $from ) )->toBe( $edits );
} )->with( array(
	'the same'         => array( 'walnut', 'walnut', 0 ),
	'a missing letter' => array( 'walnt', 'walnut', 1 ),
	'a wrong letter'   => array( 'walmut', 'walnut', 1 ),
	'swapped letters'  => array( 'wlanut', 'walnut', 1 ),
	'two mistakes'     => array( 'wlanutt', 'walnut', 2 ),
	'accented letters' => array( 'žluťoučký', 'žlutoučký', 1 ),
	'nothing'          => array( '', 'oak', 3 ),
) );

it( 'expects more mistakes in a longer word, and none in a number', function ( string $term, int $edits ) {
	expect( ( new Spelling() )->most_edits( $term ) )->toBe( $edits );
} )->with( array(
	array( 'oak', 0 ),
	array( 'colt', 1 ),
	array( 'cabinet', 1 ),
	array( 'cabinets', 2 ),
	array( '19171917', 0 ),
	array( 'ab1234cd', 0 ),
) );

it( 'gives the most used of the nearest words', function () {
	$terms = array(
		new KnownTerm( 'walnutty', 'walnutti', 500 ),
		new KnownTerm( 'walnut', 'walnut', 3 ),
		new KnownTerm( 'walnuts', 'walnut', 9 ),
		new KnownTerm( 'chestnut', 'chestnut', 50 ),
		new KnownTerm( 'walnutt', 'walnutt', 1 ),
	);

	// "walnutt" itself is no correction, and "walnutty" is as near as the others.
	expect( array_column( ( new Spelling() )->corrections( 'walnutt', $terms ), 'text' ) )->toBe( array( 'walnutty', 'walnuts', 'walnut' ) )
		->and( ( new Spelling() )->corrections( 'elephant', $terms ) )->toBe( array() );
} );

it( 'prefers one mistake to two, however common the word', function () {
	$terms = array( new KnownTerm( 'cabinets', 'cabinet', 900 ), new KnownTerm( 'cabinetsy', 'x', 1 ) );

	expect( array_column( ( new Spelling() )->corrections( 'cabinetsyx', $terms ), 'text' ) )->toBe( array( 'cabinetsy' ) );
} );

it( 'passes over no word that is near enough', function ( array $letters ) {
	mt_srand( 5 );
	$word     = fn () => implode( '', array_map( fn () => $letters[ mt_rand( 0, count( $letters ) - 1 ) ], range( 1, mt_rand( 7, 10 ) ) ) );
	$terms    = array_map( fn ( int $posts ) => new KnownTerm( $word(), 'x', $posts ), range( 1, 400 ) );
	$spelling = new Spelling();
	$found    = 0;

	for ( $i = 0; $i < 60; $i++ ) {
		$typed = $word();
		$near  = array();

		// The most used ones first.
		foreach ( array_reverse( $terms ) as $term ) {
			$near[ $spelling->distance( $typed, $term->text ) ][] = $term->text;
		}

		$nearest = $near[1] ?? ( $spelling->most_edits( $typed ) > 1 ? $near[2] ?? array() : array() );
		$found  += $nearest ? 1 : 0;
		expect( array_column( $spelling->corrections( $typed, $terms ), 'text' ) )->toBe( array_slice( $nearest, 0, 3 ) );
	}

	expect( $found )->toBeGreaterThan( 20 );
} )->with( array(
	'plain letters'         => array( array( 'a', 'b', 'c' ) ),
	'some with accents'     => array( array( 'a', 'b', 'é' ) ),
	'letters of more bytes' => array( array( 'ж', '本', 'a' ) ),
) );

it( 'keeps a term once, as near as it can be, without mutating prior readings', function () {
	$term    = new KnownTerm( 'oak', 'oak', 4 );
	$first   = Reading::empty()->with( $term, Closeness::BEGINNING );
	$reading = $first
		->with( $term, Closeness::SAME )
		->with( $term, Closeness::MISSPELLED );

	expect( $first->weights() )->toBe( array( 'oak' => Closeness::BEGINNING->weight() ) )
		->and( $reading->weights() )->toBe( array( 'oak' => 1.0 ) );
} );

it( 'takes how common a word is from the terms that surely mean it', function () {
	$certain = clause( array( 'cab' => array( 5, Closeness::SAME ), 'cabs' => array( 3, Closeness::OTHER_FORM ), 'cable' => array( 700, Closeness::BEGINNING ) ) );
	$guessed = clause( array( 'cable' => array( 700, Closeness::BEGINNING ), 'cabin' => array( 20, Closeness::BEGINNING ) ) );

	expect( $certain->most_posts() )->toBe( 8 )->and( $guessed->most_posts() )->toBe( 720 );
} );

it( 'values a rare word more than a common one, and never less than nothing', function () {
	$rarity = fn ( int $posts, float $share = 1 ) => clause( array( 'x' => array( $posts, Closeness::SAME ) ), $share )->rarity( 100 );

	expect( $rarity( 2 ) )->toEqualWithDelta( log( 1 + 98.5 / 2.5 ), 1e-12 )
		->and( $rarity( 2, 0.5 ) )->toEqualWithDelta( $rarity( 2 ) / 2, 1e-12 )
		->and( $rarity( 40 ) )->toBeLessThan( $rarity( 2 ) )
		->and( $rarity( 100 ) )->toBeGreaterThan( 0 )
		// Several terms may be in the same posts, so they can add up to more posts than there are.
		->and( $rarity( 170 ) )->toBe( $rarity( 100 ) );
} );

it( 'weighs a field by its own name first and then by its kind', function ( string $field, float $weight ) {
	$engine = new Engine( array( 'title' => 10, 'meta:_sku' => 8, 'meta:*' => 2, 'taxonomy:colour' => 0, 'taxonomy:*' => 4 ), Synonyms::none() );

	// In a field of average length the correction changes nothing.
	expect( $engine->value( new Occurrence( 'post', 'publish', $field, 1, 5, 5 ) ) )->toBe( $weight );
} )->with( array(
	array( 'title', 10.0 ),
	array( 'meta:_sku', 8.0 ),
	array( 'meta:other', 2.0 ),
	array( 'taxonomy:category', 4.0 ),
	array( 'taxonomy:colour', 0.0 ),
	array( 'content', 0.0 ),
) );

it( 'has a weight for the fields that nobody thought of', function () {
	$engine = new Engine( array( 'meta:*' => 0, '*' => 3 ), Synonyms::none() );
	$value  = fn ( string $field ) => $engine->value( new Occurrence( 'post', 'publish', $field, 1, 5, 5 ) );

	expect( array( $value( 'ingredients' ), $value( 'taxonomy:mood' ), $value( 'meta:price' ) ) )->toBe( array( 3.0, 3.0, 0.0 ) );
} );

it( 'does not accept weights that make no sense', function ( float $weight ) {
	new Engine( array( 'title' => $weight ), Synonyms::none() );
} )->with( array( -1.0, INF, NAN ) )->throws( InvalidArgumentException::class );

it( 'can search only some fields', function () {
	$engine = ( new Engine( array( 'title' => 10, 'content' => 1 ), Synonyms::none(), array( 'the' ) ) )->only( array( 'content' ) );

	expect( $engine->value( new Occurrence( 'post', 'publish', 'title', 1, 5, 5 ) ) )->toBe( 0.0 )
		->and( $engine->value( new Occurrence( 'post', 'publish', 'content', 1, 5, 5 ) ) )->toBe( 1.0 )
		->and( $engine->is_optional( 'the' ) )->toBeTrue();
} );

it( 'leaves out a common word that is too slow for the little it says', function () {
	$with  = fn ( string $word, int $posts ) => clause( array( $word => array( $posts, Closeness::SAME ) ) );
	$small = Requirement::of( array( $with( 'the', 900 ), $with( 'oak', 10 ) ), engine( optional: array( 'the' ) ) );
	$large = Requirement::of( array( $with( 'the', 150_000 ), $with( 'oak', 10 ) ), engine( optional: array( 'the' ) ) );

	expect( $small->needed )->toHaveCount( 1 )->and( $small->extras )->toHaveCount( 1 )
		->and( $large->needed )->toHaveCount( 1 )->and( $large->extras )->toBe( array() );
} );

it( 'gives the same order for a page as for everything', function ( int $posts, int $skipped, ?int $count ) {
	mt_srand( 7 );
	$scores = array();

	foreach ( range( 1, $posts ) as $post_id ) {
		// Many posts have equal scores.
		$scores[ $post_id ] = mt_rand( 1, 40 ) / 10;
	}

	$post_ids = array_keys( $scores );
	usort( $post_ids, fn ( int $a, int $b ) => array( $scores[ $b ], $b ) <=> array( $scores[ $a ], $a ) );
	$keys = array_keys( $scores );
	shuffle( $keys );
	$ranking = new Ranking( array_replace( array_flip( $keys ), $scores ) );

	expect( $ranking->best( $skipped, $count ) )->toBe( array_slice( $post_ids, $skipped, $count ) )
		->and( $ranking->total() )->toBe( $posts );
} )->with( array(
	'the first page'         => array( 5000, 0, 10 ),
	'a later page'           => array( 5000, 990, 10 ),
	'the last page'          => array( 5000, 4995, 10 ),
	'past the end'           => array( 5000, 6000, 10 ),
	'everything'             => array( 5000, 0, null ),
	'fewer posts than asked' => array( 3, 0, 10 ),
	'zero requested'         => array( 5000, 0, 0 ),
	'near integer max'       => array( 10, PHP_INT_MAX - 2, 10 ),
) );

it( 'gives the posts after one and before another, from both ends', function ( ?int $after, ?int $before ) {
	mt_srand( 7 );
	$scores = array();

	foreach ( range( 1, 2000 ) as $post_id ) {
		$scores[ $post_id ] = (float) mt_rand( 1, 40 );
	}

	$ranking  = new Ranking( $scores );
	$all      = $ranking->best( 0, null );
	$first    = $after === null ? 0 : $after + 1;
	$expected = array_slice( $all, $first, max( 0, ( $before ?? 2000 ) - $first ) );
	$between  = $ranking->between( $all[ $after ?? -1 ] ?? null, $all[ $before ?? -1 ] ?? null );

	expect( $between->total() )->toBe( count( $expected ) )
		->and( $between->best( 0, 10 ) )->toBe( array_slice( $expected, 0, 10 ) )
		->and( $between->last( 0, 10 ) )->toBe( array_slice( array_reverse( $expected ), 0, 10 ) )
		->and( $between->last( 5, null ) )->toBe( array_slice( array_reverse( $expected ), 5 ) );
} )->with( array(
	'all of them'                => array( null, null ),
	'after the first'            => array( 0, null ),
	'after one in the middle'    => array( 990, null ),
	'after the last'             => array( 1999, null ),
	'before one in the middle'   => array( null, 990 ),
	'before the first'           => array( null, 0 ),
	'between two'                => array( 100, 1500 ),
	'after one that comes later' => array( 1500, 100 ),
) );

it( 'has no posts after or before one that is not found', function () {
	$ranking = new Ranking( array( 1 => 3.0, 2 => 2.0, 3 => 1.0 ) );

	expect( $ranking->between( 4, null )->best( 0, null ) )->toBe( array() )
		->and( $ranking->between( null, 4 )->best( 0, null ) )->toBe( array() )
		->and( $ranking->between( 1, 4 )->best( 0, null ) )->toBe( array() );
} );

it( 'does not look up :* for unprefixed fields and guards zero average length', function () {
	$engine = new Engine( array( ':*' => 9.0, '*' => 1.0 ), Synonyms::none() );

	expect( $engine->weight( 'title' ) )->toBe( 1.0 )
		->and( Engine::amount( new Occurrence( 'post', 'publish', 'title', 2, 4, 0.0 ) ) )->toBeGreaterThan( 0.0 );
} );
