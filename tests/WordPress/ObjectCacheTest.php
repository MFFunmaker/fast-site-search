<?php

/**
 * What the plugin keeps in WordPress's object cache, and what happens when that is out of date. With REDIS=1 in the lab these tests
 * have a real one, which outlives a request.
 *
 * A kept page needs one statement about the index, for the revision that it has now.
 */

use IkesFastSiteSearch\Searching\Infrastructure\PostFilter;
use IkesFastSiteSearch\Shared\Infrastructure\Cache;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

beforeEach( fn () => empty_site() );

/**
 * A process that doesn't reach the object cache, as when PHP has no extension for Redis on the command line.
 */
function without_object_cache( string $code ): string {
	$code = 'define( "WP_REDIS_DISABLED", true ); $_SERVER["HTTP_HOST"] = "example.test"; define( "DISABLE_WP_CRON", true ); require getenv( "WP_TESTS_PATH" ) . "/wp-load.php"; ' . $code;
	exec( escapeshellarg( PHP_BINARY ) . ' -d memory_limit=256M -d display_errors=1 -r ' . escapeshellarg( $code ) . ' 2>&1', $output );
	// Only what this process itself remembers. An object cache stays as it is.
	wp_cache_flush();
	new_request();

	return implode( "\n", $output );
}

it( 'finds what a process has saved that could not tell the object cache', function () {
	$id = a_post( 'Oak bench' );
	expect( found( 'bench' ) )->toBe( array( $id ) )->and( found( 'walnut' ) )->toBe( array() );

	$new = (int) without_object_cache( 'echo wp_insert_post( array( "post_title" => "Walnut bench", "post_type" => "page", "post_status" => "publish" ) );' );

	// The first page of the site, so the index has a kind of post that it didn't have before.
	expect( found( 'walnut' ) )->toBe( array( $new ) )
		->and( found( 'bench' ) )->toEqualCanonicalizing( array( $id, $new ) );
} );

it( 'goes on with a new index that the object cache has not heard of', function () {
	$id  = a_post( 'Oak bench' );
	$old = wp_load_alloptions();

	$listeners = array_column( $GLOBALS['wp_filter']['ikes_fast_site_search_work']->callbacks[10], 'function' );
	( new ReflectionFunction( reset( $listeners ) ) )->getClosureThis()->rebuild( fn () => null );
	$live = get_option( 'ikes_fast_site_search_index' );
	// The old one is kept for a moment, for those who are reading it.
	check_everything();
	$now = get_option( 'ikes_fast_site_search_index' );
	wp_cache_set( 'alloptions', $old, 'options' );
	new_request();
	expect( get_option( 'ikes_fast_site_search_index' ) )->not->toBe( $live );

	$is_by_index = false;
	expect( warnings_of( function () use ( $id, &$is_by_index ) { expect( found( 'bench' ) )->toBe( array( $id ) ); $is_by_index = is_answered( array( 's' => 'bench' ) ); } ) )->toBe( array() )
		->and( $is_by_index )->toBeTrue()
		// Whoever comes next doesn't have to find that out again.
		->and( get_option( 'ikes_fast_site_search_index' ) )->toBe( $now );
} );

it( 'hears of an index within an hour when the object cache has not', function () {
	$id                                   = a_post( 'Oak bench' );
	$old                                  = wp_load_alloptions();
	$old['ikes_fast_site_search_index'] = '{"live":null,"next":null,"missed":false}';
	wp_cache_set( 'alloptions', $old, 'options' );
	new_request();
	expect( is_answered( array( 's' => 'bench' ) ) )->toBeFalse();

	hourly_check();
	new_request();
	expect( is_answered( array( 's' => 'bench' ) ) )->toBeTrue()->and( found( 'bench' ) )->toBe( array( $id ) );
} );

it( 'finds a post also when PHP ends right after it was indexed', function () {
	a_post( 'Oak bench' );
	expect( found( 'walnut' ) )->toBe( array() );

	// Nothing after the end of the transaction is done.
	$code = '$has_index = false; add_filter( "query", function ( $sql ) use ( &$has_index ) { static $is_over = false; if ( $is_over ) { posix_kill( getmypid(), 9 ); } $has_index = $has_index || str_contains( $sql, "_terms" ); $is_over = $has_index && str_starts_with( $sql, "COMMIT" ); return $sql; } );'
		. 'echo wp_insert_post( array( "post_title" => "Walnut bench", "post_type" => "page", "post_status" => "publish" ) ), " "; do_action( "shutdown" ); echo "still here";';
	$said = without_object_cache( $code );
	expect( $said )->not->toContain( 'still here' )
		->and( found( 'walnut' ) )->toBe( array( (int) $said ) );
} )->skip( ! function_exists( 'posix_kill' ), 'Needs the PHP extension posix.' );

it( 'keeps nothing right after a change when a copy of the database may be behind', function () {
	$id   = a_post( 'Oak bench' );
	$wpdb = $GLOBALS['wpdb'];
	// What HyperDB and LudicrousDB have.
	$GLOBALS['wpdb'] = new class( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST ) extends wpdb {
		public function send_reads_to_masters(): void {}
	};
	$GLOBALS['wpdb']->set_prefix( $wpdb->base_prefix );
	$GLOBALS['wpdb']->set_blog_id( get_current_blog_id() );
	$was  = wp_using_ext_object_cache( true );
	$read = function () use ( $id ) {
		new_request();

		// How often the word is looked up.
		return count( preg_grep( '/SELECT first, terms/', own_statements( fn () => expect( found( 'bench' ) )->toBe( array( $id ) ) ) ) );
	};

	try {
		expect( $read() )->toBe( 1 )->and( $read() )->toBe( 1 );

		// Eleven seconds later.
		foreach ( array( 'posts', 'terms', Cache::GROUP ) as $group ) {
			wp_cache_set( 'last_changed', '0.5 ' . ( time() - 11 ), $group );
		}

		wp_cache_set( 'followed', wp_cache_get( 'last_changed', 'posts' ), Cache::GROUP );
		expect( $read() )->toBe( 1 )->and( $read() )->toBe( 0 );
	} finally {
		$GLOBALS['wpdb'] = $wpdb;
		wp_using_ext_object_cache( (bool) $was );
	}
} );

it( 'shows the new title also when somebody has read the post right before it was saved', function () {
	$id  = a_post( 'Oak bench' );
	$was = wp_using_ext_object_cache( true );
	get_post( $id );
	$read = clone wp_cache_get( $id, 'posts' );

	try {
		wp_update_post( array( 'ID' => $id, 'post_title' => 'Walnut bench' ) );
		wp_cache_set( $id, $read, 'posts' );
		end_request();

		expect( array_column( ( new WP_Query( array( 's' => 'walnut' ) ) )->posts, 'post_title' ) )->toBe( array( 'Walnut bench' ) );
	} finally {
		wp_using_ext_object_cache( (bool) $was );
	}
} );

it( 'leaves the text of a post that is in the cache alone', function () {
	$id = a_post( 'Oak bench' );
	get_post( $id );
	// Somebody saves the post between the moment when a search has read it and the one when it puts that into the cache.
	$save = function ( string $sql ) use ( $id ) {
		if ( ! str_contains( $sql, 'post_password' ) || ! preg_match( '/^SELECT \S+\.\* /', $sql ) ) {
			return $sql;
		}

		wp_cache_delete( $id, 'posts' );

		return (string) preg_replace( '/^SELECT (\S+)\.\* /', "SELECT $1.*, 'Old bench' AS post_title ", $sql );
	};

	with_filter( 'query', $save, fn () => new WP_Query( array( 's' => 'bench' ) ) );
	expect( get_post( $id )->post_title )->toBe( 'Oak bench' );
} );

it( 'changes no option that WordPress reads on every page when a post is saved', function () {
	a_post( 'Oak bench' );
	$options = fn () => $GLOBALS['wpdb']->get_results( "SELECT option_name, option_value FROM {$GLOBALS['wpdb']->options} WHERE option_name NOT IN ( 'cron' ) AND option_name NOT LIKE '%transient%' ORDER BY option_name", ARRAY_N );
	$before  = $options();

	a_post( 'Walnut bench', '', array( 'post_type' => 'page' ) );
	expect( $options() )->toBe( $before );
} );

// WordPress keeps what its own statement has found until a post changes, and here none does.
it( 'finds by a phrase what another plugin lets visitors find at this moment', function () {
	$ids    = array( a_post( 'Chair', 'Made of larch.' ), a_post( 'Table', 'Made of larch.' ), a_post( 'Bench', 'Made of larch.' ) );
	$hidden = array();
	$hide   = function ( int ...$now_hidden ) use ( &$hidden, $ids ): void {
		$hidden = $now_hidden;
		do_action( 'ikes_fast_site_search_reindex', $ids );
		end_request();
	};

	with_filter(
		'ikes_fast_site_search_post_ids',
		function ( array $post_ids ) use ( &$hidden ): array {
			return array_diff( $post_ids, $hidden );
		},
		function () use ( $hide, $ids ) {
			foreach ( array( array( $ids[0] ), array( $ids[0], $ids[1] ), array( $ids[1] ) ) as $now_hidden ) {
				$hide( ...$now_hidden );
				$expected = array_values( array_diff( $ids, $now_hidden ) );

				expect( found( 'larch' ) )->toEqualCanonicalizing( $expected )
					->and( found( '"made of larch"' ) )->toEqualCanonicalizing( $expected );
			}
		}
	);
} );

it( 'keeps few lists of posts, however many conditions visitors think of', function () {
	$ids    = array( a_post( 'Oak bench' ), a_post( 'Elm bench' ) );
	$keys   = array();
	$keep   = function ( int $author, string $version ) use ( $ids ): array {
		$filter = new PostFilter( new Database( $GLOBALS['wpdb'] ), 'ID', $GLOBALS['wpdb']->posts, "post_author = $author AND post_status = 'publish'", $version );

		// So many are asked for with one statement about all posts of the site.
		return array_keys( array_filter( $filter->keep( array_fill_keys( array( ...$ids, ...range( 1_000_001, 1_002_000 ) ), true ) ) ) );
	};
	$statements = function ( Closure $work ): int {
		$count = 0;
		with_filter( 'query', function ( string $sql ) use ( &$count ) { $count += (int) str_contains( $sql, 'BIT_OR' ); return $sql; }, $work );

		return $count;
	};
	wp_update_post( array( 'ID' => $ids[1], 'post_author' => 7 ) );

	expect( $statements( fn () => expect( $keep( 7, 'a' ) )->toBe( array( $ids[1] ) ) ) )->toBe( 1 )
		->and( $statements( fn () => expect( $keep( 7, 'a' ) )->toBe( array( $ids[1] ) ) ) )->toBe( 0 )
		// With another version something may have changed.
		->and( $statements( fn () => expect( $keep( 7, 'b' ) )->toBe( array( $ids[1] ) ) ) )->toBe( 1 )
		->and( $statements( fn () => expect( $keep( 9, 'b' ) )->toBe( array() ) ) )->toBe( 1 )
		->and( $statements( fn () => expect( $keep( 9, 'b' ) )->toBe( array() ) ) )->toBe( 0 );

	for ( $author = 100; $author < 200; $author++ ) {
		$keep( $author, 'b' );
	}

	$kept = array_filter( array_map( fn ( int $i ) => wp_cache_get( "posts:$i", Cache::GROUP ), range( 0, 200 ) ) );
	expect( count( $kept ) )->toBeLessThanOrEqual( 16 )->toBeGreaterThan( 8 )
		->and( $keep( 7, 'b' ) )->toBe( array( $ids[1] ) );
} );

it( 'keeps a page while drafts are saved, and not when one of its posts changes', function () {
	$id = a_post( 'Cascade ultralight shelter' );

	$first = new WP_Query( array( 's' => 'cascade', 'fields' => 'ids', 'cache_results' => true ) );
	expect( $first->posts )->toBe( array( $id ) );

	$version_before = Cache::results_version();

	// As orders, revisions and drafts are.
	wp_insert_post( array( 'post_title' => 'Internal order #991', 'post_status' => 'draft', 'post_type' => 'post' ) );

	expect( Cache::results_version() )->toBe( $version_before );

	$second_queries = own_statements(
		function () use ( $id ): void {
			$second = new WP_Query( array( 's' => 'cascade', 'fields' => 'ids', 'cache_results' => true ) );
			expect( $second->posts )->toBe( array( $id ) );
		}
	);
	expect( $second_queries )->toHaveCount( 1 );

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
		->and( own_statements( $search ) )->toHaveCount( 1 );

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
	expect( own_statements( $places ) )->toHaveCount( 1 );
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
