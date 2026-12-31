<?php

use IkesFastSiteSearch\Indexing\Application\Contracts\Field;
use IkesFastSiteSearch\Indexing\Domain\Corpus;
use IkesFastSiteSearch\Indexing\Domain\Deletions;
use IkesFastSiteSearch\Indexing\Domain\Document;
use IkesFastSiteSearch\Indexing\Domain\Entry;
use IkesFastSiteSearch\Indexing\Domain\Generation;
use IkesFastSiteSearch\Indexing\Domain\IndexState;
use IkesFastSiteSearch\Indexing\Domain\Stage;
use IkesFastSiteSearch\Indexing\Infrastructure\Posting;
use IkesFastSiteSearch\Language\Domain\Typos;
use IkesFastSiteSearch\Searching\Domain\Spelling;

function entry( array $fields, string $status = 'publish', string $modified = '2020-01-01 00:00:00' ): Entry {
	return Entry::of( new Document( 7, 'post', $status, $modified, $fields ), analysis()->tokenizer );
}

it( 'counts each term per field and leaves empty fields out', function () {
	$entry = entry( array( 'title' => 'Oak and oak 1911', 'content' => ' - ' ) );

	expect( array_keys( $entry->fields ) )->toBe( array( 'title' ) )
		->and( $entry->fields['title']->counts )->toBe( array( 'oak' => 2, 'and' => 1, 1911 => 1 ) )
		->and( $entry->fields['title']->length )->toBe( 4 );
} );

it( 'sees whether anything has changed that the index keeps', function ( Entry $other, bool $is_same ) {
	expect( $other->fingerprint === entry( array( 'title' => 'Oak table' ) )->fingerprint )->toBe( $is_same );
} )->with( array(
	'nothing'                       => fn () => array( entry( array( 'title' => 'oak  TABLE!' ) ), true ),
	'only the date'                 => fn () => array( entry( array( 'title' => 'Oak table' ), modified: '2021-01-01 00:00:00' ), true ),
	'a word'                        => fn () => array( entry( array( 'title' => 'Oak tables' ) ), false ),
	'how often a word is there'     => fn () => array( entry( array( 'title' => 'Oak oak table' ) ), false ),
	'the field that the word is in' => fn () => array( entry( array( 'content' => 'Oak table' ) ), false ),
	'the status'                    => fn () => array( entry( array( 'title' => 'Oak table' ), 'archived' ), false ),
) );

it( 'keeps all of a posting in 32 bits', function ( int $kind, int $field, int $frequency, int $length ) {
	$code    = Posting::code( $kind, $field, $frequency, $length );
	$posting = Posting::from( $code );

	expect( $code )->toBeGreaterThanOrEqual( 0 )->toBeLessThanOrEqual( 0xFFFFFFFF )
		->and( $posting->kind )->toBe( $kind )
		->and( $posting->field )->toBe( $field )
		->and( $posting->frequency )->toBe( min( 255, $frequency ) )
		// Within half a step of five percent.
		->and( abs( ( $posting->length + 1 ) / ( $length + 1 ) - 1 ) )->toBeLessThan( 0.025 );
} )->with( array(
	'the least'  => array( 0, 0, 1, 1 ),
	'the most'   => array( Posting::MOST_KINDS, Posting::MOST_FIELDS, 255, 100_000 ),
	'an article' => array( 1, 2, 3, 742 ),
	'very often' => array( 1, 2, 5000, 90_000 ),
) );

it( 'files two words together that are spelled alike', function () {
	mt_srand( 11 );
	$letters  = str_split( 'abcdefgh' );
	$random   = fn () => $letters[ mt_rand( 0, 7 ) ];
	$spelling = new Spelling();
	$compared = 0;

	for ( $i = 0; $i < 5000; $i++ ) {
		$meant = implode( '', array_map( $random, range( 1, mt_rand( 3, 14 ) ) ) );
		$typed = $meant;

		foreach ( range( 1, mt_rand( 1, 2 ) ) as $ignored ) {
			$at    = mt_rand( 0, strlen( $typed ) - 1 );
			$typed = match ( mt_rand( 1, 4 ) ) {
				1 => substr_replace( $typed, '', $at, 1 ),
				2 => substr_replace( $typed, $random(), $at, 0 ),
				3 => substr_replace( $typed, $random(), $at, 1 ),
				4 => substr_replace( $typed, strrev( substr( $typed, $at, 2 ) ), $at, 2 ),
			};
		}

		$edits = $spelling->most_edits( $typed );

		if ( $edits && $spelling->distance( $typed, $meant ) <= $edits ) {
			++$compared;
			expect( array_intersect( Deletions::of( $typed, $edits ), Deletions::of( $meant, Deletions::edits_for( $meant ) ) ) )->not->toBeEmpty( "$typed for $meant" );
		}
	}

	expect( $compared )->toBeGreaterThan( 2000 );
} );

it( 'does not file numbers and very short words', function ( string $term ) {
	expect( Deletions::edits_for( $term ) )->toBe( 0 );
} )->with( array( '1911', 'ab1234', 'of' ) );

it( 'does not mind in which order a corpus is described', function () {
	expect( new Corpus( array( 'post', 'page' ), array( 'publish' ), array( 'b', 'a', 'a' ), array() ) )
		->toEqual( new Corpus( array( 'page', 'post' ), array( 'publish' ), array( 'a', 'b' ), array() ) );
} );

it( 'sees what an index has to be made again for', function () {
	expect( blueprint()->equals( blueprint() ) )->toBeTrue()
		->and( blueprint()->equals( blueprint( 'other words' ) ) )->toBeFalse()
		->and( blueprint()->equals( blueprint( types: array( 'post', 'page' ) ) ) )->toBeFalse();

	$corpus = fn ( string ...$influences ) => new Corpus( array( 'post' ), array( 'publish' ), array(), array(), $influences );

	expect( $corpus( 'reviews:1', 'barcodes:1' )->equals( $corpus( 'barcodes:1', 'reviews:1' ) ) )->toBeTrue()
		->and( $corpus( 'barcodes:1' )->equals( $corpus( 'barcodes:2' ) ) )->toBeFalse()
		->and( $corpus( 'barcodes:1' )->equals( $corpus() ) )->toBeFalse();
} );

it( 'publishes only an index that has everything', function ( Stage $stage, int $waiting, int $failed, bool $is_good ) {
	$state = new IndexState( null, new Generation( 1, blueprint(), $stage ) );

	expect( $state->publish( 100, $waiting, $failed ) )->toBe( $is_good )
		->and( $state->searchable() !== null )->toBe( $is_good );
} )->with( array(
	'ready'                      => array( Stage::CATCHING_UP, 0, 0, true ),
	'one failed'                 => array( Stage::CATCHING_UP, 0, 1, true ),
	'two failed'                 => array( Stage::CATCHING_UP, 0, 2, false ),
	'one is waiting'             => array( Stage::CATCHING_UP, 1, 0, false ),
	'not sorted yet'             => array( Stage::SORTING, 0, 0, false ),
	'not read yet'               => array( Stage::READING, 0, 0, false ),
) );

it( 'never gives two indexes the same number', function () {
	$state = new IndexState( new Generation( 4, blueprint(), Stage::COMPLETE ) );

	expect( $state->start_build( blueprint() )->number )->toBe( 5 )
		->and( $state->start_build( blueprint() )->number )->toBe( 6 );
} );

it( 'has no index to complete by hand', function () {
	( new IndexState( null, new Generation( 1, blueprint() ) ) )->reach( Stage::COMPLETE );
} )->throws( LogicException::class );

it( 'advances stages only in order', function ( Stage $from, Stage $to ) {
	( new IndexState( null, new Generation( 1, blueprint(), $from ) ) )->reach( $to );
} )->with( array(
	'skipping sorting' => array( Stage::READING, Stage::CATCHING_UP ),
	'repeating reading' => array( Stage::READING, Stage::READING ),
	'going back'       => array( Stage::CATCHING_UP, Stage::SORTING ),
) )->throws( LogicException::class );

it( 'clears missed changes when the live index is lost', function () {
	$live  = new Generation( 1, blueprint(), Stage::COMPLETE );
	$state = new IndexState( $live, null, true );
	$state->lose( $live );

	expect( $state->live() )->toBeNull()
		->and( $state->has_missed_changes() )->toBeFalse();
} );

it( 'agrees on when failures hold up a new index', function ( int $posts, int $waiting, int $failed, bool $is_held_up ) {
	$state = new IndexState( null, new Generation( 1, blueprint(), Stage::CATCHING_UP ) );

	expect( $state->is_held_up( $posts, $waiting, $failed ) )->toBe( $is_held_up );
} )->with( array(
	'within 1%'     => array( 199, 0, 1, false ),
	'above 1%'      => array( 98, 0, 2, true ),
	'still waiting' => array( 98, 1, 2, false ),
	'no failures'   => array( 0, 0, 0, false ),
) );

it( 'rejects non-positive generation numbers', function ( int $number ) {
	new Generation( $number, blueprint() );
} )->with( array( 0, -1 ) )->throws( InvalidArgumentException::class );

it( 'rejects out-of-range posting codes', function ( int $kind, int $field ) {
	Posting::code( $kind, $field, 1, 1 );
} )->with( array(
	'kind too high'  => array( Posting::MOST_KINDS + 1, 0 ),
	'field too high' => array( 0, Posting::MOST_FIELDS + 1 ),
	'negative kind'  => array( -1, 0 ),
) )->throws( InvalidArgumentException::class );

it( 'formats and parses published field names', function () {
	expect( Field::meta( '_sku' ) )->toBe( Field::SKU )
		->and( Field::is_meta( Field::SKU ) )->toBeTrue()
		->and( Field::is_taxonomy( Field::taxonomy( 'category' ) ) )->toBeTrue()
		->and( Field::key( Field::taxonomy( 'category' ) ) )->toBe( 'category' )
		->and( Field::key( Field::TITLE ) )->toBe( '' );
} );

it( 'keeps indexed and search typo edit budgets derived from one shared policy', function () {
	expect( Typos::indexed_for( 'oak' ) )->toBe( 1 )
		->and( Typos::allowed_for( 'oak' ) )->toBe( 0 )
		->and( Typos::indexed_for( 'walnut' ) )->toBe( 2 )
		->and( Typos::allowed_for( 'walnut' ) )->toBe( 1 )
		->and( Typos::allowed_for( 'cabinets' ) )->toBe( 2 )
		->and( Typos::indexed_for( '1911' ) )->toBe( 0 );
} );
