<?php

use IkesFastSiteSearch\Indexing\Domain\Document;
use IkesFastSiteSearch\Indexing\Domain\Entry;
use IkesFastSiteSearch\Indexing\Infrastructure\CommonWords;
use IkesFastSiteSearch\Indexing\Infrastructure\Deflated;
use IkesFastSiteSearch\Indexing\Infrastructure\IndexTransaction;
use IkesFastSiteSearch\Indexing\Infrastructure\PackedEntry;
use IkesFastSiteSearch\Indexing\Infrastructure\Posting;
use IkesFastSiteSearch\Indexing\Infrastructure\Tables;
use IkesFastSiteSearch\Indexing\Infrastructure\WordLists;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbDraft;
use IkesFastSiteSearch\Language\Domain\EnglishStemmer;
use IkesFastSiteSearch\Searching\Domain\Spelling;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use IkesFastSiteSearch\Shared\Infrastructure\Lock;
use Tests\Fakes\SqliteWpdb;

/**
 * @return array{Database, Tables}
 */
function word_tables(): array {
	$db     = new Database( new SqliteWpdb() );
	$tables = new Tables( $db, 'wp_', 1 );
	$tables->create();

	return array( $db, $tables );
}

/**
 * @param list<string> $letters
 *
 * @return list<string> Different words.
 */
function random_words( array $letters, int $many, int $shortest, int $longest ): array {
	$words = array();

	while ( count( $words ) < $many ) {
		$words[ implode( '', array_map( fn () => $letters[ array_rand( $letters ) ], range( 1, mt_rand( $shortest, $longest ) ) ) ) ] = true;
	}

	return array_map( strval( ... ), array_keys( $words ) );
}

it( 'finds exactly the words that are spelled alike', function ( string $alphabet, int $shortest, int $longest, int $many = 1500 ) {
	mt_srand( 11 );
	[ $db, $tables ] = word_tables();
	$letters         = mb_str_split( $alphabet );
	$spelling        = new Spelling();
	$words           = random_words( $letters, $many, $shortest, $longest );
	$lists           = new WordLists( $db, $tables->words );
	$lists->change( $words, array() );
	$found = 0;

	foreach ( array_slice( $words, 0, intdiv( $many, 6 ) ) as $meant ) {
		$typed = mb_str_split( $meant );

		for ( $i = mt_rand( 1, 2 ); $i > 0; $i-- ) {
			$at     = mt_rand( 0, count( $typed ) - 1 );
			$random = $letters[ array_rand( $letters ) ];

			match ( mt_rand( 1, 4 ) ) {
				1 => array_splice( $typed, $at, 1 ),
				2 => array_splice( $typed, $at, 0, $random ),
				3 => array_splice( $typed, $at, 1, $random ),
				4 => array_splice( $typed, $at, 2, array_reverse( array_slice( $typed, $at, 2 ) ) ),
			};
		}

		$typed = implode( '', $typed );

		for ( $edits = $spelling->most_edits( $typed ); $edits > 0; $edits-- ) {
			$near = array_values( array_filter( $words, fn ( string $word ) => $spelling->distance( $typed, $word ) <= $edits ) );
			$all  = $lists->near( $typed, $edits );
			expect( array_diff( $near, $all ) )->toBe( array(), "$typed with $edits" );
			// Not many others, because each has to be looked up.
			expect( count( $all ) )->toBeLessThanOrEqual( 10 + 2 * count( $near ) );
			$found += count( $near );
		}
	}

	expect( $found )->toBeGreaterThan( intdiv( $many, 10 ) );
} )->with( array(
	'few letters'             => array( 'abcd', 3, 9 ),
	'many letters'            => array( 'abcdefghijklmnop', 3, 14 ),
	'Greek'                   => array( 'αβγδ', 3, 9 ),
	'some with several bytes' => array( 'abß€𝒳', 3, 9 ),
	'the longest words'       => array( 'ab', 60, 64, 150 ),
) );

it( 'takes what a visitor has typed for letters and nothing else', function () {
	[ $db, $tables ] = word_tables();
	$lists           = new WordLists( $db, $tables->words );
	$lists->change( array( 'cabinet', "o'neill", 'a.b.c.d' ), array() );

	expect( $lists->near( 'c.*binet', 2 ) )->toBe( array( 'cabinet' ) )
		->and( $lists->near( '.......', 2 ) )->toBe( array() )
		->and( $lists->near( "o'neil", 1 ) )->toBe( array( "o'neill" ) )
		->and( $lists->near( 'a.b.c.e', 1 ) )->toBe( array( 'a.b.c.d' ) )
		->and( $lists->near( '(((((((', 2 ) )->toBe( array() )
		->and( $lists->near( '/$^\\E|x', 1 ) )->toBe( array() );
} );

it( 'keeps the words in order and in small rows while they come and go', function () {
	mt_srand( 5 );
	[ $db, $tables ] = word_tables();
	$lists           = new WordLists( $db, $tables->words );
	$all             = random_words( range( 'a', 'z' ), 9000, 4, 6 );
	$there           = array();

	foreach ( array_chunk( $all, 500 ) as $added ) {
		$gone  = array_values( array_filter( $there, fn () => mt_rand( 1, 20 ) === 1 ) );
		$there = array_merge( array_diff( $there, $gone ), $added );
		$lists->change( $added, $gone );
	}

	$stored = array();

	foreach ( $db->rows( 'SELECT length, first, words FROM %i ORDER BY length, first', array( $tables->words ) ) as $row ) {
		$words = explode( "\n", $row['words'] );
		expect( strlen( $row['words'] ) )->toBeLessThan( 7_500 )
			->and( $row['first'] === '' || $row['first'] <= $words[0] )->toBeTrue()
			->and( array_unique( array_map( strlen( ... ), $words ) ) )->toBe( array( (int) $row['length'] ) );
		$stored[ $row['length'] ] = array_merge( $stored[ $row['length'] ] ?? array(), $words );
	}

	foreach ( $stored as $words ) {
		$sorted = $words;
		sort( $sorted, SORT_STRING );
		expect( $words )->toBe( $sorted );
	}

	expect( array_merge( ...array_values( $stored ) ) )->toEqualCanonicalizing( $there );

	$lists->change( array(), $there );
	expect( $db->value( 'SELECT COUNT(*) FROM %i', array( $tables->words ) ) )->toBe( '0' );

	// The rows begin with another word after the first ones were removed.
	$lists->change( array( 'mmmm' ), array() );
	$lists->change( array( 'aaaa', 'zzzz' ), array() );
	expect( $lists->near( 'aaab', 1 ) )->toBe( array( 'aaaa' ) )->and( $lists->near( 'zzzy', 1 ) )->toBe( array( 'zzzz' ) );
} );

it( 'keeps no numbers and very short words for misspelled ones', function ( string $word ) {
	[ $db, $tables ] = word_tables();
	( new WordLists( $db, $tables->words ) )->change( array( $word ), array() );

	expect( $db->value( 'SELECT COUNT(*) FROM %i', array( $tables->words ) ) )->toBe( '0' );
} )->with( array( '1911', 'ab1234', 'of' ) );

it( 'gives back from a row exactly what the post has', function ( array $fields, int $common ) {
	[ $db, $tables ] = word_tables();
	$entry           = entry( $fields );
	$packed          = PackedEntry::of( $entry, new IkesFastSiteSearch\Indexing\Infrastructure\Catalog( $db, $tables ) );
	$words           = CommonWords::of( array_map( strval( ... ), array_slice( array_keys( $packed->codes ), 0, $common ) ) );
	$row             = $packed->row( $words );

	[ $lengths, $codes ] = PackedEntry::unpack( $row[4], $packed->kind, CommonWords::from( $words->packed() ) );
	expect( $lengths )->toBe( $packed->lengths )->and( $codes )->toEqual( $packed->codes );

	// A new index gets its common words after it has read the first posts.
	$others              = CommonWords::of( array_reverse( array_map( strval( ... ), array_keys( $packed->codes ) ) ) );
	[ $lengths, $codes ] = PackedEntry::unpack( PackedEntry::row_with( $others, $row, $words )[4], $packed->kind, $others );
	expect( $lengths )->toBe( $packed->lengths )->and( $codes )->toEqual( $packed->codes );
} )->with( array(
	'no words'                => array( array( 'title' => ' - ' ), 0 ),
	'no common words'         => array( array( 'title' => 'Oak table', 'content' => 'A table of oak from 1911.' ), 0 ),
	'some common words'       => array( array( 'title' => 'Oak table', 'content' => 'A table of oak from 1911.' ), 3 ),
	'only common words'       => array( array( 'title' => 'Oak table', 'content' => 'A table of oak from 1911.' ), 100 ),
	'a very long text'        => array( fn () => array( 'content' => implode( ' ', array_map( fn ( int $i ) => 'w' . ( $i * $i % 70_001 ), range( 1, 90_000 ) ) ) ), 8_000 ),
	'words in very many ways' => array( fn () => array( 'content' => implode( ' ', array_map( fn ( int $i ) => str_repeat( "word$i ", $i ), range( 1, 300 ) ) ), 'title' => implode( ' ', array_map( fn ( int $i ) => str_repeat( "word$i ", $i % 7 ), range( 1, 300 ) ) ) ), 20 ),
) );

it( 'notices a damaged row', function () {
	$packed = Deflated::pack( str_repeat( 'oak table ', 10 ) );

	for ( $i = 0; $i < strlen( $packed ); $i++ ) {
		$damaged       = $packed;
		$damaged[ $i ] = chr( ord( $damaged[ $i ] ) ^ 1 );
		expect( fn () => Deflated::unpack( $damaged ) )->toThrow( RuntimeException::class )
			->and( fn () => Deflated::unpack( substr( $packed, 0, $i ) ) )->toThrow( RuntimeException::class );
	}

	expect( Deflated::unpack( $packed ) )->toBe( str_repeat( 'oak table ', 10 ) );
} );

it( 'takes only words for common ones that several posts have', function () {
	$codes = Posting::code( 1, 1, 1, 5 );
	expect( CommonWords::of( array( 'oak', '1911' ) )->number( 1911 ) )->toBe( 1 )
		->and( CommonWords::of( array( 'oak' ) )->number( 'elm' ) )->toBeNull()
		->and( fn () => CommonWords::of( array( 'oak' ) )->word( 1 ) )->toThrow( RuntimeException::class )
		->and( CommonWords::from( CommonWords::of( array() )->packed() )->number( '' ) )->toBeNull();
} );

it( 'writes sorted _words rows on multi-batch WpdbDraft builds so words can be deleted cleanly', function () {
	$wpdb = new SqliteWpdb();
	$db   = new Database( $wpdb );
	$wpdb->query( "CREATE TABLE wp_options (option_name VARCHAR(191) PRIMARY KEY, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes')" );
	$lock = new Lock( $db, 'wp_options', 'ikes_fast_site_search_lock' );
	expect( $lock->acquire() )->toBeTrue();

	$tables = new Tables( $db, 'wp_', 1 );
	$tables->create();
	$draft     = new WpdbDraft( $db, $tables, new IndexTransaction( $db, $lock ), new EnglishStemmer() );
	$tokenizer = analysis()->tokenizer;

	// Build two batches with >7,400 bytes of 8-letter words where Batch 1 starts with z* and Batch 2 starts with a*.
	$batch1 = array();
	$batch2 = array();

	for ( $i = 0; $i < 600; $i++ ) {
		$mid      = chr( 97 + intdiv( $i, 26 ) ) . chr( 97 + ( $i % 26 ) );
		$batch1[] = "z{$mid}aword";
		$batch2[] = "a{$mid}aword";
	}

	$draft->add( Entry::of( new Document( 1, 'post', 'publish', '2026-01-01 00:00:00', array( 'content' => implode( ' ', $batch1 ) ) ), $tokenizer ) );
	$draft->save( 2 );
	$draft->add( Entry::of( new Document( 2, 'post', 'publish', '2026-01-01 00:00:00', array( 'content' => implode( ' ', $batch2 ) ) ), $tokenizer ) );
	$draft->save( 2 );

	while ( $draft->sort_next() ) {
	}

	$rows = $db->rows( 'SELECT first, words FROM %i WHERE length = 8 ORDER BY first', array( $tables->words ) );
	expect( count( $rows ) )->toBeGreaterThan( 1 )
		->and( $rows[0]['first'] )->toBe( '' )
		->and( str_starts_with( $rows[0]['words'], 'aaaaword' ) )->toBeTrue();

	$lists = new WordLists( $db, $tables->words );
	$lists->change( array(), array( 'zaaaword' ) );
	expect( $lists->near( 'zaaaword', 1 ) )->not->toContain( 'zaaaword' );

	$lock->release();
} );

it( 'defers CommonWords on tiny early saves and excludes members-only words', function () {
	$wpdb = new SqliteWpdb();
	$db   = new Database( $wpdb );
	$wpdb->query( "CREATE TABLE wp_options (option_name VARCHAR(191) PRIMARY KEY, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes')" );
	$lock = new Lock( $db, 'wp_options', 'ikes_fast_site_search_lock' );
	expect( $lock->acquire() )->toBeTrue();

	$tables = new Tables( $db, 'wp_', 2 );
	$tables->create();
	$tx        = new IndexTransaction( $db, $lock );
	$draft     = new WpdbDraft( $db, $tables, $tx, new EnglishStemmer() );
	$tokenizer = analysis()->tokenizer;

	// Save 4 public posts first (< CommonWords::LEAST_POSTS) plus 6 members-only posts with a secret term.
	for ( $id = 1; $id <= 4; $id++ ) {
		$draft->add( Entry::of( new Document( $id, 'post', 'publish', '2026-01-01 00:00:00', array( 'content' => "publicword commonterm$id" ) ), $tokenizer ) );
	}

	for ( $id = 5; $id <= 10; $id++ ) {
		$draft->add( Entry::of( new Document( $id, 'post', 'publish', '2026-01-01 00:00:00', array( 'content' => 'secretmemberword' ), is_members_only: true ), $tokenizer ) );
	}

	$draft->save( 30 );
	$lists = new WordLists( $db, $tables->words );
	expect( $lists->common() )->toBeNull();

	// Subsequent batch with >= 5 public posts locks CommonWords cleanly without including members-only words.
	for ( $id = 11; $id <= 20; $id++ ) {
		$draft->add( Entry::of( new Document( $id, 'post', 'publish', '2026-01-01 00:00:00', array( 'content' => 'alpine lantern titanium' ) ), $tokenizer ) );
	}

	$draft->save( 30 );
	$common = $lists->common();
	expect( $common )->not->toBeNull()
		->and( $common->number( 'alpine' ) )->not->toBeNull()
		->and( $common->number( 'secretmemberword' ) )->toBeNull();

	// Early rows saved with empty CommonWords still unpack cleanly under the later non-empty CommonWords.
	$early_row           = $db->rows( 'SELECT kind_id, entry FROM %i WHERE post_id = 1', array( $tables->posts ) )[0];
	[ $lengths, $codes ] = PackedEntry::unpack( (string) $early_row['entry'], (int) $early_row['kind_id'], $common );
	expect( $lengths )->not->toBeEmpty()->and( $codes )->toHaveKey( 'publicword' );

	$lock->release();
} );

it( 'rejects invalid Deflated tags and oversized payloads, and guards WordLists::near() bounds and runtime', function () {
	$raw = str_repeat( 'lantern ', 200 );
	expect( fn () => Deflated::unpack( '2' . $raw . pack( 'V', crc32( '2' . $raw ) ) ) )->toThrow( RuntimeException::class )
		->and( fn () => Deflated::unpack( Deflated::pack( $raw ), 100 ) )->toThrow( RuntimeException::class )
		->and( fn () => Deflated::unpack( Deflated::pack( str_repeat( 'A', 65536 ) ), 64000 ) )->toThrow( RuntimeException::class );

	[ $db, $tables ] = word_tables();
	$lists           = new WordLists( $db, $tables->words );

	expect( $lists->near( '', 2 ) )->toBe( array() )
		->and( $lists->near( 'lantern', 0 ) )->toBe( array() )
		->and( $lists->near( 'lantern', 3 ) )->toBe( array() )
		->and( $lists->near( 'lantern', 2 ) )->toBe( array() );

	// Adversarial 25-character dictionary with many 2-edit rough matches must finish rapidly via linear OSA check.
	$words = array();

	for ( $i = 0; $i < 1000; $i++ ) {
		$words[] = str_repeat( 'a', 21 ) . chr( 97 + ( $i % 26 ) ) . chr( 97 + intdiv( $i, 26 ) % 26 ) . 'xy';
	}

	$lists->add( 25, $words );
	$start = hrtime( true );
	$hits  = $lists->near( str_repeat( 'a', 21 ) . 'aazz', 2 );
	$ms    = ( hrtime( true ) - $start ) / 1_000_000;

	expect( $ms )->toBeLessThan( 100.0 )
		->and( $hits )->toContain( str_repeat( 'a', 21 ) . 'aaxy' );
} );
