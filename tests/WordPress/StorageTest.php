<?php

/**
 * An index that was changed post by post is the same as one that was made at once, whatever happened in between.
 */

use FastSiteSearch\Indexing\Application\Contracts\IndexReader;
use FastSiteSearch\Indexing\Domain\Blueprint;
use FastSiteSearch\Indexing\Domain\Corpus;
use FastSiteSearch\Indexing\Domain\Document;
use FastSiteSearch\Indexing\Domain\Entry;
use FastSiteSearch\Indexing\Domain\Generation;
use FastSiteSearch\Indexing\Infrastructure\Tables;
use FastSiteSearch\Indexing\Infrastructure\WpdbIndexReader;
use FastSiteSearch\Indexing\Infrastructure\WpdbStorage;
use FastSiteSearch\Language\Domain\EnglishStemmer;
use FastSiteSearch\Shared\Infrastructure\Database;

beforeEach( function () {
	$this->db   = new Database( $GLOBALS['wpdb'] );
	$this->lock = index_lock( $this->db );
	expect( $this->lock->acquire() )->toBeTrue();
	$this->storage = new WpdbStorage( $this->db, $GLOBALS['wpdb'], $this->lock, fn () => new EnglishStemmer() );
} );

afterEach( function () {
	foreach ( array( 9001, 9002 ) as $number ) {
		foreach ( Tables::all( $this->db, $GLOBALS['wpdb']->prefix ) as $table ) {
			if ( str_contains( $table, "_{$number}_" ) ) {
				$this->db->run( 'DROP TABLE %i', array( $table ) );
			}
		}
	}

	$this->lock->release();
} );

function test_generation( int $number ): Generation {
	return new Generation( $number, new Blueprint( Tables::LAYOUT, 'en_US', 'test', new Corpus( array( 'post' ), array( 'publish' ), array(), array() ) ) );
}

/**
 * @param array<int, array<string, string>> $texts Fields by post.
 *
 * @return list<Entry>
 */
function entries_of( array $texts ): array {
	return array_map( fn ( int $id, array $fields ) => Entry::of( new Document( $id, $id % 7 ? 'post' : 'page', 'publish', '2020-01-01 00:00:00', $fields ), analysis()->tokenizer ), array_keys( $texts ), $texts );
}

function some_text( int $words ): string {
	// A few words are in most posts, and most words in a few.
	return implode( ' ', array_map( fn () => 'w' . strtr( (string) (int) ( 900 ** ( mt_rand() / mt_getrandmax() ) ), '0123456789', 'abcdefghij' ), range( 1, $words ) ) ) . ' ' . mt_rand( 1, 300 );
}

/**
 * All that a search can learn from an index.
 */
function contents( Database $db, int $number ): array {
	$generation = test_generation( $number );
	$reader     = new WpdbIndexReader( $db, new Tables( $db, $GLOBALS['wpdb']->prefix, $number ), $generation->blueprint );
	$terms      = array();
	$fields     = array_map( fn ( $field ) => array( $field->name, $field->average_length ), $reader->fields() );
	$kinds      = array_map( fn ( $kind ) => "$kind->type $kind->status", $reader->kinds() );

	foreach ( $reader->terms_starting_with( '', 100_000 ) as $term ) {
		$occurrences = array();

		foreach ( all_occurrences( $reader, $term->text ) as [ $post_id, $code ] ) {
			$found                         = $reader->occurrence( $code );
			$occurrences[ $post_id ][ $fields[ $found->field ][0] ] = array( $kinds[ $found->kind ], $found->frequency, $found->length );
		}

		array_walk( $occurrences, fn ( array &$of_post ) => ksort( $of_post ) );
		$near                          = array_column( $reader->terms_near( $term->text, 1 ), 'text' );
		$terms[ "term $term->text" ] = array( $term->stem, $term->posts, $occurrences, in_array( $term->text, $near, true ) );
		expect( $term->posts )->toBe( count( $occurrences ) );
	}

	ksort( $terms );
	$averages = array_column( $fields, 1, 0 );
	ksort( $averages );
	$counts = array();

	foreach ( $reader->kinds() as $kind ) {
		$counts[ "$kind->type $kind->status" ] = $kind->posts;
	}

	ksort( $counts );

	return array( $averages, $counts, $terms );
}

/**
 * @return list<array{int, int}> Post and code, in the order in which the index gives them.
 */
function all_occurrences( IndexReader $reader, string $term ): array {
	$all = array();

	foreach ( $reader->occurrences( $term ) as $list ) {
		array_push( $all, ...array_chunk( array_values( $list ), 2 ) );
	}

	return $all;
}

it( 'is the same whether it was made at once or changed post by post', function () {
	mt_srand( 5 );
	$texts   = array();
	$changed = test_generation( 9001 );
	$made    = test_generation( 9002 );
	$this->storage->create( $changed );
	$this->storage->create( $made );
	$index = $this->storage->index( $changed );

	// Posts come in any order, are changed, lose fields, and go.
	for ( $round = 0; $round < 60; $round++ ) {
		$ids = array_unique( array_map( fn () => mt_rand( 1, 2500 ), range( 1, 60 ) ) );
		$now = array();

		foreach ( $ids as $id ) {
			if ( isset( $texts[ $id ] ) && mt_rand( 1, 3 ) === 1 ) {
				unset( $texts[ $id ] );
			} else {
				$texts[ $id ] = $now[ $id ] = array( 'title' => mt_rand( 0, 5 ) ? some_text( 4 ) : '', 'content' => some_text( mt_rand( 1, 25 ) ) );
			}
		}

		$index->apply( array_fill_keys( $ids, 1 ), entries_of( $now ) );
	}

	ksort( $texts );
	$draft = $this->storage->draft( $made );

	foreach ( array_chunk( $texts, 400, true ) as $some ) {
		array_map( $draft->add( ... ), entries_of( $some ) );
		$draft->save( count( $texts ) );
		// Another process goes on.
		$draft = $this->storage->draft( $made );
		expect( $draft->last_post() )->toBe( max( array_keys( $some ) ) );
	}

	while ( $draft->sort_next() ) {
		$draft = $this->storage->draft( $made );
	}

	$as_changed = contents( $this->db, 9001 );
	$as_made    = contents( $this->db, 9002 );

	expect( count( $texts ) )->toBeGreaterThan( 1200 )
		->and( max( array_column( $as_made[2], 1 ) ) )->toBeGreaterThan( 1000 )
		->and( $as_changed )->toEqual( $as_made )
		->and( $index->posts() )->toBe( count( $texts ) );

	// Nothing is left when all posts are gone.
	foreach ( array_chunk( array_keys( $texts ), 300 ) as $ids ) {
		$index->apply( array_fill_keys( $ids, 1 ), array() );
	}

	expect( contents( $this->db, 9001 ) )->toBe( array( array(), array(), array() ) );

	foreach ( array( 'terms', 'postings', 'nearby', 'posts' ) as $table ) {
		expect( $this->db->value( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->prefix}fast_site_search_9001_$table" ) )->toBe( '0' );
	}
} );

it( 'keeps the posts of every term in order and in small pieces', function () {
	$generation = test_generation( 9001 );
	$this->storage->create( $generation );
	$index = $this->storage->index( $generation );
	$ids   = range( 1, 3000 );
	mt_srand( 3 );
	shuffle( $ids );

	foreach ( array_chunk( $ids, 300 ) as $some ) {
		$index->apply( array_fill_keys( $some, 1 ), entries_of( array_fill_keys( $some, array( 'title' => 'oak', 'content' => 'oak' ) ) ) );
	}

	$reader = new WpdbIndexReader( $this->db, new Tables( $this->db, $GLOBALS['wpdb']->prefix, 9001 ), $generation->blueprint );
	$sizes  = array_map( fn ( array $list ) => count( $list ) / 2, iterator_to_array( $reader->occurrences( 'oak' ), false ) );
	$posts  = array_column( all_occurrences( $reader, 'oak' ), 0 );

	expect( array_sum( $sizes ) )->toBe( 6000 )
		->and( max( $sizes ) )->toBeLessThanOrEqual( 501 )
		->and( count( $sizes ) )->toBeLessThan( 40 )
		->and( $posts )->toBe( array_merge( ...array_map( fn ( int $id ) => array( $id, $id ), range( 1, 3000 ) ) ) );
} );

it( 'takes any text that the database can store', function () {
	$generation = test_generation( 9001 );
	$this->storage->create( $generation );
	$words = array( '1911', '007', '٣٥٦', '東京', 'žluťoučký', str_repeat( 'ab', 32 ), '5.56/223', '𠮷野', "it's" );
	$this->storage->index( $generation )->apply( array( 4294967295 => 1 ), entries_of( array( 4294967295 => array( 'title' => implode( ' ', $words ) ) ) ) );
	$reader = new WpdbIndexReader( $this->db, new Tables( $this->db, $GLOBALS['wpdb']->prefix, 9001 ), $generation->blueprint );

	foreach ( array( '1911', '007', '٣٥٦', '東京', str_repeat( 'ab', 32 ), '5.56/223', '𠮷野', 'its' ) as $term ) {
		$found = all_occurrences( $reader, $term );
		expect( $found )->toHaveCount( $term === 'its' ? 0 : 1, $term );

		if ( $found ) {
			expect( $found[0][0] )->toBe( 4294967295 );
		}
	}
} );
