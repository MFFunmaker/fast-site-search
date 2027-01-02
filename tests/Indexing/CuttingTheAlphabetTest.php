<?php

/**
 * A new index is sorted in slices of the alphabet, and the first posts decide where it is cut. They may be nothing like the rest.
 */

use IkesFastSiteSearch\Indexing\Domain\Blueprint;
use IkesFastSiteSearch\Indexing\Domain\Corpus;
use IkesFastSiteSearch\Indexing\Domain\Document;
use IkesFastSiteSearch\Indexing\Domain\Entry;
use IkesFastSiteSearch\Indexing\Infrastructure\IndexTransaction;
use IkesFastSiteSearch\Indexing\Infrastructure\Tables;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbDraft;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbIndex;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbIndexReader;
use IkesFastSiteSearch\Language\Domain\EnglishStemmer;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use IkesFastSiteSearch\Shared\Infrastructure\Lock;
use Tests\Fakes\SqliteWpdb;

/**
 * @return array{Database, Tables, Tables, IndexTransaction} With the tables of two indexes.
 */
function two_indexes(): array {
	$db = new Database( new SqliteWpdb() );
	$db->run( "CREATE TABLE wp_options (option_name VARCHAR(191) PRIMARY KEY, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes')" );
	$lock = new Lock( $db, 'wp_options', 'ikes_fast_site_search_lock' );
	$lock->acquire();
	$tables = array( new Tables( $db, 'wp_', 1 ), new Tables( $db, 'wp_', 2 ) );
	array_walk( $tables, fn ( Tables $of_one ) => $of_one->create() );

	return array( $db, ...$tables, new IndexTransaction( $db, $lock ) );
}

/**
 * @param string $letters Each word begins with the first one.
 */
function words_of( string $letters, int $many ): string {
	$letter  = fn (): string => $letters[ mt_rand( 1, strlen( $letters ) - 1 ) ];
	$endings = array( '', 's', 'ing', 'ed' );

	return implode( ' ', array_map( fn () => "$letters[0]{$letter()}o{$letter()}e{$letter()}" . $endings[ mt_rand( 0, 3 ) ], range( 1, $many ) ) );
}

it( 'is cut again when the first posts were nothing like the others, and the index is the same', function ( int $slice, array $alphabets ) {
	[ $db, $drafted, $changed, $transaction ] = two_indexes();
	$draft                                    = fn () => new WpdbDraft( $db, $drafted, $transaction, new EnglishStemmer(), $slice );
	$index                                    = new WpdbIndex( $db, $changed, $transaction, new EnglishStemmer() );
	$id                                       = 0;
	mt_srand( 7 );

	foreach ( $alphabets as $letters ) {
		$entries = array();

		for ( $i = 0; $i < 50; $i++ ) {
			$words     = words_of( $letters, 40 );
			$entries[] = Entry::of( new Document( ++$id, 'post', 'publish', '2025-01-01 00:00:00', array( 'title' => "zebra $words", 'content' => "$words oak oak" ) ), analysis()->tokenizer );
		}

		$at_once = $draft();
		array_walk( $entries, fn ( Entry $entry ) => $at_once->add( $entry ) );
		$at_once->save( 50 * count( $alphabets ) );
		$index->apply( array_fill_keys( array_column( $entries, 'post_id' ), 1 ), $entries );
	}

	$largest = fn () => (int) $db->value( 'SELECT MAX( bytes ) FROM ( SELECT SUM( bytes ) AS bytes FROM %i WHERE slice < 10000000 GROUP BY slice ) s', array( $drafted->drafts ) );
	$before  = $largest();
	$after   = null;
	$steps   = 0;

	// Each step could be the last one of a process.
	do {
		$goes_on = $draft()->sort_next();

		if ( $db->value( 'SELECT content FROM %i WHERE slice = 20000001', array( $drafted->drafts ) ) === null ) {
			++$steps;
		} else {
			$after ??= $largest();
		}
	} while ( $goes_on );

	$contents = function ( Tables $tables ) use ( $db ): array {
		$reader = new WpdbIndexReader( $db, $tables, new Blueprint( Tables::LAYOUT, 'en_US', 'test', new Corpus( array( 'post' ), array( 'publish' ), array(), array() ) ) );

		return array_map( fn ( $term ) => array( $term->text, $term->stem, $term->posts, occurrences_in( $reader->occurrences( array( $term->text ) ) ), count( $reader->terms_near( $term->text, 1 ) ) ), $reader->terms_starting_with( '', 10_000 ) );
	};

	expect( $before )->toBeGreaterThan( 3 * $slice )
		->and( $steps )->toBeGreaterThan( 0 )
		->and( $after )->toBeLessThan( 2.5 * $slice )
		->and( $contents( $drafted ) )->toEqual( $contents( $changed ) );
} )->with( array(
	'another alphabet'  => array( 30_000, array( 'abcd', 'zbcd', 'zfgh', 'zklm', 'znpr' ) ),
	'the same one'      => array( 30_000, array( 'nbcd', 'mbcd', 'mfgh', 'mklm', 'mnpr', 'mstv' ) ),
	'very small slices' => array( 5_000, array( 'abcd', 'zbcd', 'zfgh', 'zklm' ) ),
) );

it( 'takes little memory to sort, whatever the first posts were like', function () {
	[ $db, $drafted, , $transaction ] = two_indexes();
	$draft                            = new WpdbDraft( $db, $drafted, $transaction, new EnglishStemmer() );
	mt_srand( 7 );

	foreach ( array( 'abcdfghklmnpqrst', 'zbcdfghklmnpqrst', 'zbcdfghklmnpqrst', 'zbcdfghklmnpqrst' ) as $time => $letters ) {
		for ( $i = 1; $i <= 250; $i++ ) {
			$draft->add( Entry::of( new Document( 250 * $time + $i, 'post', 'publish', '2025-01-01 00:00:00', array( 'content' => words_of( $letters, $time ? 500 : 50 ) ) ), analysis()->tokenizer ) );
		}

		$draft->save( 1000 );
	}

	$most = 0;

	do {
		gc_collect_cycles();
		memory_reset_peak_usage();
		$before  = memory_get_usage();
		$goes_on = $draft->sort_next();
		$most    = max( $most, memory_get_peak_usage() - $before );
	} while ( $goes_on );

	expect( $most )->toBeLessThan( 24_000_000 );
} );

it( 'takes little memory to sort when small and large saves take turns', function ( int $saves, int $words, int $slice, int $most_memory ) {
	[ $db, $drafted, , $transaction ] = two_indexes();

	for ( $i = 1; $i <= $saves; $i++ ) {
		$text  = $i % 2 ? 'apple' : implode( ' ', array_map( fn ( int $word ) => 'z' . ( 1_000_000 + $words * $i + $word ), range( 1, $words ) ) );
		$draft = new WpdbDraft( $db, $drafted, $transaction, new EnglishStemmer(), $slice );
		$draft->add( Entry::of( new Document( $i, 'post', 'publish', '2025-01-01 00:00:00', array( 'content' => $text ) ), analysis()->tokenizer ) );
		$draft->save( $saves );
	}

	$most = 0;

	do {
		gc_collect_cycles();
		memory_reset_peak_usage();
		$before  = memory_get_usage();
		$goes_on = ( new WpdbDraft( $db, $drafted, $transaction, new EnglishStemmer(), $slice ) )->sort_next();
		$most    = max( $most, memory_get_peak_usage() - $before );
	} while ( $goes_on );

	expect( $most )->toBeLessThan( $most_memory );
} )->with( array(
	'when all are looked at'     => array( 120, 5000, 4_000_000, 32_000_000 ),
	'when only some of them are' => array( 1000, 200, 500_000, 6_000_000 ),
) );

it( 'is cut into pieces as small as they should be, whatever the saves have in common', function ( Closure $words, int $saves, int $slice ) {
	[ $db, $drafted, , $transaction ] = two_indexes();

	for ( $i = 1; $i <= $saves; $i++ ) {
		$draft = new WpdbDraft( $db, $drafted, $transaction, new EnglishStemmer(), $slice );
		$draft->add( Entry::of( new Document( $i, 'post', 'publish', '2025-01-01 00:00:00', array( 'content' => $i === 1 ? 'apple' : implode( ' ', $words( $i ) ) ) ), analysis()->tokenizer ) );
		$draft->save( $saves );
	}

	$sizes = array();
	$steps = 0;

	while ( $db->value( 'SELECT content FROM %i WHERE slice = 20000001', array( $drafted->drafts ) ) === null ) {
		$sizes = $db->column( 'SELECT SUM( bytes ) FROM %i WHERE slice < 10000000 GROUP BY slice ORDER BY SUM( bytes ) DESC', array( $drafted->drafts ) );
		( new WpdbDraft( $db, $drafted, $transaction, new EnglishStemmer(), $slice ) )->sort_next();
		expect( ++$steps )->toBeLessThan( 500 );
	}

	expect( (int) $sizes[0] )->toBeLessThanOrEqual( 1.5 * $slice );
} )->with( array(
	'product numbers of the same families' => array( fn ( int $save ) => array_map( fn ( int $family ) => sprintf( 'z%05d%05d', $family, $save ), range( 1, 195 ) ), 300, 100_000 ),
	'the same few rows'                    => array( fn ( int $save ) => array_map( fn ( int $word ) => sprintf( 'z%03d%05d', $save % 3, 200 * $save + $word ), range( 1, $save % 3 ? 20 : 400 ) ), 300, 100_000 ),
) );

it( 'keeps a form of a word whose slice has no words of its own', function () {
	[ $db, $drafted, , $transaction ] = two_indexes();
	$draft                            = new WpdbDraft( $db, $drafted, $transaction, new EnglishStemmer(), 600 );

	// The first posts cut the alphabet at "zebra" only. Then there is nothing but one word again and again, and the cut is made at it.
	foreach ( array( 'zebra', 'painted', 'painted', 'painted' ) as $time => $word ) {
		for ( $i = 1; $i <= 100; $i++ ) {
			$draft->add( Entry::of( new Document( 100 * $time + $i, 'post', 'publish', '2025-01-01 00:00:00', array( 'content' => $word ) ), analysis()->tokenizer ) );
		}

		$draft->save( 400 );
	}

	do {
		$goes_on = $draft->sort_next();
	} while ( $goes_on );

	$reader = new WpdbIndexReader( $db, $drafted, new Blueprint( Tables::LAYOUT, 'en_US', 'test', new Corpus( array( 'post' ), array( 'publish' ), array(), array() ) ) );

	expect( array_map( fn ( $term ) => $term->text, $reader->terms_with_stems( array( 'paint' ) ) ) )->toBe( array( 'painted' ) );
} );
