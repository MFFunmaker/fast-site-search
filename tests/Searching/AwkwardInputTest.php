<?php

use IkesFastSiteSearch\Indexing\Domain\Blueprint;
use IkesFastSiteSearch\Indexing\Domain\Corpus;

use IkesFastSiteSearch\Indexing\Domain\Document;
use IkesFastSiteSearch\Indexing\Domain\Entry;
use IkesFastSiteSearch\Indexing\Domain\Generation;
use IkesFastSiteSearch\Indexing\Domain\IndexState;
use IkesFastSiteSearch\Indexing\Domain\Stage;
use IkesFastSiteSearch\Indexing\Infrastructure\Catalog;
use IkesFastSiteSearch\Indexing\Infrastructure\CommonWords;
use IkesFastSiteSearch\Indexing\Infrastructure\Deflated;
use IkesFastSiteSearch\Indexing\Infrastructure\IndexTransaction;
use IkesFastSiteSearch\Indexing\Infrastructure\PackedEntry;
use IkesFastSiteSearch\Indexing\Infrastructure\PostingBlock;
use IkesFastSiteSearch\Indexing\Infrastructure\PostText;
use IkesFastSiteSearch\Indexing\Infrastructure\Tables;
use IkesFastSiteSearch\Indexing\Infrastructure\WordPressSandbox;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbDraft;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbIndex;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbIndexReader;
use IkesFastSiteSearch\Language\Domain\EnglishStemmer;
use IkesFastSiteSearch\Searching\Domain\KnownTerm;
use IkesFastSiteSearch\Searching\Domain\SearchPhrase;
use IkesFastSiteSearch\Searching\Domain\Spelling;
use IkesFastSiteSearch\Searching\Infrastructure\PostFilter;
use IkesFastSiteSearch\Searching\Infrastructure\PostOrder;
use IkesFastSiteSearch\Searching\Infrastructure\QueryEligibility;
use IkesFastSiteSearch\Searching\WordPress\WordPressSearch;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use IkesFastSiteSearch\Shared\Infrastructure\Lock;
use Tests\Fakes\SqliteWpdb;

function shop_database(): array {
	$wpdb = new SqliteWpdb();
	$db   = new Database( $wpdb );
	$wpdb->query( "CREATE TABLE wp_options (option_name VARCHAR(191) PRIMARY KEY, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes')" );
	$wpdb->query( "CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_date DATETIME NOT NULL, post_modified DATETIME NOT NULL, post_title TEXT NOT NULL, post_content TEXT NOT NULL, post_status VARCHAR(20) NOT NULL, post_type VARCHAR(20) NOT NULL, post_password VARCHAR(255) NOT NULL DEFAULT '')" );
	$wpdb->query( "CREATE TABLE wp_wc_product_meta_lookup (product_id INTEGER PRIMARY KEY, min_price REAL NOT NULL DEFAULT 0, stock_status VARCHAR(30) NOT NULL DEFAULT 'instock')" );
	$wpdb->reset_log();

	return array( $wpdb, $db );
}

it( 'enforces a strict read-only SQL allowlist in WordPressSandbox', function ( string $sql, bool $allowed ) {
	expect( WordPressSandbox::is_read_only_sql( $sql ) )->toBe( $allowed );
} )->with(
	array(
		'plain SELECT'                     => array( 'SELECT ID FROM wp_posts WHERE ID = 1', true ),
		'leading block comment SELECT'     => array( '/* wp */ SELECT 1', true ),
		'leading line comment SELECT'      => array( "-- note\nSELECT 1", true ),
		'leading hash comment SELECT'      => array( "# note\nSELECT 1", true ),
		'parenthesized union SELECT'       => array( '(SELECT 1) UNION ALL (SELECT 2)', true ),
		'SHOW TABLES'                      => array( "SHOW TABLES LIKE 'wp_%'", true ),
		'EXPLAIN SELECT'                   => array( 'EXPLAIN SELECT * FROM wp_posts', true ),
		'quoted forbidden words in SELECT' => array( "SELECT 'FOR UPDATE; DROP TABLE wp_posts; INTO OUTFILE' AS note", true ),
		'trailing semicolon SELECT'        => array( 'SELECT 1;', true ),
		'commented UPDATE bypass'          => array( '/* harmless */ UPDATE wp_options SET option_value = 1', false ),
		'line-commented DELETE bypass'     => array( "-- ok\nDELETE FROM wp_posts", false ),
		'executable MySQL comment leading' => array( '/*!50000 UPDATE wp_options SET option_value = 1 */', false ),
		'executable MySQL comment inline'  => array( 'SELECT /*!50000 1 */ FROM wp_posts', false ),
		'SET session mutation'             => array( 'SET SESSION sql_mode = ""', false ),
		'CALL stored procedure'            => array( 'CALL evil_proc()', false ),
		'LOAD DATA'                        => array( "LOAD DATA INFILE '/etc/passwd' INTO TABLE wp_posts", false ),
		'SELECT INTO OUTFILE'              => array( "SELECT 'x' INTO OUTFILE '/tmp/pwn.php'", false ),
		'SELECT INTO DUMPFILE'             => array( "SELECT 'x' INTO DUMPFILE '/tmp/pwn.php'", false ),
		'SELECT FOR UPDATE'                => array( 'SELECT ID FROM wp_posts FOR UPDATE', false ),
		'SELECT FOR SHARE'                 => array( 'SELECT ID FROM wp_posts FOR SHARE', false ),
		'SELECT LOCK IN SHARE MODE'        => array( 'SELECT ID FROM wp_posts LOCK IN SHARE MODE', false ),
		'SELECT GET_LOCK'                  => array( "SELECT GET_LOCK('ikes_lock', 0)", false ),
		'SELECT RELEASE_LOCK'              => array( "SELECT RELEASE_LOCK('ikes_lock')", false ),
		'stacked SQL statements'           => array( 'SELECT 1; DELETE FROM wp_posts', false ),
		'unterminated leading comment'     => array( '/* SELECT 1', false ),
		'unterminated text'                => array( "SELECT 'x FROM wp_posts", false ),
		'a quotation mark in a comment'    => array( "SELECT 1 /* it's */ , 'x' INTO OUTFILE '/tmp/x' -- '", false ),
		'a quotation mark after a hash'    => array( "SELECT 1 # it's\n, 'x' INTO OUTFILE '/tmp/x' # '", false ),
		'a comment in a text'              => array( "SELECT '/*', 'x' INTO OUTFILE '/tmp/x', '*/'", false ),
		'a comment in a name'              => array( "SELECT 1 AS `/*`, GET_LOCK('x', 1) AS `*/`", false ),
		'a comment in between'             => array( "SELECT 'x' INTO/**/OUTFILE '/tmp/x'", false ),
		'what only MariaDB carries out'    => array( "SELECT 'x' /*M! INTO OUTFILE '/tmp/x' */", false ),
		'what only newer ones carry out'   => array( "SELECT 'x' /*M!100100 INTO OUTFILE '/tmp/x' */", false ),
		'a function in backticks'          => array( "SELECT `GET_LOCK`('x', 1)", false ),
		'a function in double quotes'      => array( 'SELECT "GET_LOCK"(\'x\', 1)', false ),
		'double-quoted with comment'       => array( 'SELECT "GET_LOCK"/*c*/(\'x\', 1)', false ),
		'double-quoted with line comment'  => array( "SELECT \"SLEEP\"-- x\n(5)", false ),
		'all locks'                        => array( 'SELECT RELEASE_ALL_LOCKS()', false ),
		'the service for locks'            => array( "SELECT service_get_write_locks('a', 'b', 1)", false ),
		'SLEEP stall'                      => array( 'SELECT SLEEP(5)', false ),
		'BENCHMARK stall'                  => array( "SELECT BENCHMARK(1000000, SHA1('a'))", false ),
		'LOAD_FILE read'                   => array( "SELECT LOAD_FILE('/etc/passwd')", false ),
		'MariaDB NEXTVAL mutation'         => array( 'SELECT NEXTVAL(wp_seq)', false ),
		'MariaDB NEXT VALUE FOR mutation'  => array( 'SELECT NEXT VALUE FOR wp_seq', false ),
		'SELECT INTO user variable'        => array( 'SELECT 1 INTO @x', false ),
		'session variable assignment'      => array( 'SELECT @x := 1', false ),
		'an explanation that does it'      => array( 'EXPLAIN ANALYZE DELETE a FROM wp_posts a JOIN wp_posts b', false ),
		'a quotation mark in a name'       => array( "SELECT 1 AS `it's` FROM wp_posts WHERE post_title = 'Oak'", true ),
		'comments and texts of all kinds'  => array( "SELECT /* it's */ 'a -- b', \"c # d\", 'it''s', 'it\\'s' -- it's\nFROM wp_posts # it's", true ),
		'a table of locks'                 => array( 'SELECT * FROM `wp_post_lock` WHERE wp_post_lock.id IN (1)', true ),
		'a hint'                           => array( 'SELECT /*+ MAX_EXECUTION_TIME(1000) */ 1', true ),
		'two minus signs'                  => array( "SELECT 1--1, 'FOR UPDATE'", true ),
	)
);

it( 'validates PostingBlock structure strictly and avoids range() allocation on unnumbered blocks', function () {
	// Unnumbered block returns null for $numbers so callers index $codes directly without range(1, count).
	$plain = pack( 'V*', 7, 99 );
	$block = PostingBlock::pack( $plain );
	[ $first, $steps, $numbers, $codes ] = PostingBlock::unpack( $block );

	expect( $first )->toBe( 7 )
		->and( $steps )->toBe( array( 1 => 0 ) )
		->and( $numbers )->toBeNull()
		->and( $codes )->toBe( array( 1 => 99 ) );

	// Structural corruption with valid CRC32 must still throw RuntimeException.
	$with_crc = static fn ( string $raw ): string => $raw . pack( 'V', crc32( $raw ) );

	$bad_blocks = array(
		'a step has no size'                  => $with_crc( pack( 'VVV', 8, 1, 99 ) ),
		'half a code is missing'              => $with_crc( pack( 'VCCVv', 1, 1, 1, 99, 99 ) ),
		'no posts after the codes'            => $with_crc( pack( 'VCVC', 1 | 8, 1, 99 << 8, 7 ) ),
		'a number is missing'                 => $with_crc( pack( 'VCVCCCC', 1 | 8, 1, 99 << 8, 7, 1, 1, 1 ) ),
		'reserved form bit'                   => $with_crc( pack( 'VVV', 128, 7, 99 ) ),
		'ONE block trailing byte'             => $with_crc( pack( 'CVVC', 0, 7, 99, 0 ) ),
		'4-byte step with HAS_LARGE'          => $with_crc( pack( 'VVV', 3 | 4, 1, 99 ) ),
		'out-of-bounds large step'            => $with_crc( pack( 'VCvvCV', 1 | 4, 1, 999, 1, 0, 99 ) ),
		'zero grouped palette count'          => $with_crc( pack( 'VCCV', 1 | 8, 0, 0, 0 ) ),
		'out-of-range palette number'         => $with_crc( pack( 'VCCCCCCCC', 1 | 8, 1, 0, 1, 1, 1, 5, 0, 2 ) ),
	);

	foreach ( $bad_blocks as $label => $bad ) {
		expect( fn () => PostingBlock::unpack( $bad ) )->toThrow( RuntimeException::class, null, $label );
	}

	// PackedEntry structural corruption with valid CRC32 must also throw RuntimeException (never InvalidArgumentException).
	$empty_common = CommonWords::of( array() );
	$bad_entries  = array(
		'field count larger than payload' => Deflated::pack( pack( 'CV', 255, 50000 ) ),
		'field id above MOST_FIELDS'      => Deflated::pack( pack( 'CCVCC', 1, 255, 2000, 10, 0 ) . pack( 'CC', 0, 0 ) ),
		'way references missing field'    => Deflated::pack( pack( 'C*', 1, 1, 10, 0, 1, 1, 1, 9, 1, 0 ) . 'a' ),
		'trailing garbage after terms'    => Deflated::pack( pack( 'C*', 1, 1, 10, 0, 0, 0 ) . 'extra' ),
	);

	foreach ( $bad_entries as $label => $bad ) {
		expect( fn () => PackedEntry::unpack( $bad, 1, $empty_common ) )->toThrow( RuntimeException::class, null, $label );
	}

	expect( fn () => PackedEntry::unpack( Deflated::pack( pack( 'C*', 0, 0, 0, 0 ) ), 999, $empty_common ) )
		->toThrow( RuntimeException::class );
} );

it( 'masks post_content_filtered and survives SQL comments with apostrophes in WordPressSearch::on_titles()', function () {
	$sql    = "AND /* it's a comment */ (wp_posts.post_title LIKE '%oak%' OR wp_posts.post_content LIKE '%oak%' OR wp_posts.post_content_filtered LIKE '%oak%')";
	$search = new WordPressSearch( $sql, '' );
	$masked = $search->on_titles( array( 'where' => $sql, 'orderby' => '' ), 'wp_posts.ID IN (1)' )['where'];

	expect( $masked )->toContain( "IF( 1 = 1, '', wp_posts.post_content )" )
		->and( $masked )->toContain( "IF( 1 = 1, '', wp_posts.post_content_filtered )" );
} );

it( 'hardens QueryEligibility::uses_only_tables() against STRAIGHT_JOIN, comments, double quotes, and comma-joins', function () {
	[ , $db ] = shop_database();
	$allowed  = array( 'wp_posts', 'wp_term_relationships' );

	$straight = new QueryEligibility( $db, 'wp_posts', 'STRAIGHT_JOIN wp_postmeta pm ON wp_posts.ID = pm.post_id', '' );
	$comma_j  = new QueryEligibility( $db, 'wp_posts', ', wp_postmeta', '' );
	$comma_s  = new QueryEligibility( $db, 'wp_posts', '', 'AND wp_posts.ID IN (SELECT a.ID FROM wp_posts a, wp_postmeta b WHERE a.ID = b.post_id)' );
	$comment  = new QueryEligibility( $db, 'wp_posts', '', "AND /* FROM wp_secret */ wp_posts.post_status = 'publish'" );
	$dquote   = new QueryEligibility( $db, 'wp_posts', '', 'AND wp_posts.post_title != "FROM wp_secret"' );

	expect( $straight->uses_only_tables( $allowed ) )->toBeFalse()
		->and( $comma_j->uses_only_tables( $allowed ) )->toBeFalse()
		->and( $comma_s->uses_only_tables( $allowed ) )->toBeFalse()
		->and( $comment->uses_only_tables( $allowed ) )->toBeTrue()
		->and( $dquote->uses_only_tables( $allowed ) )->toBeTrue();
} );

it( 'optimizes WooCommerce-style PostFilter joins, handles multi-whitespace NOT YEAR, and filters via power-of-2 bitsets', function () {
	[ $wpdb, $db ] = shop_database();

	for ( $i = 1; $i <= 1200; $i++ ) {
		$price = $i % 3 === 0 ? 150.0 : 25.0;
		$wpdb->query( "INSERT INTO wp_posts (ID, post_date, post_modified, post_title, post_content, post_status, post_type) VALUES ($i, '2025-01-01 00:00:00', '2025-01-01 00:00:00', 'Item $i', '', 'publish', 'product')" );
		$wpdb->query( "INSERT INTO wp_wc_product_meta_lookup (product_id, min_price, stock_status) VALUES ($i, $price, 'instock')" );
	}

	// WooCommerce joins without AS, without parens around ON, and with reversed operand order.
	$join   = 'INNER JOIN wp_wc_product_meta_lookup wc ON wc.product_id = wp_posts.ID';
	$filter = PostFilter::of( $db, 'wp_posts', $join, array( 'wc.min_price >= 100' ) );

	$candidates = array_fill_keys( range( 1, 1200 ), 1.0 );
	$wpdb->reset_log();
	$kept = $filter->keep( $candidates );

	expect( count( $kept ) )->toBe( 400 )
		->and( array_key_first( $kept ) )->toBe( 3 )
		->and( array_key_last( $kept ) )->toBe( 1200 )
		->and( $wpdb->log[0] )->not->toContain( 'wp_posts' )
		->and( $wpdb->log[0] )->toContain( 'wp_wc_product_meta_lookup' );

	// Multi-whitespace NOT YEAR + MONTH must not be rewritten into a single negated month range.
	$not_sql  = "NOT\t\nYEAR(wp_posts.post_date) = 2024 AND MONTH(wp_posts.post_date) = 5";
	$sargable = PostFilter::sargable_dates( $not_sql, 'wp_posts' );
	expect( $sargable )->toContain( 'AND MONTH(wp_posts.post_date) = 5' )
		->and( $sargable )->not->toContain( '2024-05-01' );
} );

it( 'parses pathological unclosed comments, scripts, styles, and block markers in linear time', function () {
	$text = new PostText( array() );
	$evil = str_repeat( '<!-- ', 5000 )
		. str_repeat( '<script>', 5000 )
		. str_repeat( '<style>', 20000 ) . '</style x>'
		. str_repeat( '<!-- wp:acf/card {"x":1} ', 2000 )
		. ' Alpine Tent';

	$start = hrtime( true );
	$out   = $text->of( $evil );
	$ms    = ( hrtime( true ) - $start ) / 1_000_000;

	expect( $ms )->toBeLessThan( 200.0 )
		->and( $out )->toBeString();

	// Literal "</script" or "</style" inside JS strings / CSS comments must not skip the real closing tag.
	$inline = '<script>const s = "</script";</script> <p>Visible</p> <script>let y = 1;</script> <style>/* </style */</style> <p>AlsoVisible</p>';
	expect( $text->of( $inline ) )->toContain( 'Visible' )->toContain( 'AlsoVisible' )->not->toContain( 'const s' );
} );

it( 'caps expanded hyphenated terms in SearchPhrase and avoids IGNORE INDEX on joined PostOrder queries', function () {
	$tokenizer = analysis()->tokenizer;
	$stemmer   = new EnglishStemmer();
	$many      = implode( ' ', array_map( fn ( int $i ) => "a{$i}-b{$i}-c{$i}-d{$i}", range( 1, 15 ) ) );
	$phrase    = SearchPhrase::of( $tokenizer->words( $many ), $stemmer );
	$terms     = array_merge( ...array_map( fn ( $typed ) => $typed->word->terms, $phrase->words ) );

	expect( count( $terms ) )->toBeLessThanOrEqual( 20 )
		->and( $phrase->words )->not->toBeEmpty();

	[ $wpdb, $db ] = shop_database();
	$joined        = new PostOrder(
		$db,
		'wp_posts',
		'INNER JOIN wp_wc_product_meta_lookup wc ON wc.product_id = wp_posts.ID',
		"AND wp_posts.post_type = 'product' AND wp_posts.post_status = 'publish'",
		'',
		'wp_posts.post_date DESC'
	);
	$wpdb->reset_log();
	$joined->slice( range( 1, 5050 ), 0, 10 );

	expect( implode( "\n", $wpdb->log ) )->not->toContain( 'IGNORE INDEX (PRIMARY)' );
} );

it( 'matches Hyyro 64-bit OSA, ASCII fast paths, EnglishStemmer switch, and Tokenizer ASCII punctuation folding', function () {
	$spelling = new Spelling();
	$terms    = array(
		new KnownTerm( 'titanium', 'titanium', 50 ),
		new KnownTerm( 'lantern', 'lantern', 40 ),
		new KnownTerm( 'latern', 'latern', 5 ),
		new KnownTerm( 'camping', 'camp', 30 ),
		new KnownTerm( 'café', 'cafe', 20 ),
		new KnownTerm( 'größe', 'grosse', 15 ),
	);

	// 1-edit transposition & deletion & substitution, plus 2-edit fallback and UTF-8.
	expect( array_column( $spelling->corrections_within( 'titnaium', $terms, 1 ), 'text' ) )->toBe( array( 'titanium' ) )
		->and( array_column( $spelling->corrections_within( 'lantren', $terms, 1 ), 'text' ) )->toBe( array( 'lantern' ) )
		->and( array_column( $spelling->corrections( 'ttaniumx', $terms ), 'text' ) )->toBe( array( 'titanium' ) )
		->and( array_column( $spelling->corrections( 'cafë', $terms ), 'text' ) )->toBe( array( 'café' ) )
		->and( array_column( $spelling->corrections( 'gröse', $terms ), 'text' ) )->toBe( array( 'größe' ) );

	// EnglishStemmer penultimate-letter dispatch covers all Porter steps accurately.
	$stemmer = new EnglishStemmer();
	expect( $stemmer->stem( 'relational' ) )->toBe( 'relat' )
		->and( $stemmer->stem( 'conditional' ) )->toBe( 'condit' )
		->and( $stemmer->stem( 'rational' ) )->toBe( 'ration' )
		->and( $stemmer->stem( 'formalize' ) )->toBe( 'formal' )
		->and( $stemmer->stem( 'electrically' ) )->toBe( 'electr' )
		->and( $stemmer->stem( 'adjustable' ) )->toBe( 'adjust' )
		->and( $stemmer->stem( 'defensible' ) )->toBe( 'defens' )
		->and( $stemmer->stem( 'replacement' ) )->toBe( 'replac' )
		->and( $stemmer->stem( 'adoption' ) )->toBe( 'adopt' )
		->and( $stemmer->stem( 'communism' ) )->toBe( 'commun' )
		->and( $stemmer->stem( 'homologou' ) )->toBe( 'homolog' )
		->and( $stemmer->stem( 'effective' ) )->toBe( 'effect' )
		->and( $stemmer->stem( 'controll' ) )->toBe( 'control' );

	// Tokenizer smart quotes and NBSP fold into ASCII fast path cleanly.
	$tokenizer = analysis()->tokenizer;
	expect( array_keys( $tokenizer->count( "Men\u{2019}s\u{00A0}TENT\u{2013}042" )->counts ) )->toBe( array( 'men', 'tent', '042' ) );
} );

it( 'reads and writes only the words that are new in a post or gone from it', function () {
	[ $wpdb, $db ] = shop_database();
	$lock          = new Lock( $db, 'wp_options', 'ikes_fast_site_search_lock' );
	expect( $lock->acquire() )->toBeTrue();

	$tables = new Tables( $db, 'wp_', 41 );
	$tables->create();

	$tokenizer = analysis()->tokenizer;
	$index     = new WpdbIndex( $db, $tables, new IndexTransaction( $db, $lock ), new EnglishStemmer() );

	$stable_words = array_map( fn ( int $n ) => "stableword$n", range( 1, 40 ) );
	$body_v1      = implode( ' ', $stable_words ) . ' oldtypo';
	$body_v2      = implode( ' ', $stable_words ) . ' fixedword';

	$index->apply(
		array( 10 => 1 ),
		array( Entry::of( new Document( 10, 'post', 'publish', '2025-01-01 00:00:00', array( 'content' => $body_v1 ) ), $tokenizer ) )
	);

	[ $lengths, $codes ] = PackedEntry::unpack( (string) $db->value( 'SELECT entry FROM %i WHERE post_id = 10', array( $tables->posts ) ), 1, CommonWords::of( array() ) );
	expect( $lengths )->toBe( array( 1 => 41 ) )
		->and( $codes )->toHaveCount( 41 )->toHaveKey( 'oldtypo' );

	// Single-word typo fix with identical field length: ONLY 'oldtypo' and 'fixedword' touch _terms and _postings!
	$wpdb->reset_log();
	$index->apply(
		array( 10 => 2 ),
		array( Entry::of( new Document( 10, 'post', 'publish', '2025-01-02 00:00:00', array( 'content' => $body_v2 ) ), $tokenizer ) )
	);

	// Once for where they are, and once for the words that have the same stem.
	$term_lookups = array_values( array_filter( $wpdb->log, fn ( string $sql ) => str_contains( $sql, "MAX( first ) AS first FROM `{$tables->terms}`" ) ) );
	expect( $term_lookups )->toHaveCount( 2 )
		->each->toContain( bin2hex( 'oldtypo' ), bin2hex( 'fixedword' ) )->not->toContain( bin2hex( 'stableword1' ) );

	$lock->release();
} );

it( 'reads the posts of words that are in few together with these words', function () {
	[ $wpdb, $db ] = shop_database();
	$lock          = new Lock( $db, 'wp_options', 'ikes_fast_site_search_lock' );
	expect( $lock->acquire() )->toBeTrue();

	$tables = new Tables( $db, 'wp_', 42 );
	$tables->create();

	$bp        = new Blueprint( Tables::LAYOUT, 'en_US', 'test', new Corpus( array( 'post' ), array( 'publish' ), array(), array() ) );
	$tokenizer = analysis()->tokenizer;
	$draft     = new WpdbDraft( $db, $tables, new IndexTransaction( $db, $lock ), new EnglishStemmer() );

	for ( $i = 1; $i <= 20; $i++ ) {
		$draft->add( Entry::of( new Document( $i, 'post', 'publish', '2025-01-01 00:00:00', array( 'title' => "Ultralight titanium stove $i" ) ), $tokenizer ) );
	}
	$draft->save( 20 );
	while ( $draft->sort_next() ) {
	}

	$reader = new WpdbIndexReader( $db, $tables, $bp );
	$wpdb->reset_log();
	$reader->prefetch_terms( array( 'ultralight', 'titanium' ), array( 'stov' ), 50 );

	expect( $wpdb->log )->toHaveCount( 1 );
	$wpdb->reset_log();
	expect( $reader->parts( array( 'ultralight', 'titanium', 'stove' ), 500 ) )->toBe( array( array( 0, PHP_INT_MAX ) ) );
	$reader->load( array( 'ultralight', 'titanium', 'stove' ) );
	$occs = occurrences_in( $reader->occurrences( array( 'ultralight', 'titanium', 'stove' ) ) );

	expect( $occs )->toHaveCount( 60 )
		->and( $wpdb->log )->toBe( array() );

	$lock->release();
} );

it( 'enforces IndexState invariants at construction', function () {
	$bp       = new Blueprint( Tables::LAYOUT, 'en_US', 'test', new Corpus( array( 'post' ), array( 'publish' ), array(), array() ) );
	$reading  = new Generation( 1, $bp, Stage::READING );
	$complete = new Generation( 2, $bp, Stage::COMPLETE );

	expect( fn () => new IndexState( live: $reading ) )->toThrow( InvalidArgumentException::class )
		->and( fn () => new IndexState( next: $complete ) )->toThrow( InvalidArgumentException::class )
		->and( ( new IndexState( live: null, has_missed: true ) )->has_missed_changes() )->toBeFalse();
} );
