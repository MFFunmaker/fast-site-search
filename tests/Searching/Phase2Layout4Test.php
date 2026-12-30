<?php

use FastSiteSearch\Indexing\Domain\Blueprint;
use FastSiteSearch\Indexing\Domain\Corpus;
use FastSiteSearch\Indexing\Domain\Document;
use FastSiteSearch\Indexing\Domain\Entry;
use FastSiteSearch\Indexing\Domain\Posting;
use FastSiteSearch\Indexing\Infrastructure\IndexTransaction;
use FastSiteSearch\Indexing\Infrastructure\NearbyWords;
use FastSiteSearch\Indexing\Infrastructure\PostingBlock;
use FastSiteSearch\Indexing\Infrastructure\Tables;
use FastSiteSearch\Indexing\Infrastructure\WpdbDraft;
use FastSiteSearch\Indexing\Infrastructure\WpdbIndexReader;
use FastSiteSearch\Language\Domain\EnglishStemmer;
use FastSiteSearch\Searching\Domain\Breadth;
use FastSiteSearch\Searching\Domain\Clause;
use FastSiteSearch\Searching\Domain\Closeness;
use FastSiteSearch\Searching\Domain\Eligibility;
use FastSiteSearch\Searching\Domain\Engine;
use FastSiteSearch\Searching\Domain\KnownTerm;
use FastSiteSearch\Searching\Domain\Occurrence;
use FastSiteSearch\Searching\Domain\Occurrences;
use FastSiteSearch\Searching\Domain\Reading;
use FastSiteSearch\Searching\Domain\Relevance;
use FastSiteSearch\Searching\Domain\Requirement;
use FastSiteSearch\Searching\Domain\Synonyms;
use FastSiteSearch\Searching\Infrastructure\IndexOccurrences;
use FastSiteSearch\Shared\Infrastructure\Database;
use FastSiteSearch\Shared\Infrastructure\Lock;
use Tests\Fakes\SqliteWpdb;

it( 'compresses SoA delta posting blocks, preserves 32-bit max IDs, and bounds Engine::value() soundly', function () {
	// Realistic 500-posting block with title + content occurrences.
	$pairs = '';
	$ids   = array();

	for ( $i = 1; $i <= 500; $i++ ) {
		$id     = $i * 3;
		$field  = $i % 10 === 0 ? 1 : 2;
		$freq   = $i % 25 === 0 ? 4 : 1;
		$length = $field === 1 ? 8 : 180;
		$code   = Posting::code( 0, $field, $freq, $length );
		$pairs .= pack( 'VV', $id, $code );
		$ids[]  = array( $id, $code );
	}

	$encoded = PostingBlock::encode( $pairs );
	expect( strlen( $encoded ) )->toBeLessThan( (int) ( strlen( $pairs ) / 2.5 ) )
		->and( PostingBlock::decode_raw_pairs( $encoded ) )->toBe( $pairs );

	$summary = PostingBlock::summary( $encoded );
	expect( $summary->first_post )->toBe( 3 )
		->and( $summary->last_post )->toBe( 1500 )
		->and( PostingBlock::bounds( $encoded ) )->toBe( array( 3, 1500 ) );

	// Verify Engine::max_value() is ALWAYS >= exact Engine::value() across diverse weights and average lengths.
	$syn = Synonyms::of( array(), analysis()->tokenizer, analysis()->stemmer );

	foreach ( array( 1.0, 12.0, 180.0, 4000.0 ) as $avg ) {
		$engine = new Engine( array( 'title' => 5.0, 'content' => 1.0 ), $syn );

		foreach ( $ids as [ , $code ] ) {
			$p      = Posting::from( $code );
			$fname  = $p->field === 1 ? 'title' : 'content';
			$exact  = $engine->value( new Occurrence( 'post', 'publish', $fname, $p->frequency, $p->length, $avg ) );
			$bounds = $summary->field_max[ $p->field ];
			$upper  = $engine->max_value( $fname, $avg, $bounds[0], $bounds[1] );

			expect( $upper * 1.00001 )->toBeGreaterThanOrEqual( $exact );
		}
	}

	// Edge case: 32-bit max post ID 4,294,967,295 alongside ID 1.
	$edge_pairs = pack( 'VVVV', 1, Posting::code( 0, 1, 1, 5 ), 4294967295, Posting::code( 0, 1, 2, 10 ) );
	$edge_blob  = PostingBlock::encode( $edge_pairs );
	expect( PostingBlock::bounds( $edge_blob ) )->toBe( array( 1, 4294967295 ) )
		->and( PostingBlock::decode_raw_pairs( $edge_blob ) )->toBe( $edge_pairs );
} );

it( 'packs 4-byte NearbyWords entries, builds deferred indexes once, and serves 2-char prefixes via prefix_posts', function () {
	// Verify 26-bit term_id + 6-bit length encoding boundaries.
	$packed_max = NearbyWords::encode( NearbyWords::MAX_TERM_ID, str_repeat( 'a', 64 ) );
	expect( $packed_max >> 6 )->toBe( NearbyWords::MAX_TERM_ID )
		->and( ( $packed_max & 63 ) + 1 )->toBe( 64 );

	$packed_utf8 = NearbyWords::encode( 42, 'žluťoučký' );
	expect( $packed_utf8 >> 6 )->toBe( 42 )
		->and( ( $packed_utf8 & 63 ) + 1 )->toBe( 9 );

	expect( fn () => NearbyWords::encode( NearbyWords::MAX_TERM_ID + 1, 'word' ) )->toThrow( RuntimeException::class );

	// Full build with deferred secondary indexes.
	$wpdb = new SqliteWpdb();
	$db   = new Database( $wpdb );
	$wpdb->query( "CREATE TABLE wp_options (option_name VARCHAR(191) PRIMARY KEY, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes')" );

	$lock = new Lock( $db, 'wp_options', 'fast_site_search_lock' );
	expect( $lock->acquire() )->toBeTrue();

	$tables = new Tables( $db, 'wp_', 4 );
	$tables->create( defer_indexes: true );

	// Deferred indexes must NOT exist yet during bulk build.
	$indexes_before = array_column( $db->rows( 'SHOW INDEX FROM %i', array( $tables->terms ) ), 'Key_name' );
	expect( $indexes_before )->not->toContain( 'stem' )
		->and( $indexes_before )->not->toContain( 'prefix_posts' );

	$tokenizer = analysis()->tokenizer;
	$draft     = new WpdbDraft( $db, $tables, new IndexTransaction( $db, $lock ), new EnglishStemmer() );

	$words = array( 'coronavirus', 'covid', 'cough', 'copper', 'coffee', 'cabinet', 'cabinets', 'walnut' );
	for ( $i = 1; $i <= 40; $i++ ) {
		$pick = array( $words[ $i % count( $words ) ] );
		if ( $i <= 30 ) {
			$pick[] = 'covid';
		}
		if ( $i <= 20 ) {
			$pick[] = 'coronavirus';
		}
		$draft->add( Entry::of( new Document( $i, 'post', 'publish', '2025-01-01 00:00:00', array( 'title' => implode( ' ', $pick ) ) ), $tokenizer ) );
	}
	$draft->save( 40 );

	while ( $draft->sort_next() ) {
	}

	// Deferred indexes MUST exist now, and finish_indexes() must be idempotent.
	$indexes_after = array_column( $db->rows( 'SHOW INDEX FROM %i', array( $tables->terms ) ), 'Key_name' );
	expect( $indexes_after )->toContain( 'stem' )
		->and( $indexes_after )->toContain( 'prefix_posts' );

	$wpdb->reset_log();
	$tables->finish_indexes();
	$alter_queries = array_filter( $wpdb->log, fn ( string $q ) => stripos( $q, 'ALTER TABLE' ) === 0 );
	expect( $alter_queries )->toBe( array() );

	// 2-char prefix lookup uses covering prefix_posts query without LIKE.
	$bp     = new Blueprint( Tables::LAYOUT, 'en_US', 'test', new Corpus( array( 'post' ), array( 'publish' ), array(), array() ) );
	$reader = new WpdbIndexReader( $db, $tables, $bp );
	$wpdb->reset_log();
	$prefixed = $reader->terms_starting_with( 'co', 10 );

	expect( $wpdb->log[0] )->toContain( "prefix = 'co'" )
		->and( $wpdb->log[0] )->toContain( 'ORDER BY posts DESC, term DESC' )
		->and( $wpdb->log[0] )->not->toContain( 'LIKE' )
		->and( $prefixed[0]->text )->toBe( 'covid' )
		->and( $prefixed[1]->text )->toBe( 'coronavirus' );

	// Typo lookup uses integer IDs from 4-byte packed nearby table.
	$wpdb->reset_log();
	$near = $reader->terms_near( 'cabnet', 1 );
	expect( array_column( $near, 'text' ) )->toContain( 'cabinet' )
		->and( implode( "\n", $wpdb->log ) )->toContain( 'WHERE id IN (' );

	$lock->release();
} );

it( 'matches exhaustive BM25F bit-for-bit in both Dynamic Block-Max WAND (no_found_rows) and exact-total Windowed mode while pruning blocks', function () {
	$wpdb = new SqliteWpdb();
	$db   = new Database( $wpdb );
	$wpdb->query( "CREATE TABLE wp_options (option_name VARCHAR(191) PRIMARY KEY, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes')" );

	$lock = new Lock( $db, 'wp_options', 'fast_site_search_lock' );
	expect( $lock->acquire() )->toBeTrue();

	$tables = new Tables( $db, 'wp_', 5 );
	$tables->create( defer_indexes: true );

	$bp        = new Blueprint( Tables::LAYOUT, 'en_US', 'test', new Corpus( array( 'post' ), array( 'publish' ), array(), array() ) );
	$tokenizer = analysis()->tokenizer;
	$draft     = new WpdbDraft( $db, $tables, new IndexTransaction( $db, $lock ), new EnglishStemmer() );

	// Create 3,600 posts spanning ~40,000 post-ID range (5 disjoint 8,192-ID windows!).
	// Put high-scoring title matches ONLY in window 2 (IDs ~10,000..15,000); all other windows have low-scoring long content mentions.
	$long_filler = str_repeat( 'filler ', 80 );

	for ( $i = 0; $i < 3600; $i++ ) {
		$id = 100 + $i * 11; // 100 .. 39,689 -> spans 5 windows of 8,192 IDs.

		if ( $i >= 1000 && $i < 1025 ) {
			// 25 top contenders with short titles matching all terms + stopword.
			$title   = 'alpha beta gamma delta the';
			$content = 'alpha beta gamma delta the short';
		} else {
			$title   = 'unrelated heading';
			$content = $long_filler . 'alpha ' . ( $i % 2 === 0 ? 'beta ' : '' ) . ( $i % 3 === 0 ? 'gamma ' : '' ) . 'the';
		}

		$draft->add( Entry::of( new Document( $id, 'post', 'publish', '2025-01-01 00:00:00', array( 'title' => $title, 'content' => $content ) ), $tokenizer ) );
	}

	// Also add a sparse 32-bit max ID post to verify build_windows() never iterates empty 4B gaps!
	$draft->add( Entry::of( new Document( 4294967295, 'post', 'publish', '2025-01-01 00:00:00', array( 'title' => 'unrelated', 'content' => $long_filler . 'alpha the' ) ), $tokenizer ) );

	$draft->save( 3601 );
	while ( $draft->sort_next() ) {
	}

	$reader = new WpdbIndexReader( $db, $tables, $bp );
	$inner  = new IndexOccurrences( $reader );

	// Spy wrapper counting exact of_range() calls per term.
	$spy = new class( $inner ) implements Occurrences {
		/** @var array<string, int> */
		public array $range_calls = array();

		public function __construct( private readonly Occurrences $inner ) {}

		public function load( array $terms, ?array $only = null ): void {
			$this->inner->load( $terms, $only );
		}

		public function of( string $term, ?array $only = null ): iterable {
			return $this->inner->of( $term, $only );
		}

		public function release( array $terms = array() ): void {
			$this->inner->release( $terms );
		}

		public function load_summaries( array $terms ): void {
			$this->inner->load_summaries( $terms );
		}

		public function load_range( array $terms, int $min_post, int $max_post ): void {
			$this->inner->load_range( $terms, $min_post, $max_post );
		}

		public function blocks( string $term ): array {
			return $this->inner->blocks( $term );
		}

		public function of_range( string $term, int $min_post, int $max_post ): iterable {
			$this->range_calls[ $term ] = ( $this->range_calls[ $term ] ?? 0 ) + 1;

			return $this->inner->of_range( $term, $min_post, $max_post );
		}

		public function meaning( int $code ): Occurrence {
			return $this->inner->meaning( $code );
		}
	};

	$all_eligible = new class() implements Eligibility {
		public function allows( string $type, string $status ): bool {
			return true;
		}
		public function filter( array $scores ): array {
			return $scores;
		}
	};

	$syn    = Synonyms::of( array(), $tokenizer, new EnglishStemmer() );
	$terms  = array_column( $reader->terms_starting_with( '', 1000 ), null, 'text' );
	$clause = static fn ( string $w ) => new Clause( $w, array( Reading::empty()->with( new KnownTerm( $w, $terms[ $w ]->stem, $terms[ $w ]->posts ), Closeness::SAME ) ) );

	// Test across multiple LIVE dynamic field weights without reindexing!
	foreach ( array(
		array( 'title' => 5.0, 'content' => 1.0 ),
		array( 'title' => 10.0, 'content' => 1.0 ),
		array( 'title' => 0.0, 'content' => 5.0 ),
	) as $weights ) {
		$engine = new Engine( $weights, $syn, array( 'the' ) );
		$req    = Requirement::of( array( $clause( 'alpha' ), $clause( 'beta' ), $clause( 'gamma' ), $clause( 'the' ) ), $engine );

		// 1. Exhaustive reference (top_k: null).
		$exact = ( new Relevance( $inner, $engine, $all_eligible, 3601 ) )->rank( $req, Breadth::WIDEST );

		// 2. Dynamic Block-Max WAND (no_found_rows: need_total = false).
		$spy->range_calls = array();
		$wand             = ( new Relevance( $spy, $engine, $all_eligible, 3601 ) )->rank( $req, Breadth::WIDEST, top_k: 10, need_total: false );

		expect( $wand->best( 0, 10 ) )->toBe( $exact->best( 0, 10 ) );

		// When title has high weight (5 or 10), WAND must prune most windows without decompressing them!
		if ( $weights['title'] >= 5.0 ) {
			expect( $spy->range_calls['alpha'] ?? 0 )->toBeLessThan( 3 )
				->and( $spy->range_calls['the'] ?? 0 )->toBeLessThan( 3 );
		}

		// 3. Exact-total Cache-Resident Windowed mode (need_total = true).
		$spy->range_calls = array();
		$windowed         = ( new Relevance( $spy, $engine, $all_eligible, 3601 ) )->rank( $req, Breadth::WIDEST, top_k: 10, need_total: true );

		expect( $windowed->total() )->toBe( $exact->total() )
			->and( $windowed->best( 0, 10 ) )->toBe( $exact->best( 0, 10 ) );

		// In exact-total mode, stopwords ("the") must still be skipped in non-competitive windows!
		if ( $weights['title'] >= 5.0 ) {
			expect( $spy->range_calls['the'] ?? 0 )->toBeLessThan( 3 );
		}
	}

	// Single common word with WAND + exact-total windowed mode.
	$engine_single = new Engine( array( 'title' => 5.0, 'content' => 1.0 ), $syn, array( 'the' ) );
	$req_single    = Requirement::of( array( $clause( 'alpha' ), $clause( 'the' ) ), $engine_single );
	$exact_single  = ( new Relevance( $inner, $engine_single, $all_eligible, 3601 ) )->rank( $req_single, Breadth::BEST_FIRST );

	$spy->range_calls = array();
	$wand_single      = ( new Relevance( $spy, $engine_single, $all_eligible, 3601 ) )->rank( $req_single, Breadth::BEST_FIRST, top_k: 10, need_total: false );
	expect( $wand_single->best( 0, 10 ) )->toBe( $exact_single->best( 0, 10 ) )
		->and( $spy->range_calls['alpha'] ?? 0 )->toBeLessThan( 3 );

	$spy->range_calls = array();
	$win_single       = ( new Relevance( $spy, $engine_single, $all_eligible, 3601 ) )->rank( $req_single, Breadth::BEST_FIRST, top_k: 10, need_total: true );
	expect( $win_single->total() )->toBe( $exact_single->total() )
		->and( $win_single->best( 0, 10 ) )->toBe( $exact_single->best( 0, 10 ) )
		->and( $spy->range_calls['the'] ?? 0 )->toBeLessThan( 3 );

	$lock->release();
} );
