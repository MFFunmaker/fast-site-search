<?php

use FastSiteSearch\Indexing\Infrastructure\IndexCache;
use FastSiteSearch\Indexing\Infrastructure\OptionIndexStates;
use FastSiteSearch\Indexing\Infrastructure\Tables;
use FastSiteSearch\Indexing\Infrastructure\WpdbIndexReader;
use FastSiteSearch\Shared\Infrastructure\Cache;
use FastSiteSearch\Shared\Infrastructure\Database;

beforeEach( fn () => empty_site() );

it( 'caches index primitives in IndexCache and invalidates immediately when the index changes', function () {
	$id = a_post( 'Titanium alpine ultralight lantern', 'Compact rechargeable camp lantern for backcountry trekking' );

	$db    = new Database( $GLOBALS['wpdb'] );
	$live  = ( new OptionIndexStates( $db, $GLOBALS['wpdb']->options ) )->current()->searchable();
	$table = new Tables( $db, $GLOBALS['wpdb']->prefix, $live->number );
	$cache = new IndexCache( $table->terms, use_primitives: true );

	// First reader populates persistent cache primitives (metadata, stems, prefixes, typos, postings).
	$cold = new WpdbIndexReader( $db, $table, $live->blueprint, retain_postings: false, cache: $cache );
	expect( $cold->posts() )->toBe( 1 )
		->and( $cold->terms_with_stems( array( 'titanium' ) ) )->toHaveCount( 1 )
		->and( $cold->terms_starting_with( 'ti', 10 ) )->not->toBeEmpty()
		->and( $cold->terms_near( 'titanim', 1 ) )->not->toBeEmpty();
	$cold->load( array( 'titanium' ) );

	// Second brand-new reader hits IndexCache with ZERO database queries!
	$warm    = new WpdbIndexReader( $db, $table, $live->blueprint, retain_postings: false, cache: $cache );
	$queries = own_statements(
		function () use ( $warm ): void {
			expect( $warm->posts() )->toBe( 1 )
				->and( $warm->terms_with_stems( array( 'titanium' ) ) )->toHaveCount( 1 )
				->and( $warm->terms_starting_with( 'ti', 10 ) )->not->toBeEmpty()
				->and( $warm->terms_near( 'titanim', 1 ) )->not->toBeEmpty();
			$warm->load( array( 'titanium' ) );
			expect( iterator_to_array( $warm->occurrences( 'titanium' ) ) )->not->toBeEmpty();
		}
	);

	expect( $queries )->toBe( array() );

	// Updating the post bumps Cache::GROUP so a fresh reader sees the new term immediately.
	wp_update_post( array( 'ID' => $id, 'post_title' => 'Merino wool base layer' ) );
	end_request();

	$after = new WpdbIndexReader( $db, $table, $live->blueprint, retain_postings: false, cache: $cache );
	expect( $after->terms_with_stems( array( 'merino' ) ) )->toHaveCount( 1 )
		->and( $after->terms_with_stems( array( 'titanium' ) ) )->toBe( array() );
} );

it( 'keeps search result cache warm across non-searchable post churn and invalidates on searchable edits', function () {
	$id = a_post( 'Cascade ultralight shelter' );

	// Prime intra-request search result cache.
	$first = new WP_Query( array( 's' => 'cascade', 'fields' => 'ids', 'cache_results' => true ) );
	expect( $first->posts )->toBe( array( $id ) );

	$version_before = Cache::results_version();

	// Creating a non-searchable draft (simulating orders, revisions, auto-drafts) must NOT bump Cache::RESULTS_GROUP!
	wp_insert_post( array( 'post_title' => 'Internal order #991', 'post_status' => 'draft', 'post_type' => 'post' ) );

	expect( Cache::results_version() )->toBe( $version_before );

	// Duplicate query hits cache with zero index queries!
	$second_queries = own_statements(
		function () use ( $id ): void {
			$second = new WP_Query( array( 's' => 'cascade', 'fields' => 'ids', 'cache_results' => true ) );
			expect( $second->posts )->toBe( array( $id ) );
		}
	);
	expect( $second_queries )->toBe( array() );

	// Editing the searchable post bumps Cache::RESULTS_GROUP immediately so stale results are never served.
	wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
	expect( Cache::results_version() )->not->toBe( $version_before );
	expect( ( new WP_Query( array( 's' => 'cascade', 'fields' => 'ids', 'cache_results' => true ) ) )->posts )->toBe( array() );
} );
