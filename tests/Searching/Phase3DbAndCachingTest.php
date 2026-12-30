<?php

use FastSiteSearch\Administration\Infrastructure\CustomFields;
use FastSiteSearch\Indexing\Domain\Blueprint;
use FastSiteSearch\Indexing\Domain\Corpus;
use FastSiteSearch\Indexing\Domain\Document;
use FastSiteSearch\Indexing\Domain\Entry;
use FastSiteSearch\Indexing\Infrastructure\Catalog;
use FastSiteSearch\Indexing\Infrastructure\IndexCache;
use FastSiteSearch\Indexing\Infrastructure\IndexTransaction;
use FastSiteSearch\Indexing\Infrastructure\NearbyWords;
use FastSiteSearch\Indexing\Infrastructure\PostingBlock;
use FastSiteSearch\Indexing\Infrastructure\PostText;
use FastSiteSearch\Indexing\Infrastructure\Tables;
use FastSiteSearch\Indexing\Infrastructure\WpdbDocuments;
use FastSiteSearch\Indexing\Infrastructure\WpdbDraft;
use FastSiteSearch\Indexing\Infrastructure\WpdbIndex;
use FastSiteSearch\Indexing\Infrastructure\WpdbIndexReader;
use FastSiteSearch\Language\Domain\EnglishStemmer;
use FastSiteSearch\Searching\Domain\Breadth;
use FastSiteSearch\Searching\Domain\Clause;
use FastSiteSearch\Searching\Domain\Closeness;
use FastSiteSearch\Searching\Domain\Eligibility;
use FastSiteSearch\Searching\Domain\Engine;
use FastSiteSearch\Searching\Domain\KnownTerm;
use FastSiteSearch\Searching\Domain\Reading;
use FastSiteSearch\Searching\Domain\Relevance;
use FastSiteSearch\Searching\Domain\Requirement;
use FastSiteSearch\Searching\Domain\Synonyms;
use FastSiteSearch\Searching\Infrastructure\IndexOccurrences;
use FastSiteSearch\Searching\Infrastructure\KindCondition;
use FastSiteSearch\Searching\Infrastructure\PostOrder;
use FastSiteSearch\Searching\Infrastructure\QueryEligibility;
use FastSiteSearch\Shared\Infrastructure\Database;
use FastSiteSearch\Shared\Infrastructure\Lock;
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
	$lock          = new Lock( $db, 'wp_options', 'fast_site_search_lock' );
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

it( 'probes meta keys with LIMIT 1 and prefetches normal post rows in one pass while deferring oversized content', function () {
	[ $wpdb, $db ] = phase3_db();
	$wpdb->query( "INSERT INTO wp_users (ID, display_name) VALUES (1, 'Maya Lin')" );

	$huge = str_repeat( 'alpine ', 1500 ); // > 8192 bytes.

	for ( $i = 1; $i <= 5; $i++ ) {
		$body = $i === 3 ? $huge : "Compact post body $i";
		$wpdb->query( sprintf( "INSERT INTO wp_posts (ID, post_author, post_date, post_modified, post_title, post_content, post_status, post_type) VALUES (%d, 1, '2025-01-01 00:00:00', '2025-01-01 00:00:00', 'Item %d', '%s', 'publish', 'product')", $i, $i, $body ) );
		$wpdb->query( sprintf( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (%d, '_sku', 'SKU-%03d')", $i, $i ) );
	}

	$corpus = new Corpus( array( 'product' ), array( 'publish' ), array(), array( '_sku', 'nonexistent_key' ) );
	$docs   = new WpdbDocuments( $db, $wpdb, $corpus, new PostText( array() ) );

	$wpdb->reset_log();
	$ids  = $docs->after( 0, 10 );
	$read = iterator_to_array( $docs->read( $ids ) );

	expect( $ids )->toBe( array( 1, 2, 3, 4, 5 ) )
		->and( $read )->toHaveCount( 5 )
		->and( $read[2]->fields['content'] )->toBe( $huge )
		->and( $read[0]->fields['meta:_sku'] )->toBe( 'SKU-001' );

	// Meta-key probe must use LIMIT 1 UNION ALL, never SELECT DISTINCT meta_key.
	$distinct_meta = array_filter( $wpdb->log, fn ( string $sql ) => stripos( $sql, 'SELECT DISTINCT meta_key' ) !== false );
	$limit_meta    = array_filter( $wpdb->log, fn ( string $sql ) => str_contains( $sql, 'wp_postmeta' ) && str_contains( $sql, 'LIMIT 1' ) );
	// Only post #3 (> 8192 bytes) needed a follow-up post_content query; normal posts were not re-read.
	$body_fetches  = array_values( array_filter( $wpdb->log, fn ( string $sql ) => str_contains( $sql, 'SELECT ID, post_content FROM' ) ) );

	expect( $distinct_meta )->toBe( array() )
		->and( $limit_meta )->toHaveCount( 1 )
		->and( $body_fetches )->toHaveCount( 1 )
		->and( $body_fetches[0] )->toContain( 'ID IN (3)' );
} );

it( 'reads Layout 5 split summaries without fetching pruned BLOBs, avoids single-block point-seek duplication, and covers 2-char prefixes', function () {
	[ $wpdb, $db ] = phase3_db();
	$lock          = new Lock( $db, 'wp_options', 'fast_site_search_lock' );
	expect( $lock->acquire() )->toBeTrue();

	$tables = new Tables( $db, 'wp_', 32 );
	$tables->create( defer_indexes: true );

	$bp        = new Blueprint( Tables::LAYOUT, 'en_US', 'test', new Corpus( array( 'post' ), array( 'publish' ), array(), array() ) );
	$tokenizer = analysis()->tokenizer;
	$draft     = new WpdbDraft( $db, $tables, new IndexTransaction( $db, $lock ), new EnglishStemmer() );
	$filler    = str_repeat( 'filler ', 70 );

	// 2,500 posts (> SUMMARY_ONLY_POSTS = 2000) across 5 windows; high-scoring title matches live only in window 2.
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

	// 3. DB-level Block-Max WAND on large term (commonword, posts = 2500 > 2000) loads summaries ONLY first,
	//    then fetches postings BLOBs ONLY for competitive windows while matching exhaustive BM25F bit-for-bit!
	$wand_reader = new WpdbIndexReader( $db, $tables, $bp, retain_postings: true );
	$wand_reader->terms_with_stems( array( 'commonword' ) );
	$terms = array_column( $wand_reader->terms_with_stems( array( 'commonword' ) ), null, 'text' );

	$all_eligible = new class() implements Eligibility {
		public function allows( string $type, string $status ): bool {
			return true;
		}
		public function filter( array $scores ): array {
			return $scores;
		}
	};

	$engine = new Engine( array( 'title' => 10.0, 'content' => 1.0 ), Synonyms::none() );
	$req    = Requirement::of(
		array( new Clause( 'commonword', array( Reading::empty()->with( new KnownTerm( 'commonword', 'commonword', $terms['commonword']->posts ), Closeness::SAME ) ) ) ),
		$engine
	);

	$wpdb->reset_log();
	$wand = ( new Relevance( new IndexOccurrences( $wand_reader ), $engine, $all_eligible, 2500 ) )->rank( $req, Breadth::BEST_FIRST, top_k: 10, need_total: false );

	$summary_queries = array_values( array_filter( $wpdb->log, fn ( string $sql ) => str_contains( $sql, 'SELECT term_id, first_post, summary FROM' ) ) );
	$body_queries    = array_values( array_filter( $wpdb->log, fn ( string $sql ) => str_contains( $sql, 'SELECT term_id, first_post, postings FROM' ) ) );

	// Compare with exhaustive full scan.
	$ref_reader = new WpdbIndexReader( $db, $tables, $bp, retain_postings: true );
	$exact      = ( new Relevance( new IndexOccurrences( $ref_reader ), $engine, $all_eligible, 2500 ) )->rank( $req, Breadth::BEST_FIRST );

	expect( $wand->best( 0, 10 ) )->toBe( $exact->best( 0, 10 ) )
		->and( $summary_queries )->toHaveCount( 1 )
		->and( count( $body_queries ) )->toBeGreaterThanOrEqual( 1 )
		->and( count( $body_queries ) )->toBeLessThan( 4 );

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

it( 'computes deterministic Engine::signature() and dirty-only Catalog::save()', function () {
	$syn1 = Synonyms::of( array( 'tent' => array( 'shelter' ) ), analysis()->tokenizer, analysis()->stemmer );
	$syn2 = Synonyms::of( array( 'tent' => array( 'bivy' ) ), analysis()->tokenizer, analysis()->stemmer );

	$e1 = new Engine( array( 'title' => 5.0, 'content' => 1.0 ), $syn1, array( 'the' ) );
	$e2 = new Engine( array( 'content' => 1.0, 'title' => 5.0 ), $syn1, array( 'the' ) );
	$e3 = new Engine( array( 'title' => 4.0, 'content' => 1.0 ), $syn1, array( 'the' ) );
	$e4 = new Engine( array( 'title' => 5.0, 'content' => 1.0 ), $syn2, array( 'the' ) );

	expect( $e1->signature() )->toBe( $e2->signature() )
		->and( $e1->signature() )->not->toBe( $e3->signature() )
		->and( $e1->signature() )->not->toBe( $e4->signature() );

	// Catalog::save() loads in 1 UNION ALL query and writes nothing when nothing is dirty.
	[ $wpdb, $db ] = phase3_db();
	$tables        = new Tables( $db, 'wp_', 33 );
	$tables->create();

	$wpdb->reset_log();
	$cat = new Catalog( $db, $tables );
	expect( $wpdb->log )->toHaveCount( 1 )
		->and( $wpdb->log[0] )->toContain( 'UNION ALL' );

	$wpdb->reset_log();
	$cat->save();
	expect( $wpdb->log )->toBe( array() );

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
