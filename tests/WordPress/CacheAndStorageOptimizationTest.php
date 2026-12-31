<?php

use IkesFastSiteSearch\Indexing\Domain\Blueprint;
use IkesFastSiteSearch\Indexing\Domain\Corpus;
use IkesFastSiteSearch\Indexing\Domain\Generation;
use IkesFastSiteSearch\Indexing\Infrastructure\IndexCache;
use IkesFastSiteSearch\Indexing\Infrastructure\OptionIndexStates;
use IkesFastSiteSearch\Indexing\Infrastructure\Tables;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbIndexReader;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbStorage;
use IkesFastSiteSearch\Language\Domain\EnglishStemmer;
use IkesFastSiteSearch\Shared\Infrastructure\Cache;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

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
			expect( occurrences_in( $warm->occurrences( array( 'titanium' ) ) ) )->toHaveCount( 1 );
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

it( 'keeps no page of a term that other posts have by now, also when the index has nothing of that taxonomy', function () {
	register_taxonomy( 'shelf', 'post', array( 'public' => false ) );
	$ids    = array( a_post( 'Cascade shelter' ), a_post( 'Cascade lantern' ) );
	$shelf  = array( array( 'taxonomy' => 'shelf', 'field' => 'slug', 'terms' => 'upper' ) );
	$search = fn () => ( new WP_Query( array( 's' => 'cascade', 'fields' => 'ids', 'cache_results' => true, 'tax_query' => $shelf ) ) )->posts;

	wp_set_object_terms( $ids[0], 'upper', 'shelf' );
	expect( $search() )->toBe( array( $ids[0] ) )
		->and( own_statements( $search ) )->toBe( array() );

	wp_set_object_terms( $ids[1], 'upper', 'shelf' );
	expect( $search() )->toEqualCanonicalizing( $ids );

	unregister_taxonomy( 'shelf' );
} );

it( 'gives out no kept page with a post that was hidden while this plugin was not there', function ( array $change, array $query ) {
	$ids = array( a_post( 'Oak cabinet' ), a_post( 'Elm cabinet' ) );
	expect( found( 'cabinet', $query ) )->toEqualCanonicalizing( $ids );

	// As "wp post update --skip-plugins" does it.
	take_plugin_away();
	wp_update_post( array( 'ID' => $ids[0] ) + $change );
	new_request();

	expect( found( 'cabinet', $query ) )->toBe( array( $ids[1] ) );
} )->with( array(
	'made private'     => array( array( 'post_status' => 'private' ) ),
	'made a draft'     => array( array( 'post_status' => 'draft' ) ),
	'given a password' => array( array( 'post_password' => 'secret' ) ),
) )->with( array(
	'by relevance' => array( array() ),
	'by date'      => array( array( 'orderby' => 'date' ) ),
) );

it( 'gives out no kept page that a change made without this plugin has put out of date', function ( array $query, array $before, array $after ) {
	$ids    = array(
		a_post( 'Oak cabinet', '', array( 'menu_order' => 1, 'post_author' => 1, 'post_date' => '2020-01-01 00:00:00' ) ),
		a_post( 'Pine cabinet', '', array( 'menu_order' => 2, 'post_author' => 2, 'post_date' => '2020-01-02 00:00:00' ) ),
	);
	$places = fn () => array_map( fn ( int $id ) => array_search( $id, $ids, true ), found( 'cabinet', $query ) );
	new_request();
	expect( $places() )->toBe( $before );

	take_plugin_away();
	wp_update_post( array( 'ID' => $ids[0], 'post_title' => 'Willow cabinet', 'menu_order' => 3, 'post_author' => 2, 'post_date' => '2021-01-01 00:00:00', 'post_date_gmt' => '2021-01-01 00:00:00', 'edit_date' => true ) );
	new_request();
	// The plugin sees this change, but not the one before it.
	wp_insert_post( array( 'post_title' => 'A hall', 'post_status' => 'draft' ) );
	expect( $places() )->toBe( $after );

	// From here on it can be kept again, also when somebody saves a draft.
	new_request();
	wp_insert_post( array( 'post_title' => 'A room', 'post_status' => 'draft' ) );
	expect( own_statements( $places ) )->toBe( array() );
} )->with( array(
	'by title'      => array( array( 'orderby' => 'title', 'order' => 'ASC' ), array( 0, 1 ), array( 1, 0 ) ),
	'by date'       => array( array( 'orderby' => 'date', 'order' => 'ASC' ), array( 0, 1 ), array( 1, 0 ) ),
	'by menu order' => array( array( 'orderby' => 'menu_order', 'order' => 'ASC' ), array( 0, 1 ), array( 1, 0 ) ),
	'of an author'  => array( array( 'author' => 2, 'orderby' => 'ID', 'order' => 'ASC' ), array( 1 ), array( 0, 1 ) ),
	'of a year'     => array( array( 'year' => 2021 ), array(), array( 0 ) ),
) );

it( 'keeps no page from between two changes of a post in the same request', function () {
	$ids    = array( a_post( 'Oak cabinet', '', array( 'menu_order' => 1 ) ), a_post( 'Pine cabinet', '', array( 'menu_order' => 5 ) ) );
	$places = fn () => array_map( fn ( int $id ) => array_search( $id, $ids, true ), found( 'cabinet', array( 'orderby' => 'menu_order', 'order' => 'ASC' ) ) );
	new_request();

	wp_update_post( array( 'ID' => $ids[0], 'menu_order' => 3 ) );
	expect( $places() )->toBe( array( 0, 1 ) );

	wp_update_post( array( 'ID' => $ids[0], 'menu_order' => 9 ) );
	expect( $places() )->toBe( array( 1, 0 ) );
} );

it( 'keeps no page about the number of comments when there are more by now', function ( array $query, array $before, array $after ) {
	$ids     = array( a_post( 'Oak cabinet' ), a_post( 'Elm cabinet' ) );
	$comment = fn ( int $post_id ) => wp_insert_comment( array( 'comment_post_ID' => $post_id, 'comment_content' => wp_unique_id( 'Comment ' ), 'comment_approved' => 1 ) );
	$places  = fn () => array_map( fn ( int $id ) => array_search( $id, $ids, true ), found( 'cabinet', $query ) );

	$comment( $ids[0] );
	end_request();
	expect( $places() )->toBe( $before );

	$comment( $ids[1] );
	$comment( $ids[1] );
	end_request();
	expect( $places() )->toBe( $after );
} )->with( array(
	'most comments first' => array( array( 'orderby' => 'comment_count' ), array( 0, 1 ), array( 1, 0 ) ),
	'only those with any' => array( array( 'comment_count' => array( 'value' => 0, 'compare' => '>' ) ), array( 0 ), array( 1, 0 ) ),
) );

it( 'keeps no page that is about something other than the posts themselves when that has changed', function ( string $hook, string $sql, array $before, array $after ) {
	global $wpdb;
	$room   = wp_insert_post( array( 'post_title' => 'A room', 'post_status' => 'draft' ) );
	$ids    = array( a_post( 'Oak cabinet', '', array( 'post_parent' => $room ) ), a_post( 'Elm cabinet' ) );
	$sql    = str_replace( array( '{posts}', '{postmeta}' ), array( $wpdb->posts, $wpdb->postmeta ), $sql );
	$places = fn () => with_filter(
		$hook,
		fn ( string $usual ) => $hook === 'posts_where' ? "$usual AND $sql" : $sql,
		fn () => array_map( fn ( int $id ) => array_search( $id, $ids, true ), found( 'cabinet' ) )
	);

	update_post_meta( $ids[0], 'likes', 5 );
	update_post_meta( $ids[1], 'likes', 1 );
	end_request();
	expect( $places() )->toBe( $before );

	// The index has neither the one nor the other. Only one of them changes, because saving a post can renew more than it has to.
	if ( str_contains( $sql, 'likes' ) ) {
		update_post_meta( $ids[1], 'likes', 9 );
	} else {
		wp_update_post( array( 'ID' => $room, 'post_status' => 'pending' ) );
	}

	end_request();
	expect( $places() )->toBe( $after );
} )->with( array(
	'an order by a custom field' => array( 'posts_orderby', "( SELECT m.meta_value + 0 FROM {postmeta} m WHERE m.post_id = {posts}.ID AND m.meta_key = 'likes' ) DESC", array( 0, 1 ), array( 1, 0 ) ),
	'a condition on other posts' => array( 'posts_where', "{posts}.post_parent IN ( SELECT room.ID FROM {posts} room WHERE room.post_status = 'pending' )", array(), array( 0 ) ),
	'an order by other posts'    => array( 'posts_orderby', "COALESCE( ( SELECT room.post_status = 'draft' FROM {posts} room WHERE room.ID = {posts}.post_parent ), 0.5 ) DESC", array( 0, 1 ), array( 1, 0 ) ),
) );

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
		function () use ( $documents ) {
			$after = $documents->after( 0, 10 );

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
		->and( $with( 'SELECT ID, post_content FROM' ) )->toHaveCount( 1 )
		->and( $with( 'SELECT ID, post_content FROM' )[0] )->toContain( "ID IN ($ids[2])" );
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
