<?php

use IkesFastSiteSearch\Indexing\Domain\Blueprint;
use IkesFastSiteSearch\Indexing\Domain\Corpus;
use IkesFastSiteSearch\Indexing\Domain\Document;
use IkesFastSiteSearch\Indexing\Domain\Entry;
use IkesFastSiteSearch\Indexing\Infrastructure\IndexTransaction;
use IkesFastSiteSearch\Indexing\Infrastructure\NearbyWords;
use IkesFastSiteSearch\Indexing\Infrastructure\PostingBlock;
use IkesFastSiteSearch\Indexing\Infrastructure\Tables;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbDraft;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbIndexReader;
use IkesFastSiteSearch\Language\Domain\EnglishStemmer;
use IkesFastSiteSearch\Searching\Domain\Breadth;
use IkesFastSiteSearch\Searching\Domain\Clause;
use IkesFastSiteSearch\Searching\Domain\Closeness;
use IkesFastSiteSearch\Searching\Domain\Eligibility;
use IkesFastSiteSearch\Searching\Domain\Engine;
use IkesFastSiteSearch\Searching\Domain\KnownTerm;
use IkesFastSiteSearch\Searching\Domain\Occurrence;
use IkesFastSiteSearch\Searching\Domain\Occurrences;
use IkesFastSiteSearch\Searching\Domain\Ranking;
use IkesFastSiteSearch\Searching\Domain\Reading;
use IkesFastSiteSearch\Searching\Domain\Relevance;
use IkesFastSiteSearch\Searching\Domain\Requirement;
use IkesFastSiteSearch\Searching\Domain\Synonyms;
use IkesFastSiteSearch\Searching\Infrastructure\IndexOccurrences;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use IkesFastSiteSearch\Shared\Infrastructure\Lock;
use Tests\Fakes\SqliteWpdb;

it( 'packs the postings of a term small and gives back exactly the same', function ( array $postings, int $bytes ) {
	$plain = pack( 'V*', ...array_merge( ...$postings ) );
	$block = PostingBlock::pack( $plain );

	// Each block also has four bytes that tell whether the others are all right.
	expect( strlen( $block ) )->toBe( $bytes + 4 )
		->and( PostingBlock::postings( $block ) )->toBe( $plain )
		->and( occurrences_in( array( PostingBlock::unpack( $block ) ) ) )->toBe( $postings );
} )->with(
	array(
		'one post'                 => array( array( array( 7, 99 ) ), 10 ),
		'two fields of a post'     => array( array( array( 7, 99 ), array( 7, 100 ) ), 5 + 2 * 5 ),
		'the highest numbers'      => array( array( array( 1, 5 ), array( 4_294_967_295, 4_294_967_295 ) ), 5 + 2 * 8 ),
		'few codes'                => array( array_map( fn ( int $i ) => array( 3 * $i, 1000 + $i % 5 ), range( 1, 500 ) ), 6 + 5 * 4 + 500 * 2 ),
		'few codes, posts apart'   => array( array_map( fn ( int $i ) => array( 300 * $i, 1000 + $i % 5 ), range( 1, 500 ) ), 6 + 5 * 4 + 500 * 3 ),
		'as many codes as a byte'  => array( array_map( fn ( int $i ) => array( 3 * $i, 1000 + $i % 255 ), range( 1, 500 ) ), 6 + 255 * 4 + 500 * 2 ),
		'one more than that'       => array( array_map( fn ( int $i ) => array( 3 * $i, 1000 + $i % 256 ), range( 1, 500 ) ), 5 + 500 * 5 ),
		'another code everywhere'  => array( array_map( fn ( int $i ) => array( 300 * $i, 1000 + $i ), range( 1, 500 ) ), 5 + 500 * 6 ),
	)
);

it( 'notices that a packed block was cut off or changed anywhere', function ( array $postings ) {
	$block  = PostingBlock::pack( pack( 'V*', ...$postings ) );
	$unseen = array();

	for ( $i = 0, $length = strlen( $block ); $i < $length; $i++ ) {
		$changed       = $block;
		$changed[ $i ] = ~$changed[ $i ];

		foreach ( array( "cut to $i bytes" => substr( $block, 0, $i ), "byte $i changed" => $changed ) as $damage => $damaged ) {
			try {
				PostingBlock::unpack( $damaged );
				$unseen[] = $damage;
			} catch ( RuntimeException ) {
				continue;
			}
		}
	}

	expect( $unseen )->toBe( array() );
} )->with( array(
	'one post'               => array( array( 7, 99 ) ),
	'few codes'              => array( array_merge( ...array_map( fn ( int $i ) => array( 3 * $i, 1000 + $i % 5 ), range( 1, 200 ) ) ) ),
	'another one everywhere' => array( array_merge( ...array_map( fn ( int $i ) => array( 300 * $i, 1000 + $i ), range( 1, 200 ) ) ) ),
) );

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

	$lock = new Lock( $db, 'wp_options', 'ikes_fast_site_search_lock' );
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

it( 'ranks one part of the posts after the other as if it was all at once, and looks up common words only for posts that can still win', function () {
	$wpdb = new SqliteWpdb();
	$db   = new Database( $wpdb );
	$wpdb->query( "CREATE TABLE wp_options (option_name VARCHAR(191) PRIMARY KEY, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes')" );

	$lock = new Lock( $db, 'wp_options', 'ikes_fast_site_search_lock' );
	expect( $lock->acquire() )->toBeTrue();

	$tables = new Tables( $db, 'wp_', 5 );
	$tables->create( defer_indexes: true );

	$bp        = new Blueprint( Tables::LAYOUT, 'en_US', 'test', new Corpus( array( 'post' ), array( 'publish' ), array(), array() ) );
	$tokenizer = analysis()->tokenizer;
	$draft     = new WpdbDraft( $db, $tables, new IndexTransaction( $db, $lock ), new EnglishStemmer() );
	$filler    = str_repeat( 'filler ', 80 );

	// 25 posts have all words in the title. The others have some of them once in a long text, and hundreds are equally good.
	for ( $i = 0; $i < 3600; $i++ ) {
		$is_best = $i >= 1000 && $i < 1025;
		$fields  = array(
			'title'   => $is_best ? 'alpha beta gamma delta the' : 'unrelated heading',
			'content' => $is_best ? 'alpha beta gamma delta the short' : "{$filler}alpha " . ( $i % 2 === 0 ? 'beta ' : '' ) . ( $i % 3 === 0 ? 'gamma ' : '' ) . 'the',
		);

		$draft->add( Entry::of( new Document( 100 + $i * 11, 'post', 'publish', '2025-01-01 00:00:00', $fields ), $tokenizer ) );
	}

	// A site that was put together from several others can have such IDs.
	$draft->add( Entry::of( new Document( 4_294_967_295, 'post', 'publish', '2025-01-01 00:00:00', array( 'title' => 'unrelated', 'content' => "{$filler}alpha the" ) ), $tokenizer ) );
	$draft->save( 3601 );

	while ( $draft->sort_next() ) {
	}

	$reader      = new WpdbIndexReader( $db, $tables, $bp );
	$occurrences = new class( new IndexOccurrences( $reader ) ) implements Occurrences {
		/** In each part, the terms are so often at most. */
		public int $most = PHP_INT_MAX;

		/** @var array<string, int> For how many posts each term was looked up. */
		public array $looked_up = array();

		public function __construct( private readonly Occurrences $inner ) {}

		public function parts( array $terms, int $most ): array {
			return $this->inner->parts( $terms, min( $most, $this->most ) );
		}

		public function load( array $terms, ?array $only = null, int $first = 0, int $last = PHP_INT_MAX ): void {
			$this->inner->load( $terms, $only, $first, $last );
		}

		public function of( array $terms, ?array $only = null, int $first = 0, int $last = PHP_INT_MAX ): iterable {
			foreach ( $terms as $term ) {
				$this->looked_up[ $term ] = ( $this->looked_up[ $term ] ?? 0 ) + ( $only === null ? 3601 : count( $only ) );
			}

			return $this->inner->of( $terms, $only, $first, $last );
		}

		public function count_posts( array $terms ): int {
			return $this->inner->count_posts( $terms );
		}

		public function evaluate_codes( array $codes, Engine $engine, Eligibility $eligibility ): array {
			return $this->inner->evaluate_codes( $codes, $engine, $eligibility );
		}

		public function release(): void {
			$this->inner->release();
		}

		public function meaning( int $code ): Occurrence {
			return $this->inner->meaning( $code );
		}
	};

	$eligibility = new class() implements Eligibility {
		public function allows( string $type, string $status ): bool {
			return true;
		}

		public function filter( array $scores ): array {
			return $scores;
		}
	};

	$synonyms = Synonyms::of( array(), $tokenizer, new EnglishStemmer() );
	$terms    = array_column( $reader->terms_starting_with( '', 1000 ), null, 'text' );
	$clause   = fn ( string $word ) => new Clause( $word, array( Reading::empty()->with( new KnownTerm( $word, $terms[ $word ]->stem, $terms[ $word ]->posts ), Closeness::SAME ) ) );
	$engine   = fn ( float $title, float $content ) => new Engine( array( 'title' => $title, 'content' => $content ), $synonyms, array( 'the', 'filler' ) );
	$rank     = function ( array $words, Engine $engine, Breadth $breadth, ?int $most, int $in_part, int $posts = 3601 ) use ( $occurrences, $eligibility, $clause ): Ranking {
		$occurrences->most      = $in_part;
		$occurrences->looked_up = array();

		return ( new Relevance( $occurrences, $engine, $eligibility, $posts ) )->rank( Requirement::of( array_map( $clause, $words ), $engine ), $breadth, $most );
	};

	expect( count( $occurrences->parts( array( 'alpha' ), 700 ) ) )->toBeGreaterThan( 3 )
		->and( $occurrences->parts( array( 'alpha' ), 7000 ) )->toBe( array( array( 0, PHP_INT_MAX ) ) );

	foreach ( array( $engine( 5, 1 ), $engine( 10, 1 ), $engine( 0, 5 ) ) as $one ) {
		foreach ( array( array( 'alpha', 'the' ), array( 'alpha', 'beta', 'gamma', 'the' ) ) as $words ) {
			foreach ( Breadth::cases() as $breadth ) {
				$all = $rank( $words, $one, $breadth, null, PHP_INT_MAX );

				foreach ( array( 700, PHP_INT_MAX ) as $in_part ) {
					$best = $rank( $words, $one, $breadth, 10, $in_part );

					expect( $best->best( 0, 10 ) )->toBe( $all->best( 0, 10 ) )
						->and( $best->total() )->toBe( $all->total() )
						->and( $rank( $words, $one, $breadth, null, $in_part )->best( 0, null ) )->toBe( $all->best( 0, null ) );
				}
			}
		}
	}

	$rank( array( 'alpha', 'beta', 'gamma', 'the' ), $engine( 5, 1 ), Breadth::WIDEST, 10, PHP_INT_MAX );
	expect( $occurrences->looked_up )->toEqual( array( 'gamma' => 3601, 'beta' => 3601, 'alpha' => 25, 'the' => 25 ) );

	// The order in which the parts of a score are added up can change its last digit, and then equal posts would change places
	// from one page to the next. That depends on the numbers, so this tries some.
	foreach ( range( 3601, 3640 ) as $posts ) {
		foreach ( array( 700, PHP_INT_MAX ) as $in_part ) {
			expect( $rank( array( 'gamma', 'the', 'filler' ), $engine( 5, 1 ), Breadth::WIDEST, 100, $in_part, $posts )->best( 0, 100 ) )
				->toBe( $rank( array( 'gamma', 'the', 'filler' ), $engine( 5, 1 ), Breadth::WIDEST, null, PHP_INT_MAX, $posts )->best( 0, 100 ) );
		}
	}

	$lock->release();
} );
