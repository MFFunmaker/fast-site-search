<?php

/**
 * An index that was changed post by post is the same as one that was made at once, whatever happened in between.
 */

use IkesFastSiteSearch\Indexing\Application\Contracts\IndexReader;
use IkesFastSiteSearch\Indexing\Domain\Blueprint;
use IkesFastSiteSearch\Indexing\Domain\Corpus;
use IkesFastSiteSearch\Indexing\Domain\Document;
use IkesFastSiteSearch\Indexing\Domain\Entry;
use IkesFastSiteSearch\Indexing\Domain\Generation;
use IkesFastSiteSearch\Indexing\Infrastructure\Tables;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbIndexReader;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbStorage;
use IkesFastSiteSearch\Language\Domain\EnglishStemmer;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use IkesFastSiteSearch\Shared\Infrastructure\DatabaseError;
use IkesFastSiteSearch\Shared\Infrastructure\LostLock;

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
	return occurrences_in( $reader->occurrences( array( $term ) ) );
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

	foreach ( array( 'terms', 'postings', 'words', 'posts' ) as $table ) {
		expect( $this->db->value( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->prefix}ikes_fast_site_search_9001_$table" ) )->toBe( '0' );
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
	$sizes  = array_map( fn ( array $list ) => count( $list[1] ), iterator_to_array( $reader->occurrences( array( 'oak' ) ), false ) );
	$posts  = array_column( all_occurrences( $reader, 'oak' ), 0 );

	expect( array_sum( $sizes ) )->toBe( 6000 )
		->and( max( $sizes ) )->toBeLessThanOrEqual( 501 )
		->and( count( $sizes ) )->toBeLessThan( 40 )
		->and( $posts )->toBe( array_merge( ...array_map( fn ( int $id ) => array( $id, $id ), range( 1, 3000 ) ) ) );
} );

/**
 * @param iterable<int|string, array{int, array<int, int>, array<int, int>, array<int, int>}> $lists As the index gives them.
 *
 * @return string The posts in them, such as "1-300, 512".
 */
function posts_in( iterable $lists ): string {
	return as_ranges( array_column( occurrences_in( $lists ), 0 ) );
}

/**
 * @param list<int> $ids
 */
function as_ranges( array $ids ): string {
	$ranges = array();

	foreach ( $ids as $i => $id ) {
		if ( $i > 0 && $id === $ids[ $i - 1 ] + 1 ) {
			$ranges[ array_key_last( $ranges ) ][1] = $id;
		} else {
			$ranges[] = array( $id, $id );
		}
	}

	return implode( ', ', array_map( fn ( array $range ) => implode( '-', array_unique( $range ) ), $ranges ) );
}

it( 'has the right posts of a common word, whichever of them come and go', function ( bool $keeps_all ) {
	$generation = test_generation( 9001 );
	$this->storage->create( $generation );
	$index  = $this->storage->index( $generation );
	$tables = new Tables( $this->db, $GLOBALS['wpdb']->prefix, 9001 );
	$reader = fn () => new WpdbIndexReader( $this->db, $tables, $generation->blueprint, $keeps_all );
	$right  = array();
	$steps  = array(
		'the first posts'                => array( 1, 2400, true ),
		'the oldest are deleted'         => array( 1, 1100, false ),
		'some of these come back'        => array( 200, 300, true ),
		'many in the middle are deleted' => array( 1400, 2000, false ),
		'there are new ones'             => array( 2401, 3300, true ),
		'the oldest are deleted again'   => array( 1, 1300, false ),
		'the newest are deleted'         => array( 2100, 3300, false ),
		'all are deleted'                => array( 1, 3300, false ),
		'there are new ones once more'   => array( 5000, 6200, true ),
	);

	foreach ( $steps as $step => [ $first, $last, $is_there ] ) {
		foreach ( array_chunk( range( $first, $last ), 400 ) as $ids ) {
			$index->apply( array_fill_keys( $ids, 1 ), $is_there ? entries_of( array_fill_keys( $ids, array( 'title' => 'oak' ) ) ) : array() );
			$right = $is_there ? $right + array_flip( $ids ) : array_diff_key( $right, array_flip( $ids ) );
		}

		ksort( $right );
		$all = array_keys( $right );
		expect( posts_in( $reader()->occurrences( array( 'oak' ) ) ) )->toBe( as_ranges( $all ), "All at once, after: $step" );

		$one   = $reader();
		$found = array();

		foreach ( $one->parts( array( 'oak' ), 600 ) as $part ) {
			array_push( $found, ...iterator_to_array( $one->occurrences( array( 'oak' ), null, ...$part ), false ) );
		}

		expect( posts_in( $found ) )->toBe( as_ranges( $all ), "Part by part, after: $step" );

		// For a few posts only some blocks are read. One of these posts is not there.
		$some  = array( ...array_slice( $all, 0, 3 ), ...array_slice( $all, -3 ) );
		$found = array_column( occurrences_in( $reader()->occurrences( array( 'oak' ), array_fill_keys( array( ...$some, 150 ), true ) ) ), 0 );
		expect( as_ranges( array_values( array_intersect( $some, $found ) ) ) )->toBe( as_ranges( $some ), "A few of them, after: $step" );
	}
} )->with( array( 'a reader that keeps what it has read' => true, 'one that does not' => false ) );

it( 'gives the posts of any range, whatever was read before', function ( bool $keeps_all ) {
	$generation = test_generation( 9001 );
	$this->storage->create( $generation );
	$index = $this->storage->index( $generation );

	foreach ( array_chunk( range( 1, 4000 ), 400 ) as $ids ) {
		$index->apply( array_fill_keys( $ids, 1 ), entries_of( array_fill_keys( $ids, array( 'title' => 'oak' ) ) ) );
	}

	$reader = new WpdbIndexReader( $this->db, new Tables( $this->db, $GLOBALS['wpdb']->prefix, 9001 ), $generation->blueprint, $keeps_all );

	foreach ( array( array( 1, 1700 ), array( 700, 2600 ), array( 2500, 2550 ), array( 600, 900 ), array( 0, 3100 ), array( 3101, PHP_INT_MAX ), array( 1, 4000 ) ) as [ $first, $last ] ) {
		expect( posts_in( $reader->occurrences( array( 'oak' ), null, $first, $last ) ) )->toBe( max( 1, $first ) . '-' . min( 4000, $last ), "From $first to $last" );
	}
} )->with( array( 'a reader that keeps what it has read' => true, 'one that does not' => false ) );

it( 'keeps what it has read in memory only when it is asked to', function ( bool $keeps_all ) {
	$generation = test_generation( 9001 );
	$this->storage->create( $generation );
	$index = $this->storage->index( $generation );

	foreach ( array_chunk( range( 1, 3000 ), 500 ) as $ids ) {
		$index->apply( array_fill_keys( $ids, 1 ), entries_of( array_fill_keys( $ids, array( 'title' => 'oak' ) ) ) );
	}

	$reader = new WpdbIndexReader( $this->db, new Tables( $this->db, $GLOBALS['wpdb']->prefix, 9001 ), $generation->blueprint, $keeps_all );
	$read   = fn ( int $first, int $last ) => count( own_statements( fn () => posts_in( $reader->occurrences( array( 'oak' ), null, $first, $last ) ) ) );
	$read( 0, 1200 );

	expect( $read( 1201, 2400 ) )->toBe( 1 )
		->and( $read( 0, 1200 ) )->toBe( $keeps_all ? 0 : 1 );

	$read( 0, 3000 );
	$reader->release();
	expect( $read( 0, 3000 ) )->toBe( $keeps_all ? 0 : 1 );
} )->with( array( 'a reader that keeps what it has read' => true, 'one that does not' => false ) );

it( 'gives no post twice when somebody else splits a block between two ranges', function ( bool $keeps_all, bool $is_for_some ) {
	$generation = test_generation( 9001 );
	$this->storage->create( $generation );
	$index = $this->storage->index( $generation );
	$add   = fn ( array $ids ) => $index->apply( array_fill_keys( $ids, 1 ), entries_of( array_fill_keys( $ids, array( 'title' => 'oak' ) ) ) );
	$add( range( 1, 799, 2 ) );
	$add( range( 801, 999, 2 ) );

	$reader = new WpdbIndexReader( $this->db, new Tables( $this->db, $GLOBALS['wpdb']->prefix, 9001 ), $generation->blueprint, $keeps_all );
	$only   = $is_for_some ? array_fill_keys( range( 1, 999, 2 ), true ) : null;
	$posts  = fn ( int $first, int $last ) => array_column( occurrences_in( $reader->occurrences( array( 'oak' ), $only, $first, $last ) ), 0 );
	$before = array_filter( $posts( 0, 500 ), fn ( int $id ) => $id <= 500 );
	$add( range( 2, 400, 2 ) );

	expect( $before )->toBe( range( 1, 499, 2 ) )
		->and( array_values( array_filter( $posts( 501, PHP_INT_MAX ), fn ( int $id ) => $id > 500 ) ) )->toBe( range( 501, 999, 2 ) );
} )->with( array( 'a reader that keeps what it has read' => true, 'one that does not' => false ) )->with( array( 'for all posts' => false, 'for those that are ranked already' => true ) );

it( 'reads again what it could not read before', function ( string $statement, ?array $only, string $right ) {
	$generation = test_generation( 9001 );
	$this->storage->create( $generation );
	$index = $this->storage->index( $generation );

	foreach ( array_chunk( range( 1, 1200 ), 400 ) as $ids ) {
		$index->apply( array_fill_keys( $ids, 1 ), entries_of( array_fill_keys( $ids, array( 'title' => 'oak' ) ) ) );
	}

	$reader = new WpdbIndexReader( $this->db, new Tables( $this->db, $GLOBALS['wpdb']->prefix, 9001 ), $generation->blueprint, false );
	$read   = fn () => posts_in( $reader->occurrences( array( 'oak' ), $only ) );

	while_failing( $statement, fn () => expect( $read )->toThrow( DatabaseError::class ) );
	expect( $read() )->toBe( $right );
} )->with( array(
	'which words there are'  => array( '/SELECT first, terms/', null, '1-1200' ),
	'where they are'         => array( '/SELECT term_id, first_post, postings/', null, '1-1200' ),
	'whether a few have one' => array( '/SELECT term_id, first_post, postings/', array( 3 => true, 1100 => true ), '1-500, 1001-1200' ),
) );

it( 'keeps the note of a post that is saved once more while it is indexed', function () {
	$generation = test_generation( 9001 );
	$this->storage->create( $generation );
	$changes = "{$GLOBALS['wpdb']->prefix}ikes_fast_site_search_9001_changes";
	$this->db->run( "INSERT INTO $changes (post_id, revision) VALUES (5, 1), (6, 1)" );
	$other    = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	$is_saved = false;

	with_filter(
		'query',
		function ( string $sql ) use ( $other, $changes, &$is_saved ): string {
			if ( ! $is_saved && preg_match( '/^(?:INSERT|REPLACE) .*_9001_posts/', $sql ) ) {
				$is_saved = true;
				$other->query( "INSERT INTO $changes (post_id, revision) VALUES (5, 2), (7, 2) ON DUPLICATE KEY UPDATE revision = VALUES( revision )" );
			}

			return $sql;
		},
		fn () => $this->storage->index( $generation )->apply( array( 5 => 1, 6 => 1 ), entries_of( array( 5 => array( 'title' => 'Oak' ), 6 => array( 'title' => 'Oak' ) ) ) )
	);

	$reader = new WpdbIndexReader( $this->db, new Tables( $this->db, $GLOBALS['wpdb']->prefix, 9001 ), $generation->blueprint );
	expect( $is_saved )->toBeTrue()
		->and( all_occurrences( $reader, 'oak' ) )->toHaveCount( 2 )
		->and( $this->db->column( "SELECT post_id FROM $changes ORDER BY post_id" ) )->toBe( array( '5', '7' ) );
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

it( 'keeps words as they are, whatever character set the connection has', function ( string $charset, bool $is_new ) {
	$generation = test_generation( 9001 );
	$long       = 'превысокомногорассмотрительствующий';
	$field      = str_repeat( 'ß', 150 );
	$entries    = entries_of( array( 5 => array( $field => "Пшеница $long žluťoučký" ) ) );
	$this->storage->create( $generation );

	try {
		mysqli_set_charset( $GLOBALS['wpdb']->dbh, $charset );

		if ( $is_new ) {
			$draft = $this->storage->draft( $generation );
			array_map( $draft->add( ... ), $entries );
			$draft->save( 1 );

			while ( $draft->sort_next() ) {
				continue;
			}
		} else {
			$this->storage->index( $generation )->apply( array( 5 => 1 ), $entries );
		}

		$reader = new WpdbIndexReader( $this->db, new Tables( $this->db, $GLOBALS['wpdb']->prefix, 9001 ), $generation->blueprint );
		$texts  = fn ( string $beginning ) => array_column( $reader->terms_starting_with( $beginning, 10 ), 'text' );

		expect( all_occurrences( $reader, $long ) )->toHaveCount( 1 )
			->and( $texts( 'пш' ) )->toBe( array( 'пшеница' ) )
			->and( $texts( 'пше' ) )->toBe( array( 'пшеница' ) )
			->and( $texts( 'žl' ) )->toHaveCount( 1 )
			->and( array_column( $reader->terms_near( 'пшенца', 1 ), 'text' ) )->toBe( array( 'пшеница' ) )
			->and( array_column( $reader->fields(), 'name' ) )->toBe( array( $field ) );
	} finally {
		mysqli_set_charset( $GLOBALS['wpdb']->dbh, $GLOBALS['wpdb']->charset );
	}
} )->with( array( 'latin1', 'utf8', 'utf8mb4' ) )->with( array( 'a changed index' => false, 'a new index' => true ) );

it( 'reads normal posts in one pass, and only very long ones on their own', function () {
	$long = trim( str_repeat( 'alpine ', 1500 ) );
	$ids  = array();

	foreach ( array( 'Compact stove', 'Merino socks', $long, 'Camp lantern' ) as $i => $content ) {
		$ids[] = $id = wp_insert_post( array( 'post_title' => "Item $i", 'post_content' => $content, 'post_status' => 'publish' ) );
		update_post_meta( $id, 'material', "Silnylon $i" );
	}

	$db        = new Database( $GLOBALS['wpdb'] );
	$corpus    = new Corpus( array( 'post' ), array( 'publish' ), array(), array( 'material', 'no_such_key' ) );
	$storage   = new WpdbStorage( $db, $GLOBALS['wpdb'], index_lock( $db ), fn () => new EnglishStemmer() );
	$documents = $storage->documents( new Generation( 9001, new Blueprint( Tables::LAYOUT, 'en_US', 'test', $corpus ) ) );
	$log       = array();
	$listen    = function ( string $sql ) use ( &$log ) {
		$log[] = $sql;

		return $sql;
	};

	[ $after, $read ] = with_filter(
		'query',
		$listen,
		function () use ( $documents, $ids ) {
			$after = $documents->after( $ids[0] - 1, 10 );

			return array( $after, iterator_to_array( $documents->read( $after ), false ) );
		}
	);

	expect( $after )->toBe( $ids )
		->and( array_column( $read, 'post_id' ) )->toBe( $ids )
		->and( $read[2]->fields['content'] )->toBe( $long )
		->and( $read[3]->fields['content'] )->toBe( 'Camp lantern' )
		->and( $read[0]->fields['meta:material'] )->toBe( 'Silnylon 0' );

	$with = fn ( string ...$parts ) => array_values( array_filter( $log, fn ( string $sql ) => ! array_filter( $parts, fn ( string $part ) => ! str_contains( $sql, $part ) ) ) );

	// Whether a custom field is used at all is seen from one row of it, not from all of them.
	expect( $with( 'DISTINCT meta_key' ) )->toBe( array() )
		->and( $with( $GLOBALS['wpdb']->postmeta, 'LIMIT 1' ) )->toHaveCount( 1 )
		->and( $with( 'SELECT ID, LEFT( p.post_content' ) )->toHaveCount( 1 )
		->and( $with( 'SELECT ID, LEFT( p.post_content' )[0] )->toContain( "ID IN ($ids[2])" );
} );

it( 'writes rows past WordPress, unless somebody listens to its statements', function () {
	global $wpdb;
	$db = new Database( $wpdb );
	$db->run( 'CREATE TEMPORARY TABLE some_rows ( id INT, name VARCHAR(40), content MEDIUMBLOB ) CHARACTER SET utf8mb4' );

	$write = function ( int $first ) use ( $db, $wpdb ): int {
		$rows = array(
			array( $first, "100 % \"Möbel\" it's \\", "\0\1\xff\xfe % %s ' \\" ),
			array( $first + 1, '', '' ),
			array( $first + 2, '木', random_bytes( 300_000 ) ),
		);

		$before = $wpdb->num_queries;
		$db->insert( 'INSERT INTO %i (id, name, content)', array( 'some_rows' ), '(%d,%s,%b)', $rows );
		$statements = $wpdb->num_queries - $before;
		$written    = $db->rows( 'SELECT * FROM some_rows WHERE id >= %d ORDER BY id', array( $first ) );

		expect( array_map( fn ( array $row ) => array( (int) $row['id'], $row['name'], $row['content'] ), $written ) )->toBe( $rows );

		return $statements;
	};

	$heard  = array();
	$listen = function ( string $sql ) use ( &$heard ): string {
		$heard[] = $sql;

		return $sql;
	};

	expect( $write( 1 ) )->toBe( 0 );

	// Another plugin may have a connection of its own. For that one WordPress listens too, but only for its own percent signs.
	$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	$other->placeholder_escape();
	expect( has_filter( 'query', array( $other, 'remove_placeholder_escape' ) ) )->toBe( 0 )
		->and( $write( 5 ) )->toBe( 0 );
	remove_filter( 'query', array( $other, 'remove_placeholder_escape' ), 0 );
	$other->close();

	with_filter( 'query', $listen, fn () => $write( 11 ) );
	expect( preg_grep( '/^INSERT INTO `some_rows`/', $heard ) )->toHaveCount( 1 );
} );

it( 'makes the same index where long statements are thrown away', function ( string $remark ) {
	mt_srand( 11 );
	$texts = array();

	foreach ( range( 1, 1300 ) as $id ) {
		$texts[ $id ] = array( 'title' => "oak $id", 'content' => some_text( 40 ) . ( $id % 100 ? '' : ' ' . implode( ' ', array_map( fn ( int $i ) => "столярный$i", range( 1, 900 ) ) ) ) );
	}

	$old  = entries_of( $texts );
	$work = function ( int $number ) use ( $old ): array {
		$generation = test_generation( $number );
		$this->storage->create( $generation );
		$index = $this->storage->index( $generation );

		foreach ( array_chunk( $old, 400 ) as $entries ) {
			$index->apply( array_fill_keys( array_column( $entries, 'post_id' ), 1 ), $entries );
		}

		// Old posts change, in the middle of the words that are in many.
		mt_srand( 12 );
		$ids = range( 3, 1300, 4 );
		$index->apply( array_fill_keys( $ids, 1 ), entries_of( array_combine( $ids, array_map( fn ( int $id ) => array( 'title' => "elm $id", 'content' => some_text( 50 ) ), $ids ) ) ) );
		$index->apply( array( 8 => 1, 12 => 1, 700 => 1 ), array() );

		return contents( $this->db, $number );
	};

	$usual                  = $work( 9001 );
	[ $same, $thrown_away ] = without_long_selects( fn () => $work( 9002 ), $remark );

	expect( $thrown_away )->toBe( array() )->and( $same === $usual )->toBeTrue();
} )->with( array( 'on the web' => '/* From somewhere */', 'on the command line' => '' ) );

it( 'never takes the rows of another statement', function ( string $remark ) {
	$long = 'SELECT 2 /*' . str_repeat( 'x', 17_000 ) . '*/';

	without_long_selects(
		function () use ( $long ) {
			expect( $this->db->value( 'SELECT 1' ) )->toBe( '1' )
				->and( fn () => $this->db->rows( $long ) )->toThrow( DatabaseError::class )
				->and( $this->db->value( 'SELECT 1' ) )->toBe( '1' )
				->and( fn () => $this->db->column( $long ) )->toThrow( DatabaseError::class )
				->and( $this->db->column( 'SELECT 1 FROM DUAL WHERE 1 = 0' ) )->toBe( array() )
				->and( $this->db->accepts( $long ) )->toBeFalse();
		},
		$remark
	);

	expect( $this->db->value( $long ) )->toBe( '2' )->and( $this->db->accepts( $long ) )->toBeTrue();
} )->with( array( 'on the web' => '/* From somewhere */', 'on the command line' => '' ) );

it( 'goes on after the server has ended the connection', function () {
	$this->storage->create( test_generation( 9001 ) );
	$table = ( new Tables( $this->db, $GLOBALS['wpdb']->prefix, 9001 ) )->changes;
	$other = new Database( another_connection() );
	$posts = fn () => $this->db->column( 'SELECT post_id FROM %i ORDER BY post_id', array( $table ) );
	$idle  = function () use ( $other ): void {
		$other->run( 'KILL %d', array( (int) $this->db->value( 'SELECT CONNECTION_ID()' ) ) );
		( new ReflectionProperty( Database::class, 'last_used' ) )->setValue( null, 0.0 );
	};

	$idle();
	expect( $this->db->value( 'SELECT 7' ) )->toBe( '7' );
	$idle();
	$this->db->insert( 'INSERT INTO %i (post_id, revision)', array( $table ), '(%d,%d)', array( array( 1, 1 ), array( 2, 1 ) ) );
	expect( $posts() )->toBe( array( '1', '2' ) );

	// What was done in a transaction is lost with the connection, so nothing may go on as if it weren't.
	$work = function () use ( $idle, $table ) {
		$this->db->run( 'DELETE FROM %i WHERE post_id = 1', array( $table ) );
		$idle();
		$this->db->value( 'SELECT 7' );
	};
	expect( fn () => $this->db->transaction( $work ) )->toThrow( DatabaseError::class )->and( $posts() )->toBe( array( '1', '2' ) );
} );

it( 'never makes an index in the place of another', function () {
	$generation = test_generation( 9001 );
	$this->storage->create( $generation );
	$this->storage->index( $generation )->apply( array( 1 => 1 ), entries_of( array( 1 => array( 'title' => 'Oak cabinet' ) ) ) );
	expect( $this->storage->highest() )->toBe( 9001 );

	// A process that comes back late knows nothing of it.
	expect( fn () => while_failing( '/^no statement/', fn () => $this->storage->create( $generation ) ) )->toThrow( DatabaseError::class )
		->and( $this->storage->index( $generation )->posts() )->toBe( 1 );
} );

it( 'makes and deletes no index after another process has taken over', function () {
	$generation = test_generation( 9001 );
	$this->storage->create( $generation );
	$GLOBALS['wpdb']->query( "UPDATE {$GLOBALS['wpdb']->options} SET option_value = '99999999999-other-1' WHERE option_name = 'ikes_fast_site_search_lock'" );

	try {
		expect( fn () => $this->storage->clean_up( array() ) )->toThrow( LostLock::class )
			->and( $this->storage->has( $generation ) )->toBeTrue()
			->and( fn () => $this->storage->create( test_generation( 9002 ) ) )->toThrow( LostLock::class )
			->and( $this->storage->has( test_generation( 9002 ) ) )->toBeFalse();
	} finally {
		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name = 'ikes_fast_site_search_lock'" );
	}
} );

it( 'needs little memory to change long posts that are small as the index has them', function ( array $numbers, array $after, int $most_memory ) {
	$generation = test_generation( 9001 );
	$this->storage->create( $generation );
	$index = $this->storage->index( $generation );
	$of    = fn ( int $number, int $many ) => array( 'content' => implode( ' ', array_map( fn ( int $i ) => 'sku' . ( 100_000 + $number + $i ), range( 1, $many ) ) ) );
	$start = 0;

	foreach ( $numbers as $i => $many ) {
		$index->apply( array( $i + 1 => 1 ), entries_of( array( $i + 1 => $of( $start, $many ) ) ) );
		$start += $many;
	}

	$index->apply( array( 100 => 1 ), entries_of( array( 100 => array( 'content' => 'oak' ) ) ) );
	$entries = entries_of( array_map( fn ( int $many ) => $of( 500_000, $many ), $after ) );
	gc_collect_cycles();
	memory_reset_peak_usage();
	$before = memory_get_usage();
	$index->apply( array_fill_keys( range( 1, count( $numbers ) ), 1 ), $entries );

	expect( memory_get_peak_usage() - $before )->toBeLessThan( $most_memory )
		->and( $index->posts() )->toBe( 1 + count( $after ) )
		->and( count( contents( $this->db, 9001 )[2] ) )->toBe( 1 + array_sum( $after ) );
} )->with( array(
	'many that are gone'           => array( array_fill( 0, 20, 4000 ), array(), 32_000_000 ),
	'one of them is very long'     => array( array( 19_000, 40_000 ), array(), 32_000_000 ),
	'one that has only other ones' => array( array( 50_000 ), array( 1 => 50_000 ), 56_000_000 ),
) );

it( 'takes many long posts out in several steps', function () {
	mt_srand( 7 );
	$generation = test_generation( 9001 );
	$this->storage->create( $generation );
	$index = $this->storage->index( $generation );
	$words = fn () => implode( ' ', array_map( fn () => substr( strtr( md5( (string) mt_rand() ), '0123456789', 'ghijklmnop' ), 0, 9 ), range( 1, 9000 ) ) );

	foreach ( range( 1, 8 ) as $id ) {
		$index->apply( array( $id => 1 ), entries_of( array( $id => array( 'content' => $words() ) ) ) );
	}

	$index->apply( array( 9 => 1 ), entries_of( array( 9 => array( 'content' => 'oak' ) ) ) );
	$steps = 0;
	with_filter(
		'query',
		function ( string $sql ) use ( &$steps ) {
			$steps += $sql === 'START TRANSACTION' ? 1 : 0;
			return $sql;
		},
		fn () => $index->apply( array_fill_keys( range( 1, 8 ), 1 ), array() )
	);

	expect( $steps )->toBeGreaterThan( 1 )
		->and( $index->posts() )->toBe( 1 )
		->and( array_keys( contents( $this->db, 9001 )[2] ) )->toBe( array( 'term oak' ) );
} );
