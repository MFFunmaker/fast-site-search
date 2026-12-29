<?php

/**
 * For whole words that are spelled right, a search finds the same posts as WordPress does, whatever else the query asks
 * for. Only their order and the ways to miss a word differ.
 */

/**
 * The posts that all these tests search. They only read, so the posts are made once.
 *
 * @return array{author: int, posts: array<string, int>}
 */
function shop(): array {
	static $shop = null;

	if ( $shop ) {
		return $shop;
	}

	empty_site();

	$author = wp_insert_user( array( 'user_login' => 'writer', 'user_pass' => 'x', 'display_name' => 'Zebulon', 'role' => 'author' ) );
	$posts  = array(
		'oak'     => a_post( 'Oak cabinet', 'Solid timber with brass hinges.', array( 'post_date' => '2020-01-01 00:00:00' ) ),
		'walnut'  => a_post( 'Walnut cabinet', 'Veneer on timber.', array( 'post_date' => '2021-01-01 00:00:00', 'post_author' => $author ) ),
		'page'    => a_post( 'Timber guide', 'Oak and walnut compared.', array( 'post_type' => 'page', 'post_date' => '2022-01-01 00:00:00' ) ),
		'excerpt' => a_post( 'Bench', 'Plain.', array( 'post_excerpt' => 'A walnut top.', 'post_date' => '2023-01-01 00:00:00' ) ),
		'draft'   => a_post( 'Draft cabinet', 'Walnut.', array( 'post_status' => 'draft' ) ),
		'future'  => a_post( 'Future cabinet', 'Walnut.', array( 'post_status' => 'future', 'post_date' => '2099-01-01 00:00:00' ) ),
		'private' => a_post( 'Private cabinet', 'Walnut.', array( 'post_status' => 'private', 'post_author' => $author ) ),
		'locked'  => a_post( 'Locked cabinet', 'Walnut.', array( 'post_password' => 'secret' ) ),
	);

	wp_set_object_terms( $posts['walnut'], array( wp_insert_term( 'Furniture', 'category' )['term_id'] ), 'category' );
	update_post_meta( $posts['oak'], 'price', '100' );
	end_request();

	return $shop = compact( 'author', 'posts' );
}

beforeEach( function () {
	[ 'author' => $this->author, 'posts' => $this->posts ] = shop();
	wp_set_current_user( 0 );
} );

dataset( 'searches', array( 'cabinet', 'walnut', 'timber walnut', 'WALNUT  Cabinet', 'brass hinges timber', 'nothinghere', 'walnut nothinghere' ) );

dataset( 'queries', array(
	'plain'                 => array( array() ),
	'one post type'         => array( array( 'post_type' => 'page' ) ),
	'two post types'        => array( array( 'post_type' => array( 'post', 'page' ) ) ),
	'any post type'         => array( array( 'post_type' => 'any' ) ),
	'media'                 => array( array( 'post_type' => 'attachment', 'post_status' => 'inherit' ) ),
	'category'              => array( array( 'category_name' => 'furniture' ) ),
	'not in category'       => array( array( 'tax_query' => array( array( 'taxonomy' => 'category', 'field' => 'slug', 'terms' => 'furniture', 'operator' => 'NOT IN' ) ) ) ),
	'custom field'          => array( array( 'meta_key' => 'price', 'meta_value' => '100' ) ),
	'dates'                 => array( array( 'date_query' => array( array( 'after' => '2020-06-01', 'before' => '2022-06-01' ) ) ) ),
	'published'             => array( array( 'post_status' => 'publish' ) ),
	'drafts'                => array( array( 'post_status' => 'draft' ) ),
	'drafts and published'  => array( array( 'post_status' => array( 'publish', 'draft' ) ) ),
	'statuses as text'      => array( array( 'post_status' => 'publish,future' ) ),
	'any status'            => array( array( 'post_status' => 'any' ) ),
	'without filters'       => array( array( 'suppress_filters' => true ) ),
) );

it( 'finds the same posts as a visitor', function ( string $search, array $query ) {
	$expected = found_by_wordpress( $search, $query );
	$words    = preg_split( '/\s+/', $search );
	$scope    = array_intersect_key( $query, array( 'post_type' => true ) );

	// The one difference: when no post of these types has all the words, posts with any of them are shown.
	if ( is_answered( $query ) && count( $words ) > 1 && ! found_by_wordpress( $search, $scope ) ) {
		$expected = array_unique( array_merge( ...array_map( fn ( string $word ) => found_by_wordpress( $word, $query ), $words ) ) );
	}

	expect( found( $search, $query ) )->toEqualCanonicalizing( $expected );
} )->with( 'searches' )->with( 'queries' );

it( 'leaves searches to WordPress that the index has no posts for', function ( array $query, bool $is_answered ) {
	expect( is_answered( $query ) )->toBe( $is_answered );
} )->with( array(
	'plain'                => array( array(), true ),
	'published'            => array( array( 'post_status' => 'publish' ), true ),
	'pages'                => array( array( 'post_type' => 'page' ), true ),
	'drafts'               => array( array( 'post_status' => 'draft' ), false ),
	'drafts and published' => array( array( 'post_status' => array( 'publish', 'draft' ) ), false ),
	'any status'           => array( array( 'post_status' => 'any' ), false ),
	'media'                => array( array( 'post_type' => 'attachment', 'post_status' => 'inherit' ), false ),
	'some media'           => array( array( 'post_type' => array( 'post', 'attachment' ) ), false ),
	'exact'                => array( array( 'exact' => true ), false ),
	'a phrase'             => array( array( 's' => '"oak cabinet"' ), false ),
	'an excluded word'     => array( array( 's' => 'cabinet -oak' ), false ),
	'one column'           => array( array( 'search_columns' => array( 'post_title' ) ), false ),
) );

it( 'leaves a search in the admin to WordPress', function () {
	set_current_screen( 'edit.php' );

	try {
		expect( is_answered( array() ) )->toBeFalse();
	} finally {
		unset( $GLOBALS['current_screen'] );
	}
} );

it( 'finds the same posts for one author', function ( string $search ) {
	$query = array( 'author' => $this->author );

	expect( found( $search, $query ) )->toEqualCanonicalizing( found_by_wordpress( $search, $query ) );
} )->with( array( 'cabinet', 'walnut', 'timber walnut' ) );

/**
 * WordPress also finds private posts for those who may read them, and posts with a password for everyone who is logged
 * in. The index has neither, so nobody can learn from a search what is in them.
 */
it( 'finds only public posts, whoever is logged in', function ( string $role, string $search, array $only_wordpress ) {
	wp_set_current_user(
		match ( $role ) {
			'administrator' => get_user_by( 'login', 'admin' )->ID,
			'author'        => $this->author,
			'subscriber'    => get_user_by( 'login', 'reader' )->ID ?? wp_insert_user( array( 'user_login' => 'reader', 'user_pass' => 'x', 'role' => 'subscriber' ) ),
		}
	);

	$hidden = array_map( fn ( string $name ) => $this->posts[ $name ], $only_wordpress );
	expect( array( ...found( $search ), ...$hidden ) )->toEqualCanonicalizing( found_by_wordpress( $search ) );
} )->with( array(
	'subscriber'    => array( 'subscriber', 'cabinet', array( 'locked' ) ),
	'author'        => array( 'author', 'walnut', array( 'locked', 'private' ) ),
	'administrator' => array( 'administrator', 'cabinet', array( 'locked', 'private' ) ),
) );

it( 'never shows a visitor a post that is not public', function ( string $search ) {
	$hidden = array_intersect_key( $this->posts, array_flip( array( 'draft', 'future', 'private', 'locked' ) ) );

	expect( array_intersect( found( $search ), $hidden ) )->toBe( array() );
} )->with( array( 'cabinet', 'walnut', 'draft', 'private cabinet', 'locked', 'lokced', 'futur' ) );

it( 'sorts as the query asks', function ( array $order ) {
	expect( found( 'walnut', $order ) )->toBe( found_by_wordpress( 'walnut', $order ) );
} )->with( array(
	'date'          => array( array( 'orderby' => 'date' ) ),
	'oldest first'  => array( array( 'orderby' => 'date', 'order' => 'ASC' ) ),
	'title'         => array( array( 'orderby' => 'title', 'order' => 'ASC' ) ),
	'several'       => array( array( 'orderby' => array( 'post_type' => 'ASC', 'ID' => 'DESC' ) ) ),
) );

it( 'answers the search of the REST API', function () {
	$request = new WP_REST_Request( 'GET', '/wp/v2/posts' );
	$request->set_query_params( array( 'search' => 'walnut', 'per_page' => 1, 'orderby' => 'relevance' ) );
	$response = rest_do_request( $request );

	expect( $response->get_headers()['X-WP-Total'] )->toBe( 2 )
		->and( $response->get_data()[0]['id'] )->toBe( $this->posts['walnut'] );
} );
