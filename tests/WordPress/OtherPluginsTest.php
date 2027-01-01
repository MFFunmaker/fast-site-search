<?php

/**
 * Other plugins change WordPress's queries with filters. All that they do still counts.
 */

use IkesFastSiteSearch\Searching\WordPress\GraphQLPage;

beforeEach( fn () => empty_site() );

/**
 * @return array{int, int, int} Oak in the text, oak in the title, and a walnut table.
 */
function three_posts(): array {
	return array( a_post( 'Table', 'Made of oak.' ), a_post( 'Oak cabinet' ), a_post( 'Walnut table' ) );
}

it( 'keeps a condition that another plugin adds', function ( string $hook, int $priority ) {
	[ $table ] = three_posts();
	$limit     = fn ( string $sql ) => $sql . " AND {$GLOBALS['wpdb']->posts}.ID = $table";

	with_filter( $hook, $limit, fn () => expect( found( 'oak' ) )->toBe( array( $table ) )->and( is_answered( array( 's' => 'oak' ) ) )->toBeTrue(), $priority );
} )->with( array(
	'with the words, early'  => array( 'posts_search', 1 ),
	'with the words, late'   => array( 'posts_search', 1000 ),
	'to all conditions'      => array( 'posts_where', 10 ),
	'at the last moment'     => array( 'posts_where_request', 1000 ),
) );

it( 'keeps a table that another plugin joins', function () {
	[ $table, $cabinet ] = three_posts();
	add_post_meta( $table, 'stock', '5' );
	add_post_meta( $table, 'stock', '7' );
	global $wpdb;

	$found = with_filter(
		'posts_clauses',
		fn ( array $clauses ) => array( 'join' => "{$clauses['join']} JOIN $wpdb->postmeta stock ON stock.post_id = $wpdb->posts.ID", 'where' => "{$clauses['where']} AND stock.meta_key = 'stock'" ) + $clauses,
		fn () => array( found( 'oak' ), ( new WP_Query( array( 's' => 'oak' ) ) )->found_posts )
	);

	expect( $found )->toBe( array( array( $table ), 1 ) );
} );

it( 'keeps the order that another plugin wants', function ( string $hook ) {
	[ $table, $cabinet ] = three_posts();
	expect( found( 'oak' ) )->toBe( array( $cabinet, $table ) );

	$order = fn ( mixed $clauses ) => is_array( $clauses ) ? array( 'orderby' => "{$GLOBALS['wpdb']->posts}.ID ASC" ) + $clauses : "{$GLOBALS['wpdb']->posts}.ID ASC";
	expect( with_filter( $hook, $order, fn () => found( 'oak' ) ) )->toBe( array( $table, $cabinet ) );
} )->with( array( 'posts_orderby', 'posts_clauses', 'posts_search_orderby' ) );

it( 'does not make the database sort for a plugin that wants no order', function () {
	[ $table, $cabinet ] = three_posts();

	// WooCommerce takes the statement of such a query for its filters. To sort by a list of 50,000 products takes seconds.
	$query = new WP_Query( array( 's' => 'oak', 'orderby' => 'none', 'posts_per_page' => -1, 'fields' => 'ids' ) );

	expect( $query->request )->not->toContain( 'ORDER BY' )
		->and( array_map( intval( ... ), $GLOBALS['wpdb']->get_col( $query->request ) ) )->toEqualCanonicalizing( array( $table, $cabinet ) )
		->and( $query->posts )->toEqualCanonicalizing( array( $table, $cabinet ) );
} );

it( 'searches only the columns that another plugin allows', function () {
	[ , $cabinet ] = three_posts();

	expect( with_filter( 'post_search_columns', fn () => array( 'post_title' ), fn () => found( 'oak' ) ) )->toBe( array( $cabinet ) );
} );

it( 'steps aside when another plugin searches in its own way', function () {
	[ , , $walnut ] = three_posts();
	$own            = fn () => " AND {$GLOBALS['wpdb']->posts}.post_title LIKE '%walnut%'";

	expect( with_filter( 'posts_search', $own, fn () => found( 'oak' ) ) )->toBe( array( $walnut ) );
} );

it( 'steps aside when another plugin has the answer', function () {
	[ , , $walnut ] = three_posts();

	expect( with_filter( 'posts_pre_query', fn () => array( $walnut ), fn () => found( 'oak' ), 5 ) )->toBe( array( $walnut ) );
} );

it( 'runs the statement when another plugin has changed it', function () {
	three_posts();
	$nothing = fn ( string $sql ) => str_replace( 'WHERE 1=1', 'WHERE 1=0', $sql );

	expect( with_filter( 'posts_request', $nothing, fn () => found( 'oak' ) ) )->toBe( array() );
} );

it( 'gives another plugin the fields that it adds', function () {
	three_posts();
	$posts = with_filter( 'posts_fields', fn ( string $fields ) => "$fields, 42 AS answer", fn () => ( new WP_Query( array( 's' => 'oak' ) ) )->posts );

	expect( array_map( fn ( WP_Post $post ) => (int) $post->answer, $posts ) )->toBe( array( 42, 42 ) );
} );

it( 'does not take the results of another search from the cache', function () {
	[ $table, $cabinet ] = three_posts();
	expect( ( new WP_Query( array( 's' => 'oak' ) ) )->found_posts )->toBe( 2 );

	$by_wordpress = by_wordpress( fn () => array_column( ( new WP_Query( array( 's' => 'made of oak' ) ) )->posts, 'ID' ) );
	expect( $by_wordpress )->toBe( array( $table ) )
		->and( array_column( ( new WP_Query( array( 's' => 'oka' ) ) )->posts, 'ID' ) )->toBe( array() )
		->and( array_column( ( new WP_Query( array( 's' => 'cabinte' ) ) )->posts, 'ID' ) )->toBe( array( $cabinet ) );
} );

it( 'has only comments on the posts that were found in a feed of comments', function () {
	[ $table, , $walnut ] = three_posts();

	foreach ( array( $table, $walnut ) as $id ) {
		wp_insert_comment( array( 'comment_post_ID' => $id, 'comment_content' => "On $id", 'comment_approved' => 1 ) );
	}

	$query = new WP_Query( array( 's' => 'oak', 'feed' => 'comments-rss2', 'withcomments' => 1 ) );
	expect( array_map( fn ( WP_Comment $comment ) => (int) $comment->comment_post_ID, $query->comments ?? array() ) )->toBe( array( $table ) );
} );

it( 'gives posts in every form that a query can ask for', function () {
	$parent = a_post( 'Oak guide', '', array( 'post_type' => 'page' ) );
	$child  = a_post( 'Child', 'About oak.', array( 'post_type' => 'page', 'post_parent' => $parent ) );
	$posts  = fn ( array $more ) => ( new WP_Query( array( 's' => 'oak' ) + $more ) )->posts;

	expect( array_map( get_class( ... ), $posts( array() ) ) )->toBe( array( WP_Post::class, WP_Post::class ) )
		->and( array_column( $posts( array() ), 'ID' ) )->toBe( array( $parent, $child ) )
		->and( $posts( array( 'fields' => 'ids' ) ) )->toBe( array( $parent, $child ) )
		->and( $posts( array( 'fields' => 'id=>parent' ) ) )->toEqual( by_wordpress( fn () => $posts( array( 'fields' => 'id=>parent' ) ) ) );
} );

it( 'tells other plugins how many posts there are', function ( string $fields ) {
	three_posts();
	$query = with_filter( 'found_posts', fn ( int $count ) => $count + 100, fn () => new WP_Query( array( 's' => 'oak', 'fields' => $fields, 'posts_per_page' => 1 ) ) );

	expect( $query->found_posts )->toBe( 102 )->and( (int) $query->max_num_pages )->toBe( 102 );
} )->with( array( '', 'ids', 'id=>parent' ) );

it( 'needs only a few queries for a page of results', function () {
	three_posts();
	wp_cache_flush();
	$before = $GLOBALS['wpdb']->num_queries;
	new WP_Query( array( 's' => 'oak table', 'update_post_meta_cache' => false, 'update_post_term_cache' => false ) );

	expect( $GLOBALS['wpdb']->num_queries - $before )->toBeLessThan( 12 );
} );

it( 'lets a site change weights and synonyms without a new index', function () {
	[ $table, $cabinet, $walnut ] = three_posts();

	expect( with_filter( 'ikes_fast_site_search_weights', fn () => array( 'content' => 1 ), fn () => found( 'oak' ) ) )->toBe( array( $table ) )
		->and( with_filter( 'ikes_fast_site_search_synonyms', fn () => array( 'Nogal' => array( 'WALNUT' ) ), fn () => found( 'nogal' ) ) )->toBe( array( $walnut ) );
} );

it( 'does not mind nonsense from a filter', function ( string $hook, mixed $nonsense ) {
	[ $table, $cabinet ] = three_posts();

	expect( with_filter( $hook, fn () => $nonsense, fn () => found( 'oak', array( 'post__in' => array( $cabinet ) ) ) ) )->toBeIn( array( array( $cabinet ), array() ) );
} )->with( array(
	'weights'  => array( 'ikes_fast_site_search_weights', array( 'title' => 'much', 'content' => -1, 'excerpt' => NAN, 5 => array() ) ),
	'no array' => array( 'ikes_fast_site_search_weights', null ),
	'synonyms' => array( 'ikes_fast_site_search_synonyms', array( 'oak' => 'pine', 'elm' => array( null, 5 ), '' => array( '' ) ) ),
	'stemmer'  => array( 'ikes_fast_site_search_stemmer', 'porter' ),
) );

it( 'indexes types, taxonomies and custom fields as a site wants', function () {
	register_post_type( 'recipe', array( 'public' => false ) );
	register_taxonomy( 'mood', 'recipe', array( 'public' => false ) );
	$recipe = a_post( 'Soup', '', array( 'post_type' => 'recipe' ) );
	wp_set_object_terms( $recipe, 'cheerful', 'mood' );
	update_post_meta( $recipe, 'spice', 'cardamom' );
	$page = a_post( 'Oak guide', '', array( 'post_type' => 'page' ) );

	$types      = fn () => array( 'post', 'recipe' );
	$taxonomies = fn ( array $names ) => array( ...$names, 'mood' );
	$keys       = fn ( array $names ) => array( ...$names, 'spice' );

	with_filter( 'ikes_fast_site_search_post_types', $types, fn () => with_filter( 'ikes_fast_site_search_taxonomies', $taxonomies, fn () => with_filter( 'ikes_fast_site_search_meta_keys', $keys, function () use ( $recipe, $page ) {
		hourly_check();

		expect( found( 'soup', array( 'post_type' => 'recipe' ) ) )->toBe( array( $recipe ) )
			->and( found( 'cheerful', array( 'post_type' => 'recipe' ) ) )->toBe( array( $recipe ) )
			->and( found( 'cardamom', array( 'post_type' => 'recipe' ) ) )->toBe( array( $recipe ) )
			// A search for anything has what the site wants to be found, and one for pages has pages.
			->and( found( 'oak' ) )->toBe( array() )
			->and( found( 'oak', array( 'post_type' => 'page' ) ) )->toBe( array( $page ) )
			->and( is_answered( array( 's' => 'oak', 'post_type' => 'page' ) ) )->toBeFalse();
	} ) ) );

	unregister_post_type( 'recipe' );
	unregister_taxonomy( 'mood' );
} );

it( 'goes on when another plugin names something impossible to index', function ( mixed $name ) {
	$id = a_post( 'Oak cabinet', '', array( 'meta_input' => array( 'isbn' => 'walnut', 5 => 'maple' ) ) );

	with_filter(
		'ikes_fast_site_search_meta_keys',
		fn () => array( 'isbn', $name ),
		function () use ( $id ) {
			hourly_check();
			$option = get_option( 'ikes_fast_site_search_index' );
			$state  = json_decode( (string) $option, true );

			expect( found( 'walnut' ) )->toBe( array( $id ) )
				->and( found( 'maple' ) )->toBe( array() )
				->and( $state['next'] ?? null )->toBeNull();

			// Or a new index would be made every hour.
			hourly_check();
			expect( get_option( 'ikes_fast_site_search_index' ) )->toBe( $option );
		}
	);
} )->with( array(
	'nothing'       => array( '' ),
	'a number'      => array( 5 ),
	'a list'        => array( array( 'isbn' ) ),
	'broken text'   => array( "isbn\xff" ),
) );

it( 'loads nothing for WPGraphQL on a site that does not have it', function () {
	three_posts();

	expect( found( 'oak' ) )->toHaveCount( 2 )->and( class_exists( GraphQLPage::class, false ) )->toBeFalse();
} )->skip( fn () => class_exists( 'WPGraphQL' ), 'WPGraphQL is on this site.' );

it( 'yields Jetpack Search only when stepping aside and marks REST searches nocache for LiteSpeed', function () {
	three_posts();

	$jetpack = array();
	$check   = function ( mixed $posts, WP_Query $query ) use ( &$jetpack ): mixed {
		$jetpack[] = apply_filters( 'jetpack_search_should_handle_query', true, $query );

		return $posts;
	};

	$nocache = 0;
	$listen  = function () use ( &$nocache ): void {
		++$nocache;
	};

	with_filter(
		'posts_pre_query',
		$check,
		function () use ( $listen, &$jetpack, &$nocache ) {
			with_filter(
				'litespeed_control_set_nocache',
				$listen,
				function () use ( &$jetpack, &$nocache ) {
					// Answered non-REST search: Jetpack Search steps aside, LiteSpeed REST nocache does not fire.
					expect( found( 'oak' ) )->toHaveCount( 2 )
						->and( $jetpack )->toBe( array( false ) )
						->and( $nocache )->toBe( 0 );

					// Quoted phrase (Fast Site Search steps aside): Jetpack Search stays enabled.
					$jetpack = array();
					expect( found( '"oak table"' ) )->toBeArray()
						->and( $jetpack )->toBe( array( true ) );

					// Settings REST endpoint marks LiteSpeed nocache so Hostinger's 7-day REST cache cannot serve stale status.
					wp_set_current_user( 1 );

					try {
						$response = rest_do_request( new WP_REST_Request( 'GET', '/ikes-fast-site-search/v1/index' ) );
						expect( $response->get_status() )->toBe( 200 )
							->and( $nocache )->toBe( 1 );
					} finally {
						wp_set_current_user( 0 );
					}
				}
			);
		},
		9
	);
} );
