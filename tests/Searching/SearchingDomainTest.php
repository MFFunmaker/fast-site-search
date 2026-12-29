<?php

use FastSiteSearch\Searching\Domain\Clause;
use FastSiteSearch\Searching\Domain\Closeness;
use FastSiteSearch\Searching\Domain\Engine;
use FastSiteSearch\Searching\Domain\KnownTerm;
use FastSiteSearch\Searching\Domain\Requirement;
use FastSiteSearch\Searching\Domain\Spelling;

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
		new KnownTerm( 1, 'walnut', 'walnut', 3 ),
		new KnownTerm( 2, 'walnuts', 'walnut', 9 ),
		new KnownTerm( 3, 'chestnut', 'chestnut', 50 ),
	);

	expect( array_column( ( new Spelling() )->corrections( 'walnutt', $terms, 1 ), 'text' ) )->toBe( array( 'walnuts', 'walnut' ) );
} );

it( 'keeps a term once, as near as it can be', function () {
	$clause = new Clause();
	$term   = new KnownTerm( 7, 'oak', 'oak', 4 );
	$clause->add( $term, Closeness::BEGINNING );
	$clause->add( $term, Closeness::SAME );
	$clause->add( $term, Closeness::MISSPELLED );

	expect( $clause->term_ids_by_weight() )->toEqual( array( '1' => array( 7 ) ) )->and( $clause->posts() )->toBe( 4 );
} );

it( 'weighs a field by its own name first and then by its kind', function ( string $field, float $weight ) {
	$engine = new Engine( array( 'title' => 10, 'meta:_sku' => 8, 'meta:*' => 2, 'taxonomy:colour' => 0, 'taxonomy:*' => 4 ) );

	expect( $engine->weight( $field ) )->toBe( $weight );
} )->with( array(
	array( 'title', 10.0 ),
	array( 'meta:_sku', 8.0 ),
	array( 'meta:other', 2.0 ),
	array( 'taxonomy:category', 4.0 ),
	array( 'taxonomy:colour', 0.0 ),
	array( 'content', 0.0 ),
) );

it( 'leaves out a common word that is too slow for the little it says', function () {
	$clause = function ( int $posts ) {
		$clause = new Clause();
		$clause->add( new KnownTerm( $posts, "word$posts", "word$posts", $posts ), Closeness::SAME );
		return $clause;
	};

	$small = Requirement::of( array( $clause( 900 ), $clause( 10 ) ), 1000 );
	$large = Requirement::of( array( $clause( 90_000 ), $clause( 10 ) ), 100_000 );

	expect( $small->needed )->toHaveCount( 1 )->and( $small->extras )->toHaveCount( 1 )
		->and( $large->needed )->toHaveCount( 1 )->and( $large->extras )->toBe( array() );
} );
