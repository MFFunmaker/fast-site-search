<?php

use FastSiteSearch\Indexing\Domain\Blueprint;
use FastSiteSearch\Indexing\Domain\Corpus;
use FastSiteSearch\Indexing\Domain\Document;
use FastSiteSearch\Indexing\Domain\Entry;
use FastSiteSearch\Indexing\Infrastructure\Tables;
use FastSiteSearch\Indexing\Infrastructure\WpdbDraft;
use FastSiteSearch\Indexing\Infrastructure\WpdbIndexReader;
use FastSiteSearch\Indexing\Infrastructure\IndexTransaction;
use FastSiteSearch\Language\Domain\EnglishStemmer;
use FastSiteSearch\Searching\Domain\Breadth;
use FastSiteSearch\Searching\Domain\Clause;
use FastSiteSearch\Searching\Domain\Closeness;
use FastSiteSearch\Searching\Domain\Eligibility;
use FastSiteSearch\Searching\Domain\Engine;
use FastSiteSearch\Searching\Domain\Findings;
use FastSiteSearch\Searching\Domain\KnownTerm;
use FastSiteSearch\Searching\Domain\Reading;
use FastSiteSearch\Searching\Domain\Relevance;
use FastSiteSearch\Searching\Domain\Requirement;
use FastSiteSearch\Searching\Domain\Synonyms;
use FastSiteSearch\Searching\Infrastructure\IndexOccurrences;
use FastSiteSearch\Searching\Infrastructure\KindCondition;
use FastSiteSearch\Searching\Infrastructure\PostFilter;
use FastSiteSearch\Searching\Infrastructure\PostOrder;
use FastSiteSearch\Searching\Infrastructure\QueryEligibility;
use FastSiteSearch\Shared\Infrastructure\Database;
use FastSiteSearch\Shared\Infrastructure\Lock;
use Tests\Fakes\SqliteWpdb;

function phase1_db(): array {
	$wpdb = new SqliteWpdb();
	$db   = new Database( $wpdb );
	$wpdb->query( "CREATE TABLE wp_options (option_name VARCHAR(191) PRIMARY KEY, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes')" );
	$wpdb->query( "CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_author INTEGER NOT NULL DEFAULT 1, post_date DATETIME NOT NULL, post_modified DATETIME NOT NULL, post_title TEXT NOT NULL, post_content TEXT NOT NULL, post_excerpt TEXT NOT NULL DEFAULT '', post_status VARCHAR(20) NOT NULL, post_type VARCHAR(20) NOT NULL, post_password VARCHAR(255) NOT NULL DEFAULT '')" );
	$wpdb->reset_log();

	return array( $wpdb, $db );
}

it( 'extracts post_type/post_status SQL for composite index seeks while omitting post_password and constants', function () {
	$condition = KindCondition::of(
		"1 = 1 AND wp_posts.post_type = 'post' AND (wp_posts.post_status = 'publish') AND wp_posts.post_password = '' AND YEAR( wp_posts.post_date ) = 2020",
		'wp_posts'
	);

	expect( $condition->others() )->toBe( array( 'YEAR( wp_posts.post_date ) = 2020' ) )
		->and( $condition->kinds_sql() )->toBe( array( "wp_posts.post_type = 'post'", "(wp_posts.post_status = 'publish')" ) );
} );

it( 'rewrites YEAR/MONTH/DAYOFMONTH into sargable ranges without breaking string literals or NOT', function () {
	expect( PostFilter::sargable_dates( 'YEAR( wp_posts.post_date ) = 2020', 'wp_posts' ) )
		->toBe( "( wp_posts.post_date >= '2020-01-01 00:00:00' AND wp_posts.post_date < '2021-01-01 00:00:00' )" )
		->and( PostFilter::sargable_dates( 'YEAR(wp_posts.post_date)=2020 AND MONTH(wp_posts.post_date)=12', 'wp_posts' ) )
		->toBe( "( wp_posts.post_date >= '2020-12-01 00:00:00' AND wp_posts.post_date < '2021-01-01 00:00:00' )" )
		->and( PostFilter::sargable_dates( 'YEAR(wp_posts.post_date)=2020 AND MONTH(wp_posts.post_date)=2 AND DAYOFMONTH(wp_posts.post_date)=29', 'wp_posts' ) )
		->toBe( "( wp_posts.post_date >= '2020-02-29 00:00:00' AND wp_posts.post_date < '2020-03-01 00:00:00' )" )
		->and( PostFilter::sargable_dates( "wp_posts.post_title = 'YEAR(wp_posts.post_date)=2020'", 'wp_posts' ) )
		->toBe( "wp_posts.post_title = 'YEAR(wp_posts.post_date)=2020'" )
		->and( PostFilter::sargable_dates( 'NOT YEAR(wp_posts.post_date) = 2020 AND MONTH(wp_posts.post_date) = 5', 'wp_posts' ) )
		->toBe( "NOT ( wp_posts.post_date >= '2020-01-01 00:00:00' AND wp_posts.post_date < '2021-01-01 00:00:00' ) AND MONTH(wp_posts.post_date) = 5" );
} );

it( 'preserves kind predicates and sargable date bounds in QueryEligibility when PostFilter queries wp_posts', function () {
	[ $wpdb, $db ] = phase1_db();

	for ( $i = 1; $i <= 1200; $i++ ) {
		$year   = 2018 + ( $i % 5 );
		$type   = $i % 4 === 0 ? 'page' : 'post';
		$status = $i % 7 === 0 ? 'draft' : 'publish';
		$wpdb->query( sprintf( "INSERT INTO wp_posts (ID, post_date, post_modified, post_title, post_content, post_status, post_type) VALUES (%d, '%d-06-15 10:00:00', '%d-06-15 10:00:00', 'P%d', '', '%s', '%s')", $i, $year, $year, $i, $status, $type ) );
	}

	$wpdb->reset_log();
	$where       = "AND wp_posts.post_type = 'post' AND wp_posts.post_status = 'publish' AND ( YEAR( wp_posts.post_date ) = 2020 )";
	$eligibility = new QueryEligibility( $db, 'wp_posts', '', $where );
	$scores      = array_fill_keys( range( 1, 1200 ), 1.0 );
	$kept        = $eligibility->filter( $scores );

	$expected = array_map( intval( ... ), $db->column( "SELECT ID FROM wp_posts WHERE post_type = 'post' AND post_status = 'publish' AND post_date >= '2020-01-01 00:00:00' AND post_date < '2021-01-01 00:00:00'" ) );
	$filter_q = $wpdb->log[0] ?? '';

	expect( array_keys( $kept ) )->toBe( $expected )
		->and( $filter_q )->toContain( "wp_posts.post_type = 'post'" )
		->and( $filter_q )->toContain( "wp_posts.post_date >= '2020-01-01 00:00:00'" )
		->and( $filter_q )->not->toContain( 'YEAR(' );
} );

it( 'orders large date-sorted result sets via covering-index cursor pull without huge IN lists, including ties and sparse fallback', function ( string $orderby ) {
	[ $wpdb, $db ] = phase1_db();

	// 1,600 posts with intentional timestamp ties across batches.
	for ( $i = 1; $i <= 1600; $i++ ) {
		$bucket = intdiv( $i, 4 );
		$date   = gmdate( 'Y-m-d H:i:s', 1_700_000_000 + $bucket * 60 );
		$wpdb->query( sprintf( "INSERT INTO wp_posts (ID, post_date, post_modified, post_title, post_content, post_status, post_type) VALUES (%d, '%s', '%s', 'P%d', '', 'publish', 'post')", $i, $date, $date, $i ) );
	}

	$where = "AND wp_posts.post_type = 'post' AND wp_posts.post_status = 'publish'";
	$order = new PostOrder( $db, 'wp_posts', '', $where, '', $orderby );

	// Dense common-word match (~75% of corpus = 1,200 posts).
	$dense    = array_values( array_filter( range( 1, 1600 ), fn ( int $id ) => $id % 4 !== 0 ) );
	$expected = array_map( intval( ... ), $db->column( "SELECT ID FROM wp_posts WHERE 1 = 1 $where AND ID IN (" . implode( ',', $dense ) . ") ORDER BY $orderby, wp_posts.ID DESC" ) );

	$wpdb->reset_log();
	$page1  = $order->slice( $dense, 0, 10 );
	$page50 = $order->slice( $dense, 490, 10 );

	expect( $page1 )->toBe( array_slice( $expected, 0, 10 ) )
		->and( $page50 )->toBe( array_slice( $expected, 490, 10 ) );

	// Verify cursor-pull never issued an IN (...) clause.
	foreach ( $wpdb->log as $sql ) {
		expect( $sql )->not->toContain( ' IN (' );
	}
} )->with( array(
	'newest first' => 'wp_posts.post_date DESC',
	'oldest first' => 'wp_posts.post_date ASC',
) );

it( 'combines metadata into one query, point-seeks sparse candidates, binary-searches blobs, and matches full BM25F exactly', function () {
	[ $wpdb, $db ] = phase1_db();
	$tables        = new Tables( $db, 'wp_', 1 );
	$tables->create();

	$lock = new Lock( $db, 'wp_options', 'fast_site_search_lock' );
	expect( $lock->acquire() )->toBeTrue();

	$blueprint = new Blueprint( Tables::LAYOUT, 'en_US', 'test', new Corpus( array( 'post' ), array( 'publish' ), array(), array() ) );
	$draft     = new WpdbDraft( $db, $tables, new IndexTransaction( $db, $lock ), new EnglishStemmer() );
	$tokenizer = analysis()->tokenizer;

	// Build 1,200 posts so "common" spans 3+ 500-posting blocks while "rare" is in only 4 posts.
	for ( $id = 1; $id <= 1200; $id++ ) {
		$is_rare = in_array( $id, array( 5, 420, 880, 1195 ), true );
		$title   = $is_rare ? 'rare common' : 'common';
		$content = 'common ' . ( $id % 3 === 0 ? 'medium ' : '' ) . "post$id";
		$draft->add( Entry::of( new Document( $id, 'post', 'publish', '2024-01-01 00:00:00', array( 'title' => $title, 'content' => $content ) ), $tokenizer ) );
	}

	$draft->save( 1200 );
	while ( $draft->sort_next() ) {
	}

	// 1. Metadata loads fields + kinds in ONE SQL query.
	$wpdb->reset_log();
	$reader = new WpdbIndexReader( $db, $tables, $blueprint, retain_postings: false );
	expect( $reader->posts() )->toBe( 1200 )
		->and( count( $reader->fields() ) )->toBe( 2 )
		->and( $wpdb->log )->toHaveCount( 1 );

	// 2. Point-seek for 4 candidate posts fetches via LIMIT 1 seeks, not full term scan, and matches full occurrences.
	// Warm the dictionary first as Interpreter does in every search so term_id and post count are known.
	$reader->terms_with_stems( array( 'common' ) );
	$wpdb->reset_log();
	$only = array_fill_keys( array( 5, 420, 880, 1195 ), true );
	$reader->load( array( 'common' ), $only );
	expect( $wpdb->log )->toHaveCount( 1 )
		->and( $wpdb->log[0] )->toContain( 'LIMIT 1' );

	$sparse_pairs = array();
	foreach ( $reader->occurrences( 'common', $only ) as $list ) {
		for ( $i = 1, $end = count( $list ); $i < $end; $i += 2 ) {
			$sparse_pairs[] = array( $list[ $i ], $list[ $i + 1 ] );
		}
	}

	$full_reader = new WpdbIndexReader( $db, $tables, $blueprint, retain_postings: true );
	$full_pairs  = array();
	foreach ( $full_reader->occurrences( 'common' ) as $list ) {
		for ( $i = 1, $end = count( $list ); $i < $end; $i += 2 ) {
			if ( isset( $only[ $list[ $i ] ] ) ) {
				$full_pairs[] = array( $list[ $i ], $list[ $i + 1 ] );
			}
		}
	}

	expect( $sparse_pairs )->toBe( $full_pairs )->and( $sparse_pairs )->toHaveCount( 8 ); // 4 posts x (title + content).

	// 3. Partial range load followed by full load extends cleanly without duplicates.
	$range_reader = new WpdbIndexReader( $db, $tables, $blueprint );
	$range_reader->load( array( 'common' ), array_fill_keys( range( 1, 200 ), true ) );
	$all_from_extended = array();
	foreach ( $range_reader->occurrences( 'common' ) as $list ) {
		for ( $i = 1, $end = count( $list ); $i < $end; $i += 2 ) {
			$all_from_extended[] = array( $list[ $i ], $list[ $i + 1 ] );
		}
	}
	$all_from_full = array();
	foreach ( $full_reader->occurrences( 'common' ) as $list ) {
		for ( $i = 1, $end = count( $list ); $i < $end; $i += 2 ) {
			$all_from_full[] = array( $list[ $i ], $list[ $i + 1 ] );
		}
	}
	expect( $all_from_extended )->toBe( $all_from_full )->and( $all_from_extended )->toHaveCount( 2400 );

	// 4. Relevance + Findings with lazy loading, point-seeks, and release() match exact scores.
	$all_eligible = new class() implements Eligibility {
		public function allows( string $type, string $status ): bool {
			return true;
		}
		public function filter( array $scores ): array {
			return $scores;
		}
	};

	$engine      = new Engine( array( 'title' => 5.0, 'content' => 1.0 ), Synonyms::of( array(), analysis()->tokenizer, analysis()->stemmer ) );
	$req         = Requirement::of(
		array(
			new Clause( 'rare', array( Reading::empty()->with( new KnownTerm( 'rare', 'rare', 4 ), Closeness::SAME ) ) ),
			new Clause( 'common', array( Reading::empty()->with( new KnownTerm( 'common', 'common', 1200 ), Closeness::SAME ) ) ),
		),
		$engine
	);
	$relevance   = new Relevance( new IndexOccurrences( $reader ), $engine, $all_eligible, 1200 );
	$ranking     = $relevance->rank( $req, Breadth::BEST_FIRST );
	$ref_ranking = ( new Relevance( new IndexOccurrences( $full_reader ), $engine, $all_eligible, 1200 ) )->rank( $req, Breadth::BEST_FIRST );

	expect( $ranking->total() )->toBe( $ref_ranking->total() )
		->and( $ranking->best( 0, 10 ) )->toBe( $ref_ranking->best( 0, 10 ) );

	$evidence = ( new Findings( new IndexOccurrences( $full_reader ) ) )->evidence( $ranking, array( 5, 1195 ) );
	expect( array_keys( $evidence[5][0][0]['1'] ) )->toBe( array( 'title' ) )
		->and( array_keys( $evidence[5][1][0]['1'] ) )->toBe( array( 'title', 'content' ) );

	// 5. release() drops loaded blobs when retain_postings is false.
	$reader->release();
	$loaded_prop = new ReflectionProperty( WpdbIndexReader::class, 'loaded' );
	expect( $loaded_prop->getValue( $reader ) )->toBe( array() );

	$lock->release();
} );
