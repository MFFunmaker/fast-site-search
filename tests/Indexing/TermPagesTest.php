<?php

use IkesFastSiteSearch\Indexing\Domain\Blueprint;
use IkesFastSiteSearch\Indexing\Domain\Corpus;
use IkesFastSiteSearch\Indexing\Domain\Document;
use IkesFastSiteSearch\Indexing\Domain\Entry;
use IkesFastSiteSearch\Indexing\Infrastructure\Deflated;
use IkesFastSiteSearch\Indexing\Infrastructure\IndexTransaction;
use IkesFastSiteSearch\Indexing\Infrastructure\SearchablePosts;
use IkesFastSiteSearch\Indexing\Infrastructure\StoredTerm;
use IkesFastSiteSearch\Indexing\Infrastructure\Tables;
use IkesFastSiteSearch\Indexing\Infrastructure\TermPage;
use IkesFastSiteSearch\Indexing\Infrastructure\TermPages;
use IkesFastSiteSearch\Indexing\Infrastructure\WordLists;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbChanges;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbDraft;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbIndex;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbIndexReader;
use IkesFastSiteSearch\Language\Domain\EnglishStemmer;
use IkesFastSiteSearch\Language\Domain\Stemmer;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use IkesFastSiteSearch\Shared\Infrastructure\Lock;
use Tests\Fakes\SqliteWpdb;

/**
 * @return array{Database, Tables, IndexTransaction}
 */
function term_tables(): array {
	$wpdb = new SqliteWpdb();
	$db   = new Database( $wpdb );
	$wpdb->query( "CREATE TABLE wp_options (option_name VARCHAR(191) PRIMARY KEY, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes')" );
	$lock = new Lock( $db, 'wp_options', 'ikes_fast_site_search_lock' );
	$lock->acquire();
	$tables = new Tables( $db, 'wp_', 1 );
	$tables->create();

	return array( $db, $tables, new IndexTransaction( $db, $lock ) );
}

/**
 * @return array<int|string, StoredTerm> All that is stored, page after page.
 */
function stored_terms( Database $db, Tables $tables ): array {
	$all      = array();
	$last     = null;
	$in_order = true;

	foreach ( $db->rows( 'SELECT first, terms FROM %i ORDER BY first', array( $tables->terms ) ) as $row ) {
		$page = TermPage::unpack( $row['terms'] );

		foreach ( $page->all() as $term => $stored ) {
			// Each term is once there, in the order of the alphabet, and not before the first one of its page.
			$in_order     = $in_order && ( $last === null || strcmp( $last, (string) $term ) < 0 ) && strcmp( (string) $row['first'], (string) $term ) <= 0;
			$all[ $term ] = $stored;
			$last         = (string) $term;
		}
	}

	expect( $in_order )->toBeTrue();

	return $all;
}

function random_term( int $longest = 5 ): string {
	return implode( '', array_map( fn () => array( 'a', 'b', 'c', '1', 'é', '𝒳' )[ mt_rand( 0, 5 ) ], range( 1, mt_rand( 1, $longest ) ) ) );
}

function stemmer_that( Closure $does ): Stemmer {
	return new class( $does ) implements Stemmer {
		public function __construct( private readonly Closure $does ) {}

		public function name(): string {
			return 'test';
		}

		public function stem( string $term ): string {
			return ( $this->does )( $term );
		}
	};
}

it( 'writes a form of a stem by what is different, and reads it again', function ( string $term, string $stem, string $form ) {
	expect( StoredTerm::form( $term, $stem ) )->toBe( $form )->and( StoredTerm::from_form( $form, $stem ) )->toBe( $term );
} )->with( array(
	'the stem itself'        => array( 'cabinet', 'cabinet', '0' ),
	'more letters'           => array( 'cabinets', 'cabinet', '0s' ),
	'another letter'         => array( 'fly', 'fli', '1y' ),
	'nothing that is alike'  => array( 'went', 'go', '2went' ),
	'a shorter one'          => array( 'caf', 'café', '2' ),
	'half a letter in common' => array( 'cafè', 'café', "1\xA8" ),
	'a very long one'        => array( 'x', str_repeat( 'é', 40 ), "\x7Fx" ),
) );

it( 'keeps all terms in order on pages that stay small while they come and go', function () {
	mt_srand( 7 );
	[ $db, $tables ] = term_tables();
	$there           = array();

	for ( $round = 0; $round < 40; $round++ ) {
		$changes = array();
		$seen    = array();

		for ( $i = mt_rand( 1, 400 ); $i > 0; $i-- ) {
			$changes[ random_term() ] = match ( mt_rand( 1, $round > 25 ? 12 : 6 ) ) {
				1       => new StoredTerm( mt_rand( 65, 100_000 ), mt_rand( 1, 100_000 ) ),
				2       => new StoredTerm( forms: array( '0s', '1ing' ) ),
				3, 4    => new StoredTerm( 2, 0, random_bytes( 16 ), array( '0' ) ),
				5       => new StoredTerm( 64, 0, random_bytes( 512 ), array( '0', '0s' ) ),
				default => new StoredTerm(),
			};
		}

		( new TermPages( $db, $tables->terms ) )->change(
			array_map( strval( ... ), array_keys( $changes ) ),
			function ( string $term, StoredTerm $before ) use ( $changes, &$seen ): StoredTerm {
				$seen[ $term ] = $before;

				return $changes[ $term ];
			}
		);

		ksort( $seen, SORT_STRING );
		ksort( $changes, SORT_STRING );
		expect( $seen )->toEqual( array_map( fn ( int|string $term ) => $there[ $term ] ?? new StoredTerm(), array_combine( array_keys( $changes ), array_keys( $changes ) ) ) );

		$there = array_filter( array_replace( $there, $changes ), fn ( StoredTerm $term ) => $term->posts > 0 || $term->forms );
		ksort( $there, SORT_STRING );
		expect( stored_terms( $db, $tables ) )->toEqual( $there );
	}

	// What a page has before it is deflated fits in half a page of the database.
	expect( max( array_map( intval( ... ), $db->column( 'SELECT LENGTH( terms ) FROM %i', array( $tables->terms ) ) ) ) )->toBeLessThan( 7_000 );

	$pages = new TermPages( $db, $tables->terms );
	$asked = array_map( fn () => random_term(), range( 1, 300 ) );
	expect( $pages->find( $asked ) )->toEqual( array_intersect_key( $there, array_flip( $asked ) ) );

	foreach ( array( '', 'a', 'é', 'ab', '11', '𝒳b', 'aaaa', 'zz' ) as $beginning ) {
		$expected = array_map( fn ( StoredTerm $term ) => $term->posts, array_filter( $there, fn ( StoredTerm $stored, int|string $term ) => $stored->posts > 0 && str_starts_with( (string) $term, $beginning ), ARRAY_FILTER_USE_BOTH ) );
		expect( $pages->beginning_with( $beginning ) )->toBe( $expected )
			->and( ( new TermPages( $db, $tables->terms ) )->beginning_with( $beginning ) )->toBe( $expected );
	}

	$pages->change( array_map( strval( ... ), array_keys( $there ) ), fn () => new StoredTerm() );
	expect( $db->value( 'SELECT COUNT(*) FROM %i', array( $tables->terms ) ) )->toBe( '0' );
} );

it( 'writes nothing when nothing is different', function () {
	[ $db, $tables ] = term_tables();
	$pages           = new TermPages( $db, $tables->terms );
	$pages->add( array( 'oak' => new StoredTerm( 1, 0, str_repeat( 'x', 8 ), array( '0' ) ) ) );
	$wpdb = ( new ReflectionProperty( $db, 'wpdb' ) )->getValue( $db );
	$wpdb->reset_log();
	$pages->change( array( 'oak', 'elm' ), fn ( string $term, StoredTerm $before ) => $before );

	expect( array_filter( $wpdb->log, fn ( string $sql ) => ! str_starts_with( $sql, 'SELECT' ) ) )->toBe( array() );
} );

it( 'has the same for every word, whether the index was made at once or post by post', function ( Stemmer $stemmer ) {
	mt_srand( 3 );
	$words = array();

	foreach ( array( 'walk', 'fly', 'cabinet', 'nation', 'run', 'happy', 'zebra', 'aa', 'use', 'late', 'go', 'adopt' ) as $word ) {
		foreach ( array( '', 's', 'ing', 'ed', 'ional', 'er', 'est', 'ly' ) as $ending ) {
			foreach ( array( '', 'un', 're', 'x' ) as $start ) {
				$words[] = "$start$word$ending";
			}
		}
	}

	$entries = array_map(
		fn ( int $id ) => Entry::of(
			new Document( $id, 'post', 'publish', '2025-01-01 00:00:00', array( 'title' => $words[ $id % 5 ], 'content' => 'oak ' . implode( ' ', array_map( fn () => $words[ array_rand( $words ) ], range( 1, 12 ) ) ) ) ),
			analysis()->tokenizer
		),
		range( 1, 300 )
	);

	[ $at_once, $tables, $transaction ] = term_tables();
	$draft                              = new WpdbDraft( $at_once, $tables, $transaction, $stemmer );

	foreach ( $entries as $i => $entry ) {
		$draft->add( $entry );

		if ( $i % 100 === 99 ) {
			// So that the alphabet is cut into very many pieces, and words are in others than their stems.
			$draft->save( 1_000_000_000 );
		}
	}

	$pieces = (int) $at_once->value( 'SELECT COUNT( DISTINCT slice ) FROM %i', array( $tables->drafts ) );

	while ( $draft->sort_next() ) {
		$draft = new WpdbDraft( $at_once, $tables, $transaction, $stemmer );
	}

	[ $one_by_one, $others, $transaction ] = term_tables();
	$index                                 = new WpdbIndex( $one_by_one, $others, $transaction, $stemmer );
	// More words that come and go, so that stems lose all their words.
	$index->apply( array( 999 => 1 ), array( Entry::of( new Document( 999, 'post', 'publish', '2025-01-01 00:00:00', array( 'title' => 'gone', 'content' => implode( ' ', array_map( fn ( string $word ) => "q$word", $words ) ) ) ), analysis()->tokenizer ) ) );

	foreach ( array_chunk( $entries, 60 ) as $some ) {
		$index->apply( array_fill_keys( array_column( $some, 'post_id' ), 1 ), $some );
	}

	$index->apply( array( 999 => 1 ), array() );

	$all = function ( Database $db, Tables $tables ): array {
		$reader = new WpdbIndexReader( $db, $tables, new Blueprint( Tables::LAYOUT, 'en_US', 'test', new Corpus( array( 'post' ), array( 'publish' ), array(), array() ) ) );
		$terms  = array();

		foreach ( stored_terms( $db, $tables ) as $term => $stored ) {
			$forms = array_map( fn ( string $form ) => StoredTerm::from_form( $form, (string) $term ), $stored->forms );
			sort( $forms, SORT_STRING );
			$terms[ $term ] = array( $stored->posts, $forms, $stored->posts > 0 ? occurrences_in( $reader->occurrences( array( (string) $term ) ) ) : array() );
		}

		return $terms;
	};

	$terms = $all( $at_once, $tables );
	expect( $pieces )->toBeGreaterThan( 50 )
		->and( $terms )->toEqual( $all( $one_by_one, $others ) );

	$without_stem = array_filter( $terms, fn ( array $stored, int|string $term ) => $stored[0] > 0 && ! in_array( (string) $term, $terms[ $stemmer->stem( (string) $term ) ][1], true ), ARRAY_FILTER_USE_BOTH );
	expect( $without_stem )->toBe( array() );

	// More than one posting for each of 64, and so some have blocks.
	expect( count( array_filter( stored_terms( $at_once, $tables ), fn ( StoredTerm $term ) => $term->id > 0 ) ) )->toBeGreaterThan( 1 );
} )->with( array(
	'English'                         => array( fn () => new EnglishStemmer() ),
	'stems that come after the words' => array( fn () => stemmer_that( fn ( string $term ) => 'z' . substr( $term, 0, 3 ) ) ),
	'stems that are anywhere'         => array( fn () => stemmer_that( fn ( string $term ) => strrev( substr( $term, 0, 4 ) ) ) ),
) );

it( 'rejects structurally damaged TermPage and StoredTerm forms even with valid CRC32', function () {
	expect( fn () => TermPage::unpack( Deflated::pack( pack( 'V', 0 ) ) ) )->toThrow( RuntimeException::class )
		->and( fn () => TermPage::unpack( Deflated::pack( pack( 'VVV', 2, 10, 5 ) . 'ab' ) ) )->toThrow( RuntimeException::class )
		->and( fn () => StoredTerm::from_form( '', 'oak' ) )->toThrow( RuntimeException::class )
		->and( fn () => StoredTerm::from_form( '9s', 'oak' ) )->toThrow( RuntimeException::class );
} );

it( 'survives concurrently missing cross-page forms and ignores stem-only entries in terms_near()', function () {
	[ $db, $tables ] = term_tables();
	$pages           = new TermPages( $db, $tables->terms );
	$lists           = new WordLists( $db, $tables->words );

	// Stem 'walk' claims forms 'walk' (0 posts, stem-only!) and 'walking' (deleted concurrently).
	$pages->add(
		array(
			'walk'   => new StoredTerm( posts: 0, forms: array( '0', '0ing', '0ed' ) ),
			'walked' => new StoredTerm( posts: 2, postings: random_bytes( 16 ) ),
		)
	);
	$lists->change( array( 'walk', 'walked' ), array() );

	$reader = new WpdbIndexReader( $db, $tables, new Blueprint( Tables::LAYOUT, 'en_US', 'test', new Corpus( array( 'post' ), array( 'publish' ), array(), array() ) ) );

	$stems = $reader->terms_with_stems( array( 'walk' ) );
	expect( array_map( fn ( $term ) => $term->text, $stems ) )->toBe( array( 'walked' ) );

	$near = $reader->terms_near( 'walx', 1 );
	expect( array_map( fn ( $term ) => $term->text, $near ) )->toBe( array() );

	$near_walked = $reader->terms_near( 'walkex', 1 );
	expect( array_map( fn ( $term ) => $term->text, $near_walked ) )->toBe( array( 'walked' ) );
} );

it( 'keeps TermPages::change() statements under 16 KB and binds non-ASCII keys safely', function () {
	[ $db, $tables ] = term_tables();
	$wpdb            = ( new ReflectionProperty( $db, 'wpdb' ) )->getValue( $db );
	$pages           = new TermPages( $db, $tables->terms );

	// Create 120 pages with 180-byte first keys (>21 KB if sent in one IN clause).
	$terms = array();

	for ( $i = 0; $i < 120; $i++ ) {
		$key           = sprintf( 'p%03d_%s', $i, str_repeat( 'k', 175 ) );
		$terms[ $key ] = new StoredTerm( posts: 1, postings: str_repeat( 'x', 8 ) );
	}

	$pages->add( $terms );
	$wpdb->reset_log();
	$pages->change( array_keys( $terms ), fn () => new StoredTerm() );

	foreach ( $wpdb->log as $sql ) {
		expect( strlen( $sql ) )->toBeLessThan( 16_384 );
	}

	// Non-ASCII 4-byte UTF-8 keys use UNHEX so utf8mb3/latin1 connections never mangle VARBINARY keys.
	$wpdb->reset_log();
	$pages->add( array( '𝒳lantern' => new StoredTerm( posts: 1, postings: str_repeat( 'x', 8 ) ) ) );
	expect( $pages->find( array( '𝒳lantern' ) ) )->toHaveKey( '𝒳lantern' )
		->and( $pages->beginning_with( '𝒳lan' ) )->toBe( array( '𝒳lantern' => 1 ) )
		->and( implode( "\n", $wpdb->log ) )->toContain( 'UNHEX(' );

	// Multibyte failure text in _changes is bounded to <= 191 bytes for latin1 safety.
	$changes = new WpdbChanges( $db, $wpdb, $tables, new SearchablePosts( new Corpus( array( 'post' ), array( 'publish' ), array(), array() ) ) );
	$changes->add_failure( 42, str_repeat( 'é', 180 ) );
	$stored = (string) $db->value( 'SELECT failure FROM %i WHERE post_id = 42', array( $tables->changes ) );
	expect( strlen( $stored ) )->toBeLessThanOrEqual( 191 )
		->and( mb_check_encoding( $stored, 'UTF-8' ) )->toBeTrue();
} );
