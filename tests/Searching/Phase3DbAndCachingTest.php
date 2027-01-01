<?php

use IkesFastSiteSearch\Administration\Infrastructure\CustomFields;
use IkesFastSiteSearch\Indexing\Domain\Blueprint;
use IkesFastSiteSearch\Indexing\Domain\Corpus;
use IkesFastSiteSearch\Indexing\Domain\Document;
use IkesFastSiteSearch\Indexing\Domain\Entry;
use IkesFastSiteSearch\Indexing\Infrastructure\Catalog;
use IkesFastSiteSearch\Indexing\Infrastructure\IndexTransaction;
use IkesFastSiteSearch\Indexing\Infrastructure\NearbyWords;
use IkesFastSiteSearch\Indexing\Infrastructure\Posting;
use IkesFastSiteSearch\Indexing\Infrastructure\Tables;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbDraft;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbIndex;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbIndexReader;
use IkesFastSiteSearch\Language\Domain\EnglishStemmer;
use IkesFastSiteSearch\Searching\Domain\Engine;
use IkesFastSiteSearch\Searching\Domain\Interpreter;
use IkesFastSiteSearch\Searching\Domain\SearchPhrase;
use IkesFastSiteSearch\Searching\Domain\Spelling;
use IkesFastSiteSearch\Searching\Domain\Synonyms;
use IkesFastSiteSearch\Searching\Infrastructure\IndexDictionary;
use IkesFastSiteSearch\Searching\Infrastructure\PostOrder;
use IkesFastSiteSearch\Searching\Infrastructure\QueryEligibility;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use IkesFastSiteSearch\Shared\Infrastructure\Lock;
use Tests\Fakes\SqliteWpdb;

function phase3_db(): array {
	$wpdb = new SqliteWpdb();
	$db   = new Database( $wpdb );
	$wpdb->query( "CREATE TABLE wp_options (option_name VARCHAR(191) PRIMARY KEY, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes')" );
	$wpdb->query( "CREATE TABLE wp_users (ID INTEGER PRIMARY KEY, display_name VARCHAR(250) NOT NULL DEFAULT '')" );
	$wpdb->query( "CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_author INTEGER NOT NULL DEFAULT 1, post_date DATETIME NOT NULL, post_modified DATETIME NOT NULL, post_title TEXT NOT NULL, post_content TEXT NOT NULL, post_excerpt TEXT NOT NULL DEFAULT '', post_status VARCHAR(20) NOT NULL, post_type VARCHAR(20) NOT NULL, post_password VARCHAR(255) NOT NULL DEFAULT '')" );
	$wpdb->query( "CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, meta_key VARCHAR(255) NOT NULL, meta_value LONGTEXT NOT NULL)" );
	$wpdb->query( "CREATE TABLE wp_term_relationships (object_id INTEGER NOT NULL, term_taxonomy_id INTEGER NOT NULL, term_order INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (object_id, term_taxonomy_id))" );
	$wpdb->query( "CREATE TABLE wp_term_taxonomy (term_taxonomy_id INTEGER PRIMARY KEY, term_id INTEGER NOT NULL, taxonomy VARCHAR(32) NOT NULL)" );
	$wpdb->query( "CREATE TABLE wp_terms (term_id INTEGER PRIMARY KEY, name VARCHAR(200) NOT NULL)" );
	$wpdb->reset_log();

	return array( $wpdb, $db );
}

it( 'range-partitions _nearby draft slices monotonically and eliminates REPLACE INTO statements', function () {
	[ $wpdb, $db ] = phase3_db();
	$lock          = new Lock( $db, 'wp_options', 'ikes_fast_site_search_lock' );
	expect( $lock->acquire() )->toBeTrue();

	$tables = new Tables( $db, 'wp_', 31 );
	$tables->create( defer_indexes: true );

	$draft     = new WpdbDraft( $db, $tables, new IndexTransaction( $db, $lock ), new EnglishStemmer() );
	$tokenizer = analysis()->tokenizer;

	for ( $i = 1; $i <= 80; $i++ ) {
		$draft->add(
			Entry::of(
				new Document( $i, 'post', 'publish', '2025-01-01 00:00:00', array( 'title' => "titanium lantern backpack merino ultralight word$i extra$i" ) ),
				$tokenizer
			)
		);
	}

	$draft->save( 80 );

	// Sort only the term slices first so the place slices (1000..1063) are sitting in _drafts for inspection.
	while ( true ) {
		$min = $db->value( 'SELECT MIN( slice ) FROM %i WHERE slice < 1000', array( $tables->drafts ) );

		if ( $min === null ) {
			break;
		}

		$sorted = $db->value( 'SELECT content FROM %i WHERE slice = 65533', array( $tables->drafts ) );

		if ( $sorted !== null && (int) $sorted >= (int) $min && $db->value( 'SELECT MIN( slice ) FROM %i WHERE slice > %d AND slice < 1000', array( $tables->drafts, (int) $sorted ) ) === null ) {
			break;
		}

		$draft->sort_next();
	}

	$place_rows = $db->rows( 'SELECT slice, content FROM %i WHERE slice >= 1000 AND slice < 65533 ORDER BY slice', array( $tables->drafts ) );
	expect( $place_rows )->not->toBeEmpty();

	$prev_max_place = -1;
	$by_slice       = array();

	foreach ( $place_rows as $row ) {
		$slice = (int) $row['slice'];
		$ints  = unpack( 'V*', (string) $row['content'] );

		for ( $i = 1, $end = count( $ints ); $i < $end; $i += 2 ) {
			$by_slice[ $slice ][] = $ints[ $i ];
		}
	}

	ksort( $by_slice, SORT_NUMERIC );

	foreach ( $by_slice as $slice => $places ) {
		$min_place = min( $places );
		$max_place = max( $places );
		expect( $min_place )->toBeGreaterThan( $prev_max_place );
		$prev_max_place = $max_place;
	}

	// Finish sorting all place slices and verify zero REPLACE INTO statements anywhere in build or incremental updates.
	$wpdb->reset_log();

	while ( $draft->sort_next() ) {
	}

	$index = new WpdbIndex( $db, $tables, new IndexTransaction( $db, $lock ), new EnglishStemmer() );
	$index->apply(
		array( 1 => 1, 2 => 1 ),
		array(
			Entry::of( new Document( 1, 'post', 'publish', '2025-02-01 00:00:00', array( 'title' => 'titanium lantern backpack merino ultralight word1 extra1' ) ), $tokenizer ),
			Entry::of( new Document( 2, 'post', 'publish', '2025-02-02 00:00:00', array( 'title' => 'titanium lantern backpack merino ultralight word2 extra2' ) ), $tokenizer ),
		)
	);

	$replaces = array_filter( $wpdb->log, fn ( string $sql ) => stripos( $sql, 'REPLACE INTO' ) !== false );
	$case_upd = array_filter( $wpdb->log, fn ( string $sql ) => str_contains( $sql, 'SET modified = CASE post_id' ) );

	expect( $replaces )->toBe( array() )
		->and( $case_upd )->toHaveCount( 1 )
		->and( NearbyWords::PLACES )->toBe( 1 << 18 );

	// Lock::release() marks expired in place with UPDATE rather than DELETE and immediately re-acquires.
	$wpdb->reset_log();
	$lock->release();
	expect( $wpdb->log[0] )->toContain( 'UPDATE' )
		->and( $wpdb->log[0] )->not->toContain( 'DELETE' )
		->and( $lock->acquire() )->toBeTrue();
	$lock->release();
} );

it( 'reads a long list part by part but no block twice, avoids single-block point-seek duplication, and covers 2-char prefixes', function () {
	[ $wpdb, $db ] = phase3_db();
	$lock          = new Lock( $db, 'wp_options', 'ikes_fast_site_search_lock' );
	expect( $lock->acquire() )->toBeTrue();

	$tables = new Tables( $db, 'wp_', 32 );
	$tables->create( defer_indexes: true );

	$bp        = new Blueprint( Tables::LAYOUT, 'en_US', 'test', new Corpus( array( 'post' ), array( 'publish' ), array(), array() ) );
	$tokenizer = analysis()->tokenizer;
	$draft     = new WpdbDraft( $db, $tables, new IndexTransaction( $db, $lock ), new EnglishStemmer() );
	$filler    = str_repeat( 'filler ', 70 );

	for ( $i = 0; $i < 2500; $i++ ) {
		$id = 100 + $i * 15;

		if ( $i >= 800 && $i < 815 ) {
			$title   = 'commonword targetword';
			$content = 'commonword targetword short';
		} else {
			$title   = 'plain heading';
			$content = $filler . 'commonword' . ( $i < 10 ? ' rareword' : '' );
		}

		$draft->add( Entry::of( new Document( $id, 'post', 'publish', '2025-01-01 00:00:00', array( 'title' => $title, 'content' => $content ) ), $tokenizer ) );
	}

	$draft->save( 2500 );
	while ( $draft->sort_next() ) {
	}

	// 1. 2-char prefix lookup selects only id, term, posts (100% covering on prefix_posts) and never selects stem.
	$reader = new WpdbIndexReader( $db, $tables, $bp, retain_postings: false );
	$wpdb->reset_log();
	$prefixed = $reader->terms_starting_with( 'co', 10 );

	expect( $prefixed[0]->text )->toBe( 'commonword' )
		->and( $wpdb->log[0] )->toContain( 'SELECT id, term, posts FROM' )
		->and( $wpdb->log[0] )->not->toContain( 'stem' );

	// 2. Single-block term (rareword, posts = 10 <= 500) skips 16-way LIMIT 1 point-seek duplication!
	$reader->terms_with_stems( array( 'rareword' ) );
	$wpdb->reset_log();
	$only_ten = array_fill_keys( range( 100, 235, 15 ), true );
	$reader->load( array( 'rareword' ), $only_ten );

	expect( $wpdb->log )->toHaveCount( 1 )
		->and( $wpdb->log[0] )->not->toContain( 'UNION ALL' )
		->and( $wpdb->log[0] )->not->toContain( 'LIMIT 1' );

	// 3. The 2,500 posts are in six blocks.
	$at_once = occurrences_in( ( new WpdbIndexReader( $db, $tables, $bp ) )->occurrences( array( 'commonword' ) ) );
	$in_part = array();
	$wpdb->reset_log();
	$parts = $reader->parts( array( 'commonword' ), 900 );

	foreach ( $parts as $part ) {
		array_push( $in_part, ...occurrences_in( $reader->occurrences( array( 'commonword' ), null, ...$part ) ) );
	}

	expect( $at_once )->toHaveCount( 2515 )
		->and( $in_part )->toBe( $at_once )
		->and( count( $parts ) )->toBeGreaterThan( 2 )
		->and( $wpdb->log )->toHaveCount( 1 + count( $parts ) );

	foreach ( array_slice( $wpdb->log, 2 ) as $sql ) {
		expect( $sql )->toContain( 'first_post > ' );
	}

	$lock->release();
} );

it( 'splits multi-type PostOrder::pull_by_date() into zero-filesort per-type UNION ALL branches', function () {
	[ $wpdb, $db ] = phase3_db();

	$types = array( 'post', 'page', 'product' );

	for ( $i = 1; $i <= 1500; $i++ ) {
		$type = $types[ $i % 3 ];
		$date = gmdate( 'Y-m-d H:i:s', 1_700_000_000 + intdiv( $i, 3 ) * 60 );
		$wpdb->query( sprintf( "INSERT INTO wp_posts (ID, post_date, post_modified, post_title, post_content, post_status, post_type) VALUES (%d, '%s', '%s', 'P%d', '', 'publish', '%s')", $i, $date, $date, $i, $type ) );
	}

	$where    = "AND wp_posts.post_type IN ('post', 'page', 'product') AND wp_posts.post_status = 'publish'";
	$order    = new PostOrder( $db, 'wp_posts', '', $where, '', 'wp_posts.post_date DESC' );
	$dense    = array_values( array_filter( range( 1, 1500 ), fn ( int $id ) => $id % 5 !== 0 ) );
	$expected = array_map( intval( ... ), $db->column( "SELECT ID FROM wp_posts WHERE 1 = 1 $where AND ID IN (" . implode( ',', $dense ) . ") ORDER BY wp_posts.post_date DESC, wp_posts.ID DESC" ) );

	$wpdb->reset_log();
	$page1  = $order->slice( $dense, 0, 10 );
	$page30 = $order->slice( $dense, 290, 10 );

	expect( $page1 )->toBe( array_slice( $expected, 0, 10 ) )
		->and( $page30 )->toBe( array_slice( $expected, 290, 10 ) )
		->and( $wpdb->log[0] )->toContain( 'UNION ALL' )
		->and( $wpdb->log[0] )->toContain( "post_type = 'product'" )
		->and( $wpdb->log[0] )->not->toContain( ' IN (' );
} );

it( 'primes joined QueryEligibility rows in one query, allowlists cacheable tables, and skips wp_posts join in CustomFields', function () {
	[ $wpdb, $db ] = phase3_db();

	for ( $i = 1; $i <= 5; $i++ ) {
		$wpdb->query( sprintf( "INSERT INTO wp_posts (ID, post_date, post_modified, post_title, post_content, post_status, post_type) VALUES (%d, '2025-01-0%d 00:00:00', '2025-01-0%d 00:00:00', 'Tent %d', 'Body %d', 'publish', 'product')", $i, $i, $i, $i, $i ) );
		$wpdb->query( sprintf( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (%d, 'material', 'Silnylon %d')", $i, $i ) );
	}

	// Post 2 matches TWO term_taxonomy_ids; among_with_rows() must still return it once in requested order!
	$wpdb->query( 'INSERT INTO wp_term_relationships (object_id, term_taxonomy_id) VALUES (2, 10), (2, 11), (4, 10)' );

	$join        = 'INNER JOIN wp_term_relationships ON (wp_posts.ID = wp_term_relationships.object_id)';
	$where       = "AND wp_term_relationships.term_taxonomy_id IN (10,11) AND wp_posts.post_type = 'product' AND wp_posts.post_status = 'publish'";
	$allowed     = array( 'wp_posts', 'wp_term_relationships', 'wp_term_taxonomy', 'wp_terms' );
	$eligibility = new QueryEligibility( $db, 'wp_posts', $join, $where, $allowed );

	$wpdb->reset_log();
	$rows = $eligibility->among_with_rows( array( 4, 2, 1 ) );

	expect( $eligibility->can_prime_posts() )->toBeTrue()
		->and( array_keys( $rows ) )->toBe( array( 4, 2 ) )
		->and( $rows[2]->post_title )->toBe( 'Tent 2' )
		->and( $wpdb->log )->toHaveCount( 1 )
		->and( $eligibility->uses_only_tables( $allowed ) )->toBeTrue();

	// Custom lookup tables (e.g. WooCommerce wc_product_meta_lookup) and postmeta must be rejected by uses_only_tables().
	$wc_elig   = new QueryEligibility( $db, 'wp_posts', 'INNER JOIN wp_wc_product_meta_lookup wc ON (wp_posts.ID = wc.product_id)', 'AND wc.min_price >= 50' );
	$meta_subq = new QueryEligibility( $db, 'wp_posts', '', 'AND wp_posts.ID NOT IN (SELECT post_id FROM wp_postmeta WHERE meta_key = \'hidden\')' );

	expect( $wc_elig->uses_only_tables( $allowed ) )->toBeFalse()
		->and( $meta_subq->uses_only_tables( $allowed ) )->toBeFalse();

	// An order can ask another table too. A word in quotes is no table.
	expect( $eligibility->uses_only_tables( $allowed, '( SELECT likes FROM wp_votes WHERE post_id = wp_posts.ID ) DESC' ) )->toBeFalse()
		->and( $eligibility->uses_only_tables( $allowed, "wp_posts.post_title = 'It\\'s from wp_votes' DESC" ) )->toBeTrue();

	// CustomFields::all() queries wp_postmeta directly without joining wp_posts.
	$cf = new CustomFields( $db, 'wp_posts', 'wp_postmeta' );
	$wpdb->reset_log();
	$found = $cf->all( array( 'product' ) );

	$meta_scan = array_values( array_filter( $wpdb->log, fn ( string $sql ) => str_contains( $sql, 'GROUP_CONCAT' ) ) );
	expect( $found )->toHaveCount( 1 )
		->and( $found[0]->name )->toBe( 'material' )
		->and( $meta_scan )->toHaveCount( 1 )
		->and( $meta_scan[0] )->not->toContain( 'wp_posts' );
} );

it( 'computes deterministic Engine::signature() and a Catalog::save() that writes only what has changed', function () {
	$syn1 = Synonyms::of( array( 'tent' => array( 'shelter' ) ), analysis()->tokenizer, analysis()->stemmer );
	$syn2 = Synonyms::of( array( 'tent' => array( 'bivy' ) ), analysis()->tokenizer, analysis()->stemmer );

	$e1 = new Engine( array( 'title' => 5.0, 'content' => 1.0 ), $syn1, array( 'the' ) );
	$e2 = new Engine( array( 'content' => 1.0, 'title' => 5.0 ), $syn1, array( 'the' ) );
	$e3 = new Engine( array( 'title' => 4.0, 'content' => 1.0 ), $syn1, array( 'the' ) );
	$e4 = new Engine( array( 'title' => 5.0, 'content' => 1.0 ), $syn2, array( 'the' ) );

	expect( $e1->signature() )->toBe( $e2->signature() )
		->and( $e1->signature() )->not->toBe( $e3->signature() )
		->and( $e1->signature() )->not->toBe( $e4->signature() );

	// It is read with one statement, and without a change only the index's revision is written.
	[ $wpdb, $db ] = phase3_db();
	$tables        = new Tables( $db, 'wp_', 33 );
	$tables->create();

	$wpdb->reset_log();
	$cat = new Catalog( $db, $tables );
	expect( $wpdb->log )->toHaveCount( 1 )
		->and( $wpdb->log[0] )->toContain( 'UNION ALL' );

	$wpdb->reset_log();
	$cat->save();
	expect( $wpdb->log )->toHaveCount( 1 );

	$f1 = $cat->field( 'title' );
	$f2 = $cat->field( 'content' );
	$k1 = $cat->kind( 'post', 'publish' );
	$cat->count( $k1, array( $f1 => 4, $f2 => 20 ), 1 );
	$cat->save();

	// Reload and touch ONLY field $f1: $f2 must not be rewritten.
	$cat2 = new Catalog( $db, $tables );
	$wpdb->reset_log();
	$cat2->count( $k1, array( $f1 => 3 ), 1 );
	$cat2->save();

	$field_writes = array_values( array_filter( $wpdb->log, fn ( string $sql ) => str_contains( $sql, $tables->fields ) ) );
	expect( $field_writes )->toHaveCount( 1 )
		->and( $field_writes[0] )->toContain( "'title'" )
		->and( $field_writes[0] )->not->toContain( "'content'" );
} );

it( 'batches stem and prefix _terms lookups into one UNION ALL, loads single-block terms completely, and does not cut a small site into parts', function () {
	[ $wpdb, $db ] = phase3_db();
	$lock          = new Lock( $db, 'wp_options', 'ikes_fast_site_search_lock' );
	expect( $lock->acquire() )->toBeTrue();

	$tables = new Tables( $db, 'wp_', 34 );
	$tables->create( defer_indexes: true );

	$bp        = new Blueprint( Tables::LAYOUT, 'en_US', 'test', new Corpus( array( 'post' ), array( 'publish' ), array(), array() ) );
	$analysis  = analysis();
	$tokenizer = $analysis->tokenizer;
	$draft     = new WpdbDraft( $db, $tables, new IndexTransaction( $db, $lock ), new EnglishStemmer() );

	for ( $i = 1; $i <= 40; $i++ ) {
		$title = match ( $i ) {
			1       => 'Alpine Tent TENT-042 Ultralight',
			2       => 'Copper Compass Camp Kit',
			default => "Waterproof Sleeping Bag Pack $i",
		};
		$body  = $i % 2 === 0
			? "Camping tent shelter tents tentage waterproof sleeping gear item $i"
			: "Backcountry cookset stove waterproof bag item $i";
		$draft->add( Entry::of( new Document( $i, 'post', 'publish', '2025-01-01 00:00:00', array( 'title' => $title, 'content' => $body ) ), $tokenizer ) );
	}

	$draft->save( 40 );
	while ( $draft->sort_next() ) {
	}

	// 1. Batched _terms prefetch: "tent", "TENT-042", and "co" each issue ONLY ONE _terms query via UNION ALL!
	foreach ( array( 'tent', 'TENT-042', 'co' ) as $query_text ) {
		$reader      = new WpdbIndexReader( $db, $tables, $bp );
		$interpreter = new Interpreter( new IndexDictionary( $reader ), $analysis->stemmer, new Spelling() );
		$phrase      = SearchPhrase::of( $tokenizer->words( $query_text ), $analysis->stemmer );

		$wpdb->reset_log();
		$clauses = $interpreter->read( $phrase, Synonyms::none() );

		$term_queries = array_values( array_filter( $wpdb->log, fn ( string $sql ) => str_contains( $sql, $tables->terms ) ) );
		expect( $clauses )->not->toBeEmpty()
			->and( $term_queries )->toHaveCount( 1 )
			->and( $term_queries[0] )->toContain( 'UNION ALL' );

		// Repeat lookups for the same stems/beginnings must hit in-memory cache with 0 SQL.
		$wpdb->reset_log();
		$interpreter->read( $phrase, Synonyms::none() );
		expect( $wpdb->log )->toBe( array() );
	}

	// 2. Single-block term loaded with > 16 candidate post IDs must fetch completely (no first_post <=, and 0 SQL on subsequent full load).
	$reader = new WpdbIndexReader( $db, $tables, $bp );
	$reader->terms_with_stems( array( 'waterproof' ) );
	$only_20 = array_fill_keys( range( 1, 20 ), true );

	$wpdb->reset_log();
	$reader->load( array( 'waterproof' ), $only_20 );
	expect( $wpdb->log )->toHaveCount( 1 )
		->and( $wpdb->log[0] )->not->toContain( 'first_post <=' );

	$wpdb->reset_log();
	$reader->load( array( 'waterproof' ) );
	expect( $wpdb->log )->toBe( array() );

	// 3. Nothing has to be read to know that.
	$wpdb->reset_log();
	expect( $reader->parts( array( 'waterproof' ), 500 ) )->toBe( array( array( 0, PHP_INT_MAX ) ) )
		->and( $wpdb->log )->toBe( array() );

	// 4. Direct bitfield occurrence() decoding matches Posting::from() bit-for-bit.
	$code = Posting::code( 3, 7, 12, 85 );
	$occ  = $reader->occurrence( $code );
	$post = Posting::from( $code );
	expect( $occ->kind )->toBe( $post->kind )
		->and( $occ->field )->toBe( $post->field )
		->and( $occ->frequency )->toBe( $post->frequency )
		->and( $occ->length )->toBe( $post->length );

	$lock->release();
} );
