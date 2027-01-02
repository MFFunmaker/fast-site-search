<?php

/**
 * Searches through WPGraphQL, which asks for the posts after or before a certain one, the cursor, and not for a page by its
 * number. These tests need that plugin on the test site.
 */

use IkesFastSiteSearch\Searching\Infrastructure\PostsLeftOut;
use WPGraphQL\Data\Cursor\PostObjectCursor;

beforeEach( function () {
	class_exists( 'WPGraphQL' ) || $this->markTestSkipped( 'WPGraphQL is not on this site.' );

	empty_site();

	$this->category = wp_insert_term( 'Living room', 'category' )['term_id'];
	$posts          = array(
		// The best posts are neither the newest nor the oldest, some are equally good, and some are from the same moment.
		array( 'Stock notes', 'Walnut, oak and pine have arrived. We store them in the dry shed behind the shop.', '2024-01-09' ),
		array( 'Walnut', '', '2024-01-02' ),
		array( 'Table', 'Made of walnut.', '2024-01-08' ),
		array( 'Walnut table', 'Walnut, and nothing else.', '2024-01-05' ),
		array( 'Chair', 'Made of walnut.', '2024-01-03' ),
		array( 'Bench', 'Made of walnut.', '2024-01-08' ),
		array( 'Walnut shelf', 'For books.', '2024-01-01' ),
		array( 'Oak table', 'Goes well with a walnut chair.', '2024-01-07' ),
		array( 'Pine box', 'For toys.', '2024-01-06' ),
	);

	foreach ( $posts as $i => [ $title, $content, $date ] ) {
		a_post( $title, $content, array( 'post_date' => "$date 10:00:00", 'post_category' => $i % 2 ? array( $this->category ) : array() ) );
	}

	a_post( 'About walnut', 'Where our walnut grows.', array( 'post_type' => 'page', 'post_date' => '2024-01-04 10:00:00' ) );
} );

/**
 * @return array{posts: list<int>, next: bool, previous: bool, start: string|null, end: string|null}
 */
function a_graphql_page( string $where, string $part, string $connection = 'posts' ): array {
	$answer = graphql( array( 'query' => "{ $connection( $part, where: { $where } ) { nodes { databaseId } pageInfo { hasNextPage hasPreviousPage startCursor endCursor } } }" ) );
	expect( $answer )->not->toHaveKey( 'errors' );
	$found = $answer['data'][ $connection ];

	return array(
		'posts'    => array_column( $found['nodes'], 'databaseId' ),
		'next'     => $found['pageInfo']['hasNextPage'],
		'previous' => $found['pageInfo']['hasPreviousPage'],
		'start'    => $found['pageInfo']['startCursor'],
		'end'      => $found['pageInfo']['endCursor'],
	);
}

/**
 * Goes through all pages of a search, from the first one or from the last one.
 *
 * @return list<int> The posts of all pages, in the order of the whole list.
 */
function graphql_pages( string $where, int $at_once, bool $is_backwards = false, string $connection = 'posts' ): array {
	$posts = array();
	$part  = $is_backwards ? "last: $at_once" : "first: $at_once";

	for ( $page = 1; $page <= 20; $page++ ) {
		$found = a_graphql_page( $where, $part, $connection );
		$posts = $is_backwards ? array( ...$found['posts'], ...$posts ) : array( ...$posts, ...$found['posts'] );

		expect( $is_backwards ? $found['next'] : $found['previous'] )->toBe( $page > 1 );

		if ( ! ( $is_backwards ? $found['previous'] : $found['next'] ) ) {
			return $posts;
		}

		$part = $is_backwards ? "last: $at_once, before: \"{$found['start']}\"" : "first: $at_once, after: \"{$found['end']}\"";
	}

	throw new RuntimeException( 'The pages never end.' );
}

function graphql_cursor( int $id ): string {
	return base64_encode( "arrayconnection:$id" );
}

it( 'gives every post that a search finds once, the best first', function ( string $search, string $connection, array $more, string $where, int $count ) {
	$category = $this->category;
	$where    = "search: \"$search\"" . str_replace( 'ID', (string) $category, $where );
	$expected = found( $search, isset( $more['cat'] ) ? array( 'cat' => $category ) + $more : $more );

	expect( $expected )->toHaveCount( $count )
		->and( a_graphql_page( $where, 'first: 50', $connection )['posts'] )->toBe( $expected )
		->and( a_graphql_page( $where, 'last: 50', $connection )['posts'] )->toBe( $expected );

	foreach ( array( 1, 2, 3 ) as $at_once ) {
		expect( graphql_pages( $where, $at_once, false, $connection ) )->toBe( $expected )
			->and( graphql_pages( $where, $at_once, true, $connection ) )->toBe( $expected );
	}
} )->with( array(
	'a word'                => array( 'walnut', 'posts', array( 'post_type' => 'post' ), '', 8 ),
	'a word with a typo'    => array( 'wallnut', 'posts', array( 'post_type' => 'post' ), '', 8 ),
	'two words'             => array( 'walnut table', 'posts', array( 'post_type' => 'post' ), '', 8 ),
	'three words'           => array( 'made of walnut', 'posts', array( 'post_type' => 'post' ), '', 8 ),
	'posts and pages'       => array( 'walnut', 'contentNodes', array( 'post_type' => array( 'post', 'page' ) ), '', 9 ),
	'posts in a category'   => array( 'walnut', 'posts', array( 'post_type' => 'post', 'cat' => true ), ', categoryId: ID', 4 ),
	'a word that nobody has' => array( 'zanzibar', 'posts', array( 'post_type' => 'post' ), '', 0 ),
) );

it( 'gives every one of many equally good posts once', function () {
	global $wpdb;
	// So many that the index has them in more than one block. How the parts of a score are added up can differ between those.
	$row = "( 1, 'publish', 'post', '2020-01-01', '2020-01-01', '2020-01-01', '2020-01-01', 'Timber', 'A board of oiled timber for the table in the small workshop, sawn by hand with care from an old tree.', '', '', '', '' )";
	$wpdb->query( "INSERT INTO $wpdb->posts ( post_author, post_status, post_type, post_date, post_date_gmt, post_modified, post_modified_gmt, post_title, post_content, post_excerpt, to_ping, pinged, post_content_filtered ) VALUES " . implode( ',', array_fill( 0, 620, $row ) ) );
	check_everything();
	$newest_first = array_map( intval( ... ), $wpdb->get_col( "SELECT ID FROM $wpdb->posts WHERE post_title = 'Timber' ORDER BY ID DESC" ) );

	expect( graphql_pages( 'search: "timber of the"', 100 ) )->toBe( $newest_first )
		->and( graphql_pages( 'search: "timber of the in by with from"', 100 ) )->toBe( $newest_first );
} );

it( 'pages through the posts of a category', function () {
	$expected = found( 'walnut', array( 'cat' => $this->category ) );
	$ask      = fn ( string $part ) => graphql( array( 'query' => "{ category( id: \"$this->category\", idType: DATABASE_ID ) { posts( $part, where: { search: \"walnut\" } ) { nodes { databaseId } pageInfo { hasNextPage endCursor } } } }" ) )['data']['category']['posts'];
	$first    = $ask( 'first: 3' );
	$second   = $ask( "first: 3, after: \"{$first['pageInfo']['endCursor']}\"" );

	expect( array_column( array( ...$first['nodes'], ...$second['nodes'] ), 'databaseId' ) )->toBe( $expected )
		->and( $first['pageInfo']['hasNextPage'] )->toBeTrue()
		->and( $second['pageInfo']['hasNextPage'] )->toBeFalse();
} );

it( 'keeps an order that the query asks for', function ( string $order, array $as_in_wordpress ) {
	$where    = "search: \"walnut\", orderby: { $order }";
	$expected = found( 'walnut', array( 'post_type' => 'post' ) + $as_in_wordpress );

	expect( $expected )->toHaveCount( 8 );

	foreach ( array( 1, 3, 50 ) as $at_once ) {
		expect( graphql_pages( $where, $at_once ) )->toBe( $expected )
			->and( graphql_pages( $where, $at_once, true ) )->toBe( $expected );
	}
} )->with( array(
	'newest first' => array( 'field: DATE, order: DESC', array( 'orderby' => 'date' ) ),
	'oldest first' => array( 'field: DATE, order: ASC', array( 'orderby' => 'date', 'order' => 'ASC' ) ),
	'by title'     => array( 'field: TITLE, order: ASC', array( 'orderby' => 'title', 'order' => 'ASC' ) ),
) );

it( 'gives the posts between two others', function () {
	$all = found( 'walnut', array( 'post_type' => 'post' ) );
	$ask = fn ( string $part ) => a_graphql_page( 'search: "walnut"', $part );
	[ $second, $seventh ] = array( graphql_cursor( $all[1] ), graphql_cursor( $all[6] ) );

	expect( $ask( "first: 2, after: \"$second\", before: \"$seventh\"" )['posts'] )->toBe( array( $all[2], $all[3] ) )
		->and( $ask( "last: 3, after: \"$second\", before: \"$seventh\"" )['posts'] )->toBe( array( $all[3], $all[4], $all[5] ) )
		->and( $ask( "first: 50, after: \"$second\", before: \"$seventh\"" )['posts'] )->toBe( array_slice( $all, 2, 4 ) )
		->and( $ask( "first: 2, before: \"$seventh\"" )['posts'] )->toBe( array( $all[0], $all[1] ) )
		->and( $ask( "last: 50, after: \"$second\"" )['posts'] )->toBe( array_slice( $all, 2 ) )
		->and( $ask( "first: 50, after: \"$seventh\", before: \"$second\"" )['posts'] )->toBe( array() );
} );

it( 'comes to an end when the post of the cursor is gone', function ( string $where, Closure $lose ) {
	$page = a_graphql_page( $where, 'first: 3' );
	$lose( $page['posts'][2] );
	end_request();

	$after  = a_graphql_page( $where, "first: 3, after: \"{$page['end']}\"" );
	$before = a_graphql_page( $where, "last: 3, before: \"{$page['end']}\"" );

	expect( $after['posts'] )->toBe( array() )
		->and( $after['next'] )->toBeFalse()
		->and( $before['posts'] )->toBe( array() )
		->and( $before['previous'] )->toBeFalse();
} )->with( array(
	'deleted, best first'               => array( 'search: "walnut"', fn ( int $id ) => wp_delete_post( $id, true ) ),
	'changed, best first'               => array( 'search: "walnut"', fn ( int $id ) => wp_update_post( array( 'ID' => $id, 'post_title' => 'Sold', 'post_content' => '' ) ) ),
	'deleted, in an order of the query' => array( 'search: "walnut", orderby: { field: DATE, order: DESC }', fn ( int $id ) => wp_delete_post( $id, true ) ),
	'deleted, when WordPress answers'   => array( 'search: "\"made of walnut\""', fn ( int $id ) => wp_delete_post( $id, true ) ),
) );

it( 'goes on by date after a post that has changed', function () {
	$where = 'search: "walnut", orderby: { field: DATE, order: DESC }';
	$all   = found( 'walnut', array( 'post_type' => 'post', 'orderby' => 'date' ) );
	$page  = a_graphql_page( $where, 'first: 3' );
	wp_update_post( array( 'ID' => $all[2], 'post_title' => 'Sold', 'post_content' => '' ) );
	end_request();

	expect( a_graphql_page( $where, "first: 3, after: \"{$page['end']}\"" )['posts'] )->toBe( array_slice( $all, 3, 3 ) );
} );

it( 'fills the page when a post was hidden a moment ago', function () {
	$all = found( 'walnut', array( 'post_type' => 'post' ) );
	$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_status' => 'draft' ), array( 'ID' => $all[3] ) );
	clean_post_cache( $all[3] );
	$found = a_graphql_page( 'search: "walnut"', 'first: 2, after: "' . graphql_cursor( $all[2] ) . '"' );

	expect( $found['posts'] )->toBe( array( $all[4], $all[5] ) )->and( $found['next'] )->toBeTrue();
} );

it( 'does not mix up pages in a persistent cache', function ( string $order ) {
	$was = wp_using_ext_object_cache( true );

	try {
		$where = "search: \"walnut\"$order";
		$pages = fn () => array( graphql_pages( $where, 2 ), graphql_pages( $where, 2, true ) );
		$all   = a_graphql_page( $where, 'first: 50' )['posts'];

		expect( $all )->toHaveCount( 8 )
			->and( $pages() )->toBe( array( $all, $all ) )
			// Only which revision the index has.
			->and( array_filter( own_statements( fn () => expect( $pages() )->toBe( array( $all, $all ) ) ), fn ( string $sql ) => ! str_contains( $sql, '_fields' ) ) )->toBe( array() );
	} finally {
		wp_using_ext_object_cache( (bool) $was );
	}
} )->with( array(
	'best first'   => array( '' ),
	'newest first' => array( ', orderby: { field: DATE, order: DESC }' ),
) );

it( 'keeps the conditions of other plugins', function ( int $priority ) {
	$all    = found( 'walnut', array( 'post_type' => 'post' ) );
	$hidden = fn ( string $where ) => "$where AND {$GLOBALS['wpdb']->posts}.ID <> $all[4]";
	$pages  = with_filter( 'posts_where', $hidden, fn () => graphql_pages( 'search: "walnut"', 2 ), $priority );

	expect( $pages )->toBe( array_values( array_diff( $all, array( $all[4] ) ) ) );
} )->with( array( 1, 10, 100 ) );

it( 'leaves the pages to WordPress when that has to answer', function ( string $search, bool $has_index ) {
	$where    = 'search: "' . addslashes( $search ) . '"';
	$expected = found_by_wordpress( $search, array( 'post_type' => 'post' ) );
	$pages    = fn () => array( a_graphql_page( $where, 'first: 50' )['posts'], graphql_pages( $where, 1 ), graphql_pages( $where, 2, true ) );

	[ $all, $forwards, $backwards ] = $has_index ? $pages() : by_wordpress( $pages );

	expect( count( $all ) )->toBeGreaterThan( 2 )
		->and( $all )->toEqualCanonicalizing( $expected )
		->and( $forwards )->toBe( $all )
		->and( $backwards )->toBe( $all );
} )->with( array(
	'a phrase'                     => array( '"made of walnut"', true ),
	'a word, without the index'    => array( 'walnut', false ),
	'two words, without the index' => array( 'walnut table', false ),
) );

it( 'gives nothing that the owner has left out, on no page', function ( string $search, string $connection ) {
	$where  = 'search: "' . addslashes( $search ) . '"';
	$before = graphql_pages( $where, 2, false, $connection );
	$single = $before[1];
	update_option( 'ikes_fast_site_search_tuning', array( 'rules' => array( "term:$this->category", 'older:1:page' ) ) );
	update_post_meta( $single, PostsLeftOut::SINGLE, '1' );
	end_request();

	$is_shown = fn ( int $id ) => $id !== $single && get_post_type( $id ) === 'post' && ! has_category( $this->category, $id );
	$expected = array_values( array_filter( $before, $is_shown ) );

	expect( count( $expected ) )->toBeGreaterThan( 0 )->toBeLessThan( count( $before ) - 1 )
		->and( graphql_pages( $where, 2, false, $connection ) )->toBe( $expected )
		->and( graphql_pages( $where, 2, true, $connection ) )->toBe( $expected );
} )->with( array(
	'words'                     => array( 'walnut', 'posts' ),
	'words, all kinds'          => array( 'walnut', 'contentNodes' ),
	'a phrase'                  => array( '"made of walnut"', 'posts' ),
	'a word that is not wanted' => array( 'walnut -elephant', 'contentNodes' ),
) );

it( 'shows WPGraphQL only the title of a post for members when it works out a page', function () {
	$hidden = a_post( 'Handbook', 'The salary is ninety thousand.', array( 'post_excerpt' => 'Ninety thousand.' ) );
	$open   = a_post( 'Advert', 'A thousand.' );
	with_filter( 'ikes_fast_site_search_members_only', fn () => array( $hidden ), fn () => hourly_check() );

	$shown = function ( int $id ): array {
		new_request();
		$cursor = new PostObjectCursor( array( 'search_terms_count' => 2, 'graphql_after_cursor' => $id ), 'after' );
		$post   = apply_filters( 'graphql_pre_post_cursor_node', null, $id, $cursor );

		return array( $post->post_title, $post->post_content, $post->post_excerpt );
	};

	expect( $shown( $hidden ) )->toBe( array( 'Handbook', '', '' ) )
		->and( $shown( $open ) )->toBe( array( 'Advert', 'A thousand.', '' ) );

	// The index doesn't have this kind, so nobody has asked yet who may read it.
	register_post_type( 'recipe', array( 'public' => true ) );

	try {
		$recipe = a_post( 'Cookbook', 'Ninety thousand.', array( 'post_type' => 'recipe' ) );
		end_request();
		expect( $shown( $recipe ) )->toBe( array( 'Cookbook', 'Ninety thousand.', '' ) );
		with_filter( 'ikes_fast_site_search_members_only', fn () => array( $recipe ), fn () => expect( $shown( $recipe ) )->toBe( array( 'Cookbook', '', '' ) ) );
	} finally {
		unregister_post_type( 'recipe' );
	}
} );

it( 'says the same about the place of a post for members, whatever is in its text', function ( string $content ) {
	$title  = 'New salary report year 2027 office Lisbon staff';
	$posts  = array_map( fn ( int $day ) => a_post( $title, 'For everybody.', array( 'post_date' => "2024-02-0$day 10:00:00" ) ), array( 1, 3 ) );
	$hidden = a_post( $title, $content, array( 'post_date' => '2024-02-02 10:00:00' ) );
	with_filter( 'ikes_fast_site_search_members_only', fn () => array( $hidden ), fn () => hourly_check() );
	$where = 'search: "Lisbon office staff report a new salary in the year 2027", contentTypes: [ POST, ATTACHMENT ]';

	foreach ( array( 1, 50 ) as $at_once ) {
		expect( graphql_pages( $where, $at_once, false, 'contentNodes' ) )->toBe( array( $posts[1], $hidden, $posts[0] ) )
			->and( graphql_pages( $where, $at_once, true, 'contentNodes' ) )->toBe( array( $posts[1], $hidden, $posts[0] ) );
	}
} )->with( array( 'Closed on Sundays.', 'Lisbon office staff report a new salary in the year 2027.' ) );

it( 'leaves the pages to WordPress when another plugin has its own way with cursors', function () {
	$own   = fn ( mixed $where, string $before ) => "$before AND {$GLOBALS['wpdb']->posts}.post_title = 'Bench'";
	$all   = found( 'walnut', array( 'post_type' => 'post' ) );
	$found = with_filter( 'graphql_pre_wp_query_cursor_pagination_support', $own, fn () => a_graphql_page( 'search: "walnut"', 'first: 5, after: "' . graphql_cursor( $all[0] ) . '"' ) );

	expect( array_map( get_the_title( ... ), $found['posts'] ) )->toBe( array( 'Bench' ) );
} );
