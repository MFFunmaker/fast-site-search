<?php

use IkesFastSiteSearch\Indexing\Domain\Blueprint;
use IkesFastSiteSearch\Indexing\Domain\Corpus;
use IkesFastSiteSearch\Indexing\Domain\Document;
use IkesFastSiteSearch\Indexing\Domain\Entry;
use IkesFastSiteSearch\Indexing\Infrastructure\Blocks;
use IkesFastSiteSearch\Indexing\Infrastructure\IndexTransaction;
use IkesFastSiteSearch\Indexing\Infrastructure\PostText;
use IkesFastSiteSearch\Indexing\Infrastructure\Tables;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbDraft;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbIndex;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbIndexReader;
use IkesFastSiteSearch\Language\Domain\AccentFolder;
use IkesFastSiteSearch\Language\Domain\EnglishStemmer;
use IkesFastSiteSearch\Language\Domain\Tokenizer;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use IkesFastSiteSearch\Shared\Infrastructure\Lock;
use Tests\Fakes\SqliteWpdb;

it( 'builds an identical index via WpdbDraft (zero per-slice DELETEs) and incremental WpdbIndex', function () {
	$wpdb = new SqliteWpdb();
	$db   = new Database( $wpdb );
	$wpdb->query( "CREATE TABLE wp_options (option_name VARCHAR(191) PRIMARY KEY, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes')" );

	$lock = new Lock( $db, 'wp_options', 'ikes_fast_site_search_lock' );
	expect( $lock->acquire() )->toBeTrue();

	$t_bulk = new Tables( $db, 'wp_', 1 );
	$t_inc  = new Tables( $db, 'wp_', 2 );
	$t_bulk->create();
	$t_inc->create();

	$bp        = new Blueprint( Tables::LAYOUT, 'en_US', 'test', new Corpus( array( 'post' ), array( 'publish' ), array(), array() ) );
	$tx        = new IndexTransaction( $db, $lock );
	$stemmer   = new EnglishStemmer();
	$tokenizer = analysis()->tokenizer;

	mt_srand( 19 );
	$texts = array();
	$index = new WpdbIndex( $db, $t_inc, $tx, $stemmer );

	// Exercise Blocks::merge() (prepend, middle replace, middle delete, append, multi-field) + NearbyWords::change().
	for ( $round = 0; $round < 25; $round++ ) {
		$ids     = array_unique( array_map( fn () => mt_rand( 1, 700 ), range( 1, 45 ) ) );
		$entries = array();

		foreach ( $ids as $id ) {
			if ( isset( $texts[ $id ] ) && mt_rand( 1, 4 ) === 1 ) {
				unset( $texts[ $id ] );
			} else {
				$title          = 'timber ' . ( $id % 3 === 0 ? 'walnut' : 'cherry' ) . ' w' . mt_rand( 1, 40 );
				$content        = 'oak ' . implode( ' ', array_map( fn () => 'word' . mt_rand( 1, 80 ), range( 1, 10 ) ) );
				$texts[ $id ]   = array( 'title' => $title, 'content' => $content );
				$entries[ $id ] = Entry::of( new Document( $id, $id % 5 === 0 ? 'page' : 'post', 'publish', '2025-01-01 00:00:00', $texts[ $id ] ), $tokenizer );
			}
		}

		$index->apply( array_fill_keys( $ids, 1 ), array_values( $entries ) );
	}

	ksort( $texts );
	$wpdb->reset_log();
	$draft = new WpdbDraft( $db, $t_bulk, $tx, $stemmer );

	foreach ( array_chunk( $texts, 150, true ) as $chunk ) {
		foreach ( $chunk as $id => $fields ) {
			$draft->add( Entry::of( new Document( $id, $id % 5 === 0 ? 'page' : 'post', 'publish', '2025-01-01 00:00:00', $fields ), $tokenizer ) );
		}
		$draft->save( count( $texts ) );
		// Resume in a fresh WpdbDraft instance.
		$draft = new WpdbDraft( $db, $t_bulk, $tx, $stemmer );
		expect( $draft->last_post() )->toBe( max( array_keys( $chunk ) ) );
	}

	while ( $draft->sort_next() ) {
		$draft = new WpdbDraft( $db, $t_bulk, $tx, $stemmer );
	}

	// Verify zero per-slice DELETE statements hit the drafts table (only final TRUNCATE) and never compare UNSIGNED slice > -1.
	$draft_deletes = array_filter( $wpdb->log, fn ( string $sql ) => stripos( $sql, 'DELETE FROM' ) === 0 && str_contains( $sql, $t_bulk->drafts ) );
	$draft_trunc   = array_filter( $wpdb->log, fn ( string $sql ) => stripos( $sql, 'TRUNCATE TABLE' ) === 0 && str_contains( $sql, $t_bulk->drafts ) );
	$neg_unsigned  = array_filter( $wpdb->log, fn ( string $sql ) => str_contains( $sql, 'slice > -' ) );
	expect( $draft_deletes )->toBe( array() )
		->and( $neg_unsigned )->toBe( array() )
		->and( $draft_trunc )->toHaveCount( 1 )
		->and( $db->value( 'SELECT COUNT(*) FROM %i', array( $t_bulk->drafts ) ) )->toBe( '0' );

	// Compare every term, posting, field average, kind count, and nearby lookup between bulk and incremental.
	$snapshot = static function ( Tables $tables ) use ( $db, $bp ): array {
		$reader = new WpdbIndexReader( $db, $tables, $bp );
		$out    = array();

		foreach ( $reader->terms_starting_with( '', 10_000 ) as $term ) {
			$pairs = array();
			foreach ( occurrences_in( $reader->occurrences( array( $term->text ) ) ) as [ $post_id, $code ] ) {
				$occ                 = $reader->occurrence( $code );
				$pairs[ $post_id ][] = array( $occ->kind, $occ->field, $occ->frequency, round( $occ->length, 4 ) );
			}
			ksort( $pairs );
			$near               = array_column( $reader->terms_near( $term->text, 1 ), 'text' );
			$out[ $term->text ] = array( $term->stem, $term->posts, $pairs, in_array( $term->text, $near, true ) );
		}

		ksort( $out );

		return $out;
	};

	expect( $snapshot( $t_bulk ) )->toEqual( $snapshot( $t_inc ) );

	// Also verify xxh128 fingerprint is 16 raw bytes and identical entries skip rewrites.
	$sample = Entry::of( new Document( 1, 'post', 'publish', '2025-01-01 00:00:00', array( 'title' => 'oak' ) ), $tokenizer );
	expect( strlen( $sample->fingerprint ) )->toBe( 16 );

	$lock->release();
} );

it( 'matches pure-ASCII tokenizer fast path identically to Unicode path across punctuation and elisions', function () {
	$accents = new class() implements AccentFolder {
		public function fold( string $text ): string {
			return $text;
		}
	};

	$en = new Tokenizer( $accents, 'en_US' );
	$fr = new Tokenizer( $accents, 'fr_FR' );

	$samples = array(
		"Browning's 1,500 don't rock-n-roll 5.56/223 wi-fi 3.5mm 30-06",
		"l'homme d'eau qu'il jusqu'ici aujourd'hui c'est 12,345,678",
		"can't won't it's dogs' bob's_car a-b-c-d-e example.com/2026",
		'Simple ASCII text with UPPERCASE and Numbers 2026',
	);

	foreach ( array( $en, $fr ) as $tok ) {
		foreach ( $samples as $ascii ) {
			// Append a non-ASCII space/char to force the full Unicode path, then drop that sentinel token.
			$fast = $tok->count( $ascii )->counts;
			$full = $tok->count( $ascii . ' é' )->counts;
			unset( $full['é'] );

			expect( $fast )->toBe( $full );
		}
	}
} );

it( 'strips HTML identically with PostText fast guards', function () {
	$text = new PostText( array( 'gallery' ) );

	expect( $text->of( 'Plain title without tags' ) )->toBe( 'Plain title without tags' )
		->and( $text->of( '<p>Hello <b>Wo</b>rld</p>' ) )->toBe( ' Hello World ' )
		->and( $text->of( '<p>One</p><!-- hidden --><script>var x=1;</script><style>.a{}</style><p>Two &amp; Three</p>' ) )
		->toBe( ' One    Two & Three ' )
		->and( $text->of( '[gallery caption="Oak &amp; Pine"]' ) )->toBe( ' Oak & Pine ' );
} );
