<?php

/**
 * What the owner has left out of the search, by rules or one by one: nobody finds it in any way, and who works on the site
 * still does, in the admin.
 */

use IkesFastSiteSearch\Searching\Domain\Rule;
use IkesFastSiteSearch\Searching\Infrastructure\PostsLeftOut;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

beforeEach( function () {
	empty_site();
	new_rest_server();
} );

afterEach( function () {
	unset( $GLOBALS['current_screen'] );
	wp_set_current_user( 0 );
	new_rest_server();
} );

/**
 * Its routes belong to the plugin of the request before.
 */
function new_rest_server(): void {
	$GLOBALS['wp_rest_server'] = null;
}

/**
 * Saves these rules in place of those before, as the settings page does.
 */
function leave_out( string ...$rules ): void {
	$user = get_current_user_id();
	wp_set_current_user( 1 );
	new_rest_server();
	$request = new WP_REST_Request( 'POST', '/ikes-fast-site-search/v1/settings' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( wp_json_encode( array( 'weights' => (object) array(), 'synonyms' => array(), 'left_out_types' => array(), 'meta_keys' => array(), 'rules' => $rules ) ) );
	$response = rest_do_request( $request );
	wp_set_current_user( $user );

	expect( $response->get_status() )->toBe( 200, (string) wp_json_encode( $response->get_data() ) );
	end_request();
}

/**
 * The line "Leave this out of the search" of a post.
 */
function leave_out_post( int $post_id, bool $is_left_out = true ): void {
	$is_left_out ? update_post_meta( $post_id, PostsLeftOut::SINGLE, '1' ) : delete_post_meta( $post_id, PostsLeftOut::SINGLE );
	end_request();
}

function a_term( string $name, int $parent = 0, string $taxonomy = 'category' ): int {
	return wp_insert_term( $name, $taxonomy, array( 'parent' => $parent ) )['term_id'];
}

function years_ago( int $years, string $and = '+0 days' ): string {
	return current_datetime()->setTime( 0, 0 )->modify( "-$years years" )->modify( $and )->format( 'Y-m-d H:i:s' );
}

/**
 * @param array<string, mixed> $query
 *
 * @return list<int>
 */
function asked_by_rest( string $route, array $query ): array {
	$request = new WP_REST_Request( 'GET', $route );
	$request->set_query_params( $query );

	return array_column( rest_do_request( $request )->get_data(), 'id' );
}

/**
 * @return list<int>
 */
function posts_with_comments( WP_Query $feed ): array {
	return array_map( fn ( WP_Comment $comment ) => (int) $comment->comment_post_ID, $feed->comments ?? array() );
}

it( 'keeps what is left out from visitors in every way that they can ask', function ( Closure $leave_out, Closure $ask ) {
	$above  = a_term( 'Reports' );
	$below  = a_term( 'Alps', $above );
	$parent = a_post( 'Staff', '', array( 'post_type' => 'page' ) );
	$shown  = a_post( 'Table', 'Made of oak.', array( 'post_date' => years_ago( 1 ) ) );
	$hidden = a_post( 'Bench', 'Made of oak.', array( 'post_date' => years_ago( 9 ), 'post_category' => array( $below ), 'post_parent' => $parent ) );

	foreach ( array( $shown, $hidden ) as $id ) {
		wp_insert_comment( array( 'comment_post_ID' => $id, 'comment_content' => 'Nice.', 'comment_approved' => 1 ) );
	}

	end_request();
	expect( $ask() )->toEqualCanonicalizing( array( $shown, $hidden ) );

	$work = fn () => with_filter(
		'ikes_fast_site_search_post_ids',
		$leave_out( $hidden, $above, $below, $parent ) ?? fn ( array $ids ) => $ids,
		function () use ( $ask, $hidden ) {
			// Only what another plugin keeps out has to be read again.
			do_action( 'ikes_fast_site_search_reindex', array( $hidden ) );
			end_request();
			new_rest_server();

			return $ask();
		}
	);
	expect( $work() )->toBe( array( $shown ) );
} )->with( array(
	'by a rule about its category'          => array( fn ( int $id, int $above, int $below ) => leave_out( "term:$below" ) ),
	'by a rule about the category above it' => array( fn ( int $id, int $above ) => leave_out( "term:$above" ) ),
	'by a rule about its age'               => array( fn () => leave_out( 'older:3:post' ) ),
	'by a rule about the page above it'     => array( fn ( int $id, int $above, int $below, int $parent ) => leave_out( "below:$parent" ) ),
	'by itself'                             => array( fn ( int $id ) => leave_out_post( $id ) ),
	'by another plugin'                     => array( fn ( int $id ) => fn ( array $ids ) => array_diff( $ids, array( $id ) ) ),
) )->with( array(
	'some words'                     => array( fn () => found( 'oak' ) ),
	'a word with a mistake'          => array( fn () => found( 'oka made' ) ),
	'the newest first'               => array( fn () => found( 'oak', array( 'orderby' => 'date' ) ) ),
	'all on one page'                => array( fn () => found( 'oak', array( 'nopaging' => true ) ) ),
	'whole posts'                    => array( fn () => array_column( ( new WP_Query( array( 's' => 'oak' ) ) )->posts, 'ID' ) ),
	'an exact phrase'                => array( fn () => found( '"made of oak"' ) ),
	'a word that must not be there'  => array( fn () => found( 'oak -walnut' ) ),
	'a phrase in the order of dates' => array( fn () => found( '"made of oak"', array( 'orderby' => 'date' ) ) ),
	'a feed'                         => array( fn () => found( 'oak', array( 'feed' => 'rss2' ) ) ),
	'a feed of an exact phrase'      => array( fn () => found( '"made of oak"', array( 'feed' => 'rss2' ) ) ),
	'a feed of comments'             => array( fn () => posts_with_comments( new WP_Query( array( 's' => 'oak', 'feed' => 'comments-rss2', 'withcomments' => 1 ) ) ) ),
	'a feed of comments on a phrase' => array( fn () => posts_with_comments( new WP_Query( array( 's' => '"made of oak"', 'feed' => 'comments-rss2', 'withcomments' => 1 ) ) ) ),
	'posts of the REST API'          => array( fn () => asked_by_rest( '/wp/v2/posts', array( 'search' => 'oak' ) ) ),
	'a phrase of the REST API'       => array( fn () => asked_by_rest( '/wp/v2/posts', array( 'search' => '"made of oak"' ) ) ),
	'the search of the REST API'     => array( fn () => asked_by_rest( '/wp/v2/search', array( 'search' => 'oak' ) ) ),
	// Then WordPress shows everything on its page of results.
	'nothing'                        => array( fn () => array_column( page_of_results( array( 's' => '', 'post_type' => 'post' ) )->posts, 'ID' ) ),
	'a feed of nothing'              => array( fn () => array_column( page_of_results( array( 's' => '', 'post_type' => 'post', 'feed' => 'rss2' ) )->posts, 'ID' ) ),
	'a feed of comments on nothing'  => array( fn () => posts_with_comments( page_of_results( array( 's' => '', 'post_type' => 'post', 'feed' => 'comments-rss2', 'withcomments' => '1' ) ) ) ),
	'more than WordPress takes'      => array( fn () => found( str_repeat( 'oak ', 500 ), array( 'post_type' => 'post' ) ) ),
) );

it( 'still shows everything in a list that is no search', function ( Closure $list ) {
	$shown  = a_post( 'Oak table' );
	$hidden = a_post( 'Oak bench' );
	leave_out_post( $hidden );

	expect( $list() )->toEqualCanonicalizing( array( $shown, $hidden ) );
} )->with( array(
	'the posts of the site'                       => array( fn () => array_column( page_of_results( array() )->posts, 'ID' ) ),
	'one that hands over what nobody typed'       => array( fn () => found( '' ) ),
	'posts of the REST API without a word'        => array( fn () => asked_by_rest( '/wp/v2/posts', array( 'search' => '' ) ) ),
) );

it( 'leaves posts out as long as there is no index as well', function () {
	$shown  = a_post( 'Oak table' );
	$hidden = a_post( 'Oak bench' );
	$old    = a_post( 'Oak chest', '', array( 'post_date' => years_ago( 9 ), 'post_type' => 'page' ) );
	leave_out( 'older:3:page' );
	leave_out_post( $hidden );
	delete_option( 'ikes_fast_site_search_index' );
	new_request();

	expect( is_answered( array( 's' => 'oak' ) ) )->toBeFalse()
		->and( found( 'oak' ) )->toBe( array( $shown ) )->not->toContain( $old );
} );

it( 'still finds everything in the admin', function () {
	$shown    = a_post( 'Oak table' );
	$category = a_term( 'Reports' );
	$hidden   = a_post( 'Oak bench', '', array( 'post_category' => array( $category ) ) );
	$single   = a_post( 'Oak chest' );
	leave_out( "term:$category" );
	leave_out_post( $single );
	expect( found( 'oak' ) )->toBe( array( $shown ) );

	wp_set_current_user( 1 );
	// On the site itself the owner finds what visitors find.
	expect( found( 'oak' ) )->toBe( array( $shown ) )
		->and( found( 'oak -elm' ) )->toBe( array( $shown ) );

	set_current_screen( 'edit.php' );
	expect( found( 'oak' ) )->toEqualCanonicalizing( array( $shown, $hidden, $single ) )
		->and( array_column( page_of_results( array( 's' => '' ) )->posts, 'ID' ) )->toEqualCanonicalizing( array( $shown, $hidden, $single ) );
} );

// So a shop shows products by a word that its owner has chosen, though customers can't look for some of them.
it( 'only finds what plugins keep out of the index where a plugin has WordPress answer', function ( string $search ) {
	$shown  = a_post( 'Table', 'Made of oak.' );
	$kept   = a_post( 'Bench', 'Made of oak.' );
	$single = a_post( 'Chest', 'Made of oak.' );
	a_post( 'Stool', 'Made of oak.', array( 'post_date' => years_ago( 40 ) ) );
	leave_out( 'older:30:post' );
	leave_out_post( $single );

	with_filter(
		'ikes_fast_site_search_post_ids',
		fn ( array $ids ) => array_diff( $ids, array( $kept ) ),
		function () use ( $search, $shown, $kept ) {
			do_action( 'ikes_fast_site_search_reindex', array( $kept ) );
			end_request();

			expect( found( $search ) )->toBe( array( $shown ) )
				->and( found_by_wordpress( $search ) )->toEqualCanonicalizing( array( $shown, $kept ) );
		}
	);
} )->with( array( 'oak', '"made of oak"', 'oak -walnut' ) );

it( 'finds everything for an app of those who work on the site', function ( int $user, string $from, bool $by_plugin, bool $finds_all, string $words ) {
	$shown = a_post( 'Table', 'Made of oak.' );
	$kept  = a_post( 'Bench', 'Made of oak.' );
	$old   = a_post( 'Stool', 'Made of oak.', array( 'post_date' => years_ago( 40 ) ) );
	leave_out( 'older:30:post' );

	$found = with_filter(
		'ikes_fast_site_search_post_ids',
		fn ( array $ids ) => array_diff( $ids, array( $kept ) ),
		function () use ( $kept, $user, $from, $by_plugin, $words ) {
			do_action( 'ikes_fast_site_search_reindex', array( $kept ) );
			end_request();
			wp_set_current_user( $user );
			$_SERVER['HTTP_REFERER'] = $from;
			$search                  = fn () => found( $words );

			try {
				return with_filter( 'wp_doing_ajax', '__return_true', $by_plugin ? fn () => by_wordpress( $search ) : $search );
			} finally {
				unset( $_SERVER['HTTP_REFERER'] );
			}
		}
	);

	expect( $found )->toEqualCanonicalizing( $finds_all ? array( $shown, $kept, $old ) : array( $shown, ...( $by_plugin ? array( $kept ) : array() ) ) );
} )->with( array(
	'which names no page'                       => array( 1, '', false, true ),
	'which a plugin knows, from another site'   => array( 1, 'https://till.example/', true, true ),
	'but not on a page of the site'             => array( 1, 'http://localhost/', false, false ),
	'and not for a visitor who names no page'   => array( 0, '', false, false ),
	'and not for a visitor whom a plugin knows' => array( 0, '', true, false ),
) )->with( array( 'oak', '"made of oak"' ) );

it( 'lets time pass', function () {
	a_post( 'Oak table', '', array( 'post_date' => '2022-03-05 10:00:00' ) );
	$page = a_post( 'Oak page', '', array( 'post_date' => '2001-01-01 10:00:00', 'post_type' => 'page' ) );
	$all  = array_fill_keys( found( 'oak' ), 1.0 );
	expect( $all )->toHaveCount( 2 );

	$left_on = fn ( string $day ) => array_keys( ( new PostsLeftOut( new Database( $GLOBALS['wpdb'] ), $GLOBALS['wpdb'], Rule::all( array( 'older:2:post' ) ), new DateTimeImmutable( $day ) ) )->without( $all ) );

	expect( $left_on( '2024-03-05 23:59:59' ) )->toHaveCount( 2 )
		->and( $left_on( '2024-03-06 00:00:00' ) )->toBe( array( $page ) );
} );

it( 'leaves out what gets too old without anybody saving it', function () {
	// In the last time zone it is always a later day than in the first.
	$in_zone = fn ( int $hours, Closure $work ) => with_filter( 'pre_option_gmt_offset', fn () => $hours, $work );

	$in_zone(
		-12,
		function () {
			$id = a_post( 'Oak table', '', array( 'post_date' => years_ago( 2 ) ) );
			leave_out( 'older:2:post' );
			expect( found( 'oak' ) )->toBe( array( $id ) )->and( found( 'oak -elm' ) )->toBe( array( $id ) );
		}
	);

	$in_zone(
		14,
		function () {
			new_request();
			expect( found( 'oak' ) )->toBe( array() )->and( found( 'oak -elm' ) )->toBe( array() );
		}
	);
} );

it( 'goes on leaving out a category whatever becomes of it', function () {
	$reports = a_term( 'Reports' );
	$alps    = a_term( 'Alps' );
	$other   = a_term( 'Other' );
	$shown   = a_post( 'Oak table', '', array( 'post_category' => array( $other ) ) );
	$report  = a_post( 'Oak bench', '', array( 'post_category' => array( $reports ) ) );
	$alpine  = a_post( 'Oak chest', '', array( 'post_category' => array( $alps, $other ) ) );
	leave_out( "term:$reports" );

	// Every change is looked at in the same request and in the next one, by the index and by WordPress, which answers what has
	// a word that must not be there.
	$expect = function ( int ...$posts ) {
		foreach ( array( 1, 2 ) as $request ) {
			expect( found( 'oak' ) )->toEqualCanonicalizing( $posts )
				->and( found( 'oak -elm' ) )->toEqualCanonicalizing( $posts );
			end_request();
		}
	};

	$expect( $shown, $alpine );

	wp_update_term( $reports, 'category', array( 'name' => 'Trips', 'slug' => 'trips' ) );
	$expect( $shown, $alpine );

	wp_update_term( $alps, 'category', array( 'parent' => $reports ) );
	$expect( $shown );

	wp_update_term( $alps, 'category', array( 'parent' => 0 ) );
	$expect( $shown, $alpine );

	wp_set_post_categories( $shown, array( $reports ), true );
	$expect( $alpine );

	wp_set_post_categories( $shown, array( $other ) );
	$expect( $shown, $alpine );

	// Its posts go to the category above it, or to the usual one.
	wp_delete_term( $reports, 'category' );
	$expect( $shown, $alpine, $report );
} );

it( 'knows the terms of every taxonomy, also of one whose plugin is off', function () {
	register_taxonomy( 'region', 'post', array( 'public' => true, 'hierarchical' => true ) );
	check_everything();
	$europe = a_term( 'Europe', 0, 'region' );
	$shown  = a_post( 'Oak table' );
	$hidden = a_post( 'Oak bench' );
	wp_set_object_terms( $hidden, $europe, 'region' );
	end_request();
	leave_out( "term:$europe" );
	expect( found( 'oak' ) )->toBe( array( $shown ) );

	unregister_taxonomy( 'region' );
	check_everything();
	expect( found( 'oak' ) )->toBe( array( $shown ) )->and( found( 'oak -elm' ) )->toBe( array( $shown ) );
} );

it( 'leaves out a page with all below it, wherever pages go', function () {
	$page   = fn ( string $title, int $parent = 0 ) => a_post( $title, '', array( 'post_type' => 'page', 'post_parent' => $parent ) );
	$help   = $page( 'Oak help' );
	$staff  = $page( 'Oak staff' );
	$rules  = $page( 'Oak rules', $staff );
	$breaks = $page( 'Oak breaks', $rules );
	$expect = function ( int ...$pages ) {
		expect( found( 'oak' ) )->toEqualCanonicalizing( $pages )
			->and( found( 'oak -elm' ) )->toEqualCanonicalizing( $pages );
	};

	leave_out( "below:$staff" );
	$expect( $help );

	$new = $page( 'Oak keys', $breaks );
	$expect( $help );

	wp_update_post( array( 'ID' => $rules, 'post_parent' => $help ) );
	$expect( $help, $rules, $breaks, $new );
	end_request();
	$expect( $help, $rules, $breaks, $new );

	wp_update_post( array( 'ID' => $help, 'post_parent' => $staff ) );
	end_request();
	$expect();

	// Then WordPress moves those below it up.
	wp_delete_post( $staff, true );
	end_request();
	$expect( $help, $rules, $breaks, $new );
} );

it( 'does not go round in circles', function () {
	$one = a_post( 'Oak one', '', array( 'post_type' => 'page' ) );
	$two = a_post( 'Oak two', '', array( 'post_type' => 'page', 'post_parent' => $one ) );
	// WordPress prevents this, but an import doesn't.
	$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_parent' => $two ), array( 'ID' => $one ) );
	wp_cache_flush();
	leave_out( "below:$one" );

	expect( found( 'oak' ) )->toBe( array() )->and( found( 'oak -elm' ) )->toBe( array() );
} );

it( 'finds the media of a page that is left out, when somebody asks for media', function () {
	$page = a_post( 'Oak page', '', array( 'post_type' => 'page' ) );
	a_post( 'Oak page below it', '', array( 'post_type' => 'page', 'post_parent' => $page ) );
	$image = wp_insert_attachment( array( 'post_title' => 'Oak picture', 'post_status' => 'inherit', 'post_mime_type' => 'image/png' ), false, $page );
	leave_out( "below:$page" );

	expect( found( 'oak', array( 'post_type' => array( 'attachment', 'page' ), 'post_status' => array( 'publish', 'inherit' ) ) ) )->toBe( array( $image ) );
} );

it( 'follows a post that is left out by itself and found again', function () {
	$one = a_post( 'Oak one' );
	$two = a_post( 'Oak two' );

	foreach ( array( array( true, array( $two ) ), array( false, array( $one, $two ) ) ) as [ $is_left_out, $expected ] ) {
		leave_out_post( $one, $is_left_out );
		expect( found( 'oak' ) )->toEqualCanonicalizing( $expected )
			->and( found( 'oak -elm' ) )->toEqualCanonicalizing( $expected );
	}
} );

it( 'counts the posts that are found, and fills the pages with them', function () {
	$hidden = a_term( 'Reports' );

	foreach ( range( 1, 9 ) as $number ) {
		a_post( "Oak $number", '', array( 'post_category' => $number % 3 ? array() : array( $hidden ) ) );
	}

	leave_out( "term:$hidden" );

	foreach ( array( 'oak', '"oak"' ) as $search ) {
		$pages = array_map( fn ( int $page ) => new WP_Query( array( 's' => $search, 'posts_per_page' => 4, 'paged' => $page ) ), array( 1, 2 ) );

		expect( array_column( $pages, 'found_posts' ) )->toBe( array( 6, 6 ) )
			->and( array_map( fn ( WP_Query $query ) => count( $query->posts ), $pages ) )->toBe( array( 4, 2 ) );
	}
} );

it( 'keeps the other settings, and reads those that an older version has saved', function () {
	$id = a_post( 'Oak table' );
	update_option( 'ikes_fast_site_search_tuning', array( 'weights' => array( 'title' => 9.0 ), 'synonyms' => array( array( 'oak', 'eiche' ) ) ) );
	new_request();
	expect( found( 'eiche' ) )->toBe( array( $id ) );

	// Something else has written to the rules. Those that can be read still count.
	update_option( 'ikes_fast_site_search_tuning', array( 'synonyms' => array( array( 'oak', 'eiche' ) ), 'rules' => array( 'nonsense', array( 5 ), 'term:1 OR 1=1', "below:$id" ) ) );
	$other = a_post( 'Oak bench' );
	expect( found( 'eiche' ) )->toBe( array( $other ) );

	update_option( 'ikes_fast_site_search_tuning', array( 'weights' => 'nonsense', 'rules' => 'nonsense' ) );
	new_request();
	expect( found( 'oak' ) )->toHaveCount( 2 );
} );

it( 'works with a very large category where a host throws away long statements', function () {
	global $wpdb;
	$reports = a_term( 'Reports' );
	$hidden  = a_post( 'Oak bench' );
	$shown   = a_post( 'Oak table' );
	wp_set_post_categories( $hidden, array( a_very_large_category( $reports ) ) );
	end_request();
	leave_out( "term:$reports" );

	[ $found, $thrown_away ] = without_long_selects( fn () => array( found( 'oak' ), found( 'oak -elm' ) ) );

	// WordPress would need all of them in one statement. So the database looks for them itself.
	expect( $found[0] )->toBe( array( $shown ) )
		->and( $found[1] )->toBe( array( $shown ) )
		->and( $thrown_away )->toBe( array() );

	// With LIKE=wp-engine the whole test runs on such a host.
	if ( ( new Database( $wpdb ) )->accepts( str_repeat( 'x', 30_000 ) ) ) {
		new_request();
		expect( found( 'oak -elm' ) )->toBe( array( $shown ) );
	}
} );

it( 'goes on searching when it cannot find out what is left out', function () {
	$id = a_post( 'Oak table' );
	leave_out_post( $id );

	while_failing( '/^SELECT post_id FROM .*postmeta/', function () use ( $id ) {
		expect( found( 'oak' ) )->toBe( array( $id ) );
	} );
} );

it( 'asks in portions when many posts meet a very large category', function () {
	global $wpdb;
	$reports = a_term( 'Reports' );
	$hidden  = a_post( 'Oak bench' );
	wp_set_post_categories( $hidden, array( a_very_large_category( $reports ) ) );
	end_request();

	$posts    = array( $hidden => 1.0 ) + array_fill_keys( range( 10_000_000, 10_000_999 ), 1.0 );
	$left_out = new PostsLeftOut( new Database( $wpdb ), $wpdb, Rule::all( array( "term:$reports" ) ), current_datetime() );

	[ $others, $thrown_away ] = without_long_selects( fn () => $left_out->without( $posts ) );

	expect( $thrown_away )->toBe( array() )
		->and( array_keys( $others ) )->toBe( range( 10_000_000, 10_000_999 ) );
} );

it( 'does not go round in circles of categories', function () {
	$one    = a_term( 'One' );
	$two    = a_term( 'Two', $one );
	$three  = a_term( 'Three', $two );
	$hidden = a_post( 'Oak bench', '', array( 'post_category' => array( $three ) ) );
	$shown  = a_post( 'Oak table' );
	// WordPress prevents this, but an import doesn't.
	$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->term_taxonomy, array( 'parent' => $two ), array( 'term_id' => $one ) );
	wp_cache_flush();
	clean_taxonomy_cache( 'category' );
	leave_out( "term:$one" );

	expect( found( 'oak' ) )->toBe( array( $shown ) )->and( found( 'oak -elm' ) )->toBe( array( $shown ) );
} );

it( 'goes down to the deepest page', function () {
	$shown  = a_post( 'Oak page', '', array( 'post_type' => 'page' ) );
	$above  = wp_insert_post( array( 'post_title' => 'Oak 1', 'post_type' => 'page', 'post_status' => 'publish' ) );
	$parent = $above;

	foreach ( range( 2, 60 ) as $number ) {
		$parent = wp_insert_post( array( 'post_title' => "Oak $number", 'post_type' => 'page', 'post_status' => 'publish', 'post_parent' => $parent ) );
	}

	end_request();
	leave_out( "below:$above" );

	[ $found, $thrown_away ] = without_long_selects( fn () => array( found( 'oak' ), found( 'oak -elm' ) ) );

	expect( $found )->toBe( array( array( $shown ), array( $shown ) ) )->and( $thrown_away )->toBe( array() );
} );

it( 'finds what is left out in the admin for those who only work on pages', function () {
	add_role( 'page_editor', 'Page editor', array( 'read' => true, 'edit_pages' => true, 'edit_published_pages' => true, 'publish_pages' => true ) );

	try {
		$user = wp_insert_user( array( 'user_login' => 'paula', 'user_pass' => 'x', 'user_email' => 'paula@example.test', 'role' => 'page_editor' ) );
		$page = a_post( 'Oak page', '', array( 'post_type' => 'page', 'post_author' => $user ) );
		leave_out_post( $page );
		wp_set_current_user( $user );
		expect( found( 'oak' ) )->toBe( array() );

		set_current_screen( 'edit-page' );
		expect( found( 'oak', array( 'post_type' => 'page' ) ) )->toBe( array( $page ) );
	} finally {
		remove_role( 'page_editor' );
	}
} );

it( 'has WordPress answer where a plugin wants that, also when there is more to the statement', function ( Closure $search ) {
	$shown = a_post( 'Table', 'Made of oak.' );
	$kept  = a_post( 'Bench', 'Made of oak.' );

	foreach ( array( $shown, $kept ) as $id ) {
		wp_insert_comment( array( 'comment_post_ID' => $id, 'comment_content' => 'Nice.', 'comment_approved' => 1 ) );
	}

	with_filter(
		'ikes_fast_site_search_post_ids',
		fn ( array $ids ) => array_diff( $ids, array( $kept ) ),
		function () use ( $search, $shown, $kept ) {
			do_action( 'ikes_fast_site_search_reindex', array( $kept ) );
			end_request();

			expect( $search() )->toBe( array( $shown ) )
				->and( by_wordpress( $search ) )->toEqualCanonicalizing( array( $shown, $kept ) );
		}
	);
} )->with( array(
	'a feed of comments'                         => array( fn () => posts_with_comments( new WP_Query( array( 's' => 'oak', 'feed' => 'comments-rss2', 'withcomments' => 1 ) ) ) ),
	'conditions that another plugin has changed' => array( fn () => with_filter( 'posts_search', fn ( string $sql ) => str_replace( ' LIKE ', '  LIKE ', $sql ), fn () => found( 'oak' ) ) ),
) );

it( 'still keeps to the rules when a part of the index is gone', function () {
	$shown  = a_post( 'Red oak table' );
	$hidden = a_post( 'Red oak bench' );
	leave_out_post( $hidden );

	while_failing( '/^SELECT post_id FROM .* WHERE hidden >= 2/', function () use ( $shown ) {
		expect( found( '"red oak"' ) )->toBe( array( $shown ) );
	} );
} );

it( 'lets an app find pages that are left out for those who only work on pages', function () {
	add_role( 'page_editor', 'Page editor', array( 'read' => true, 'edit_pages' => true, 'edit_published_pages' => true, 'publish_pages' => true ) );

	try {
		$user = wp_insert_user( array( 'user_login' => 'paula', 'user_pass' => 'x', 'user_email' => 'paula@example.test', 'role' => 'page_editor' ) );
		$page = a_post( 'Oak page', '', array( 'post_type' => 'page', 'post_author' => $user ) );
		leave_out_post( $page );
		wp_set_current_user( $user );
		$search = fn () => with_filter( 'wp_doing_ajax', '__return_true', fn () => by_wordpress( fn () => found( 'oak', array( 'post_type' => 'page' ) ) ) );
		// A page of the site, and a plugin that knows it has to do with its app.
		$_SERVER['HTTP_REFERER'] = home_url( '/app/' );
		expect( $search() )->toBe( array( $page ) );

		// The editor, which looks for a page to link to, and an app that names no page.
		foreach ( array( admin_url( 'post.php?post=1&action=edit' ), '' ) as $referer ) {
			$_SERVER['HTTP_REFERER'] = $referer;
			expect( with_filter( 'wp_doing_ajax', '__return_true', fn () => found( 'oak', array( 'post_type' => array( 'post', 'page' ) ) ) ) )->toBe( array( $page ) );
		}

		$_SERVER['HTTP_REFERER'] = home_url( '/app/' );

		wp_set_current_user( 0 );
		expect( $search() )->toBe( array() );
	} finally {
		unset( $_SERVER['HTTP_REFERER'] );
		remove_role( 'page_editor' );
	}
} );

it( 'puts the posts of a long list in the order of their dates on a host that throws long statements away', function () {
	$ids   = array(
		a_post( 'Oak table', '', array( 'post_date' => '2024-03-01 00:00:00' ) ),
		a_post( 'Oak bench', '', array( 'post_date' => '2024-05-01 00:00:00' ) ),
		a_post( 'Oak chair', '', array( 'post_date' => '2024-04-01 00:00:00' ) ),
	);
	$among = array( ...$ids, ...range( 1_000_000, 1_003_000 ) );
	a_post( 'Oak shelf' );

	[ $found, $thrown_away ] = without_long_selects( fn () => found( 'oak', array( 'post__in' => $among, 'orderby' => 'date' ) ) );

	expect( $found )->toBe( array( $ids[1], $ids[2], $ids[0] ) )
		->and( $thrown_away )->toBe( array() );
} );

it( 'finds the posts of a long list on such a host also when WordPress has to read them itself', function ( string $hook, Closure $change, array $more ) {
	$ids   = array( a_post( 'Oak table' ), a_post( 'Oak bench' ) );
	$among = array( ...$ids, ...range( 1_000_000, 1_003_000 ) );
	a_post( 'Oak shelf' );

	[ $query, $thrown_away ] = with_filter( $hook, $change, fn () => without_long_selects( fn () => new WP_Query( $more + array( 's' => 'oak', 'post__in' => $among ) ) ) );

	expect( array_column( $query->posts, 'ID' ) )->toEqualCanonicalizing( $ids )
		->and( $query->found_posts )->toBe( 2 )
		->and( $thrown_away )->toBe( array() );
} )->with( array(
	'for one more field'     => array( 'posts_fields', fn ( string $fields ) => "$fields, 1 AS one_more", array() ),
	'sorted with that field' => array( 'posts_fields', fn ( string $fields ) => "$fields, 1 AS one_more", array( 'orderby' => 'title' ) ),
	'without doubles'        => array( 'posts_distinct', fn () => 'DISTINCT', array() ),
	'in the order of the list, for one more field' => array( 'posts_fields', fn ( string $fields ) => "$fields, 1 AS one_more", array( 'orderby' => 'post__in' ) ),
	'all of them, in the order of the list' => array( 'posts_fields', fn ( string $fields ) => "$fields, 1 AS one_more", array( 'orderby' => 'post__in', 'posts_per_page' => -1 ) ),
) );

it( 'puts the posts in the order of a long list on such a host', function ( array $more, Closure $expected ) {
	$ids   = array_map( fn ( string $thing ) => a_post( "Oak $thing" ), array( 'table', 'bench', 'chair', 'stool' ) );
	$among = array( $ids[2], ...range( 1_000_000, 1_003_000 ), $ids[0], $ids[3], $ids[1], $ids[2] );
	a_post( 'Oak shelf' );

	[ $found, $thrown_away ] = without_long_selects( fn () => found( 'oak', $more + array( 'post__in' => $among, 'orderby' => 'post__in' ) ) );

	expect( $found )->toBe( $expected( array( $ids[2], $ids[0], $ids[3], $ids[1] ) ) )
		->and( $thrown_away )->toBe( array() );
} )->with( array(
	'the first page'       => array( array( 'posts_per_page' => 3 ), fn ( array $ids ) => array_slice( $ids, 0, 3 ) ),
	'the second page'      => array( array( 'posts_per_page' => 3, 'paged' => 2 ), fn ( array $ids ) => array_slice( $ids, 3 ) ),
	'all of them'          => array( array( 'posts_per_page' => -1 ), fn ( array $ids ) => $ids ),
	'from the last of it'  => array( array( 'orderby' => array( 'post__in' => 'DESC' ) ), fn ( array $ids ) => array_reverse( $ids ) ),
) );

it( 'takes the lists of posts out of a statement only where they are conditions of the search', function ( string $condition, int $expected ) {
	$ids   = array( a_post( 'Oak table' ), a_post( 'Oak bench' ) );
	$among = array( ...$ids, ...range( 1_000_000, 1_003_000 ) );
	$list  = implode( ',', $among );
	a_post( 'Oak shelf' );
	a_post( 'Oak draft', '', array( 'post_status' => 'draft' ) );
	$posts  = $GLOBALS['wpdb']->posts;
	$add    = fn ( string $where ) => "$where AND " . str_replace( array( 'POSTS', 'LIST' ), array( $posts, "$posts.ID IN ($list)" ), $condition );
	$search = fn () => with_filter( 'posts_distinct', fn () => 'DISTINCT', fn () => new WP_Query( array( 's' => 'oak', 'post__in' => $among ) ) );
	$query  = with_filter( 'posts_where', $add, $search );

	expect( $query->posts )->toHaveCount( $expected )->and( $query->found_posts )->toBe( $expected );
} )->with( array(
	'in a question of its own' => array( "NOT EXISTS ( SELECT 1 FROM POSTS WHERE LIST AND POSTS.post_status = 'draft' )", 2 ),
	'one of two conditions'    => array( '( LIST OR POSTS.ID = 1 )', 2 ),
) );

it( 'sends a long list that somebody has added in other ways to no such host either', function ( string $condition ) {
	$ids   = array( a_post( 'Oak table' ), a_post( 'Oak bench' ) );
	$list  = implode( ',', array( ...$ids, ...range( 1_000_000, 1_003_000 ) ) );
	$posts = $GLOBALS['wpdb']->posts;
	a_post( 'Oak shelf' );
	$add = fn ( string $where ) => $where . str_replace( 'LIST', "$posts.ID IN ($list)", $condition );

	[ $found, $thrown_away ] = with_filter( 'posts_where', $add, fn () => without_long_selects( fn () => found( 'oak', array( 'orderby' => 'date' ) ) ) );

	expect( $found )->toEqualCanonicalizing( $ids )->and( $thrown_away )->toBe( array() );
} )->with( array(
	'in parentheses' => array( ' AND ( ( LIST ) )' ),
	'twice'          => array( ' AND LIST AND LIST' ),
) );

it( 'sends no list of thousands of posts to the database twice', function () {
	$ids = array( a_post( 'Oak table' ), a_post( 'Oak bench' ) );
	a_post( 'Oak shelf' );
	$among = array( ...$ids, ...range( 1_000_000, 1_003_000 ) );

	[ $found, $thrown_away ] = without_long_selects( fn () => array( found( 'oak', array( 'post__in' => $among ) ), found( 'oak', array( 'post__in' => $among, 'meta_query' => array( array( 'key' => 'nothing', 'compare' => 'NOT EXISTS' ) ) ) ) ) );

	expect( array_map( fn ( array $of_one ) => count( $of_one ), $found ) )->toBe( array( 2, 2 ) )
		->and( array_diff( $found[1], $ids ) )->toBe( array() )
		->and( $thrown_away )->toBe( array() );
} );
