<?php

/**
 * For whole words that are spelled right, a search finds what WordPress finds, whatever else the query asks for.
 *
 * There are two differences. When few posts have all words, those with some of them follow. And the index never has
 * anything that not every visitor may read.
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
	'plain'                 => array( array(), true ),
	'one post type'         => array( array( 'post_type' => 'page' ), true ),
	'two post types'        => array( array( 'post_type' => array( 'post', 'page' ) ), true ),
	'any post type'         => array( array( 'post_type' => 'any' ), true ),
	'published'             => array( array( 'post_status' => 'publish' ), true ),
	'category'              => array( array( 'category_name' => 'furniture' ), true ),
	'not in category'       => array( array( 'tax_query' => array( array( 'taxonomy' => 'category', 'field' => 'slug', 'terms' => 'furniture', 'operator' => 'NOT IN' ) ) ), true ),
	'custom field'          => array( array( 'meta_key' => 'price', 'meta_value' => '100' ), true ),
	'no custom field'       => array( array( 'meta_query' => array( array( 'key' => 'price', 'compare' => 'NOT EXISTS' ) ) ), true ),
	'dates'                 => array( array( 'date_query' => array( array( 'after' => '2020-06-01', 'before' => '2022-06-01' ) ) ), true ),
	'year'                  => array( array( 'year' => 2021 ), true ),
	'no password'           => array( array( 'has_password' => false ), false ),
	'one column'            => array( array( 'search_columns' => array( 'post_title' ) ), true ),
	'two columns'           => array( array( 'search_columns' => array( 'post_content', 'post_excerpt' ) ), true ),
	'media'                 => array( array( 'post_type' => 'attachment', 'post_status' => 'inherit' ), false ),
	'some media'            => array( array( 'post_type' => array( 'post', 'attachment' ), 'post_status' => array( 'publish', 'inherit' ) ), false ),
	'drafts'                => array( array( 'post_status' => 'draft' ), false ),
	'drafts and published'  => array( array( 'post_status' => array( 'publish', 'draft' ) ), false ),
	'statuses as text'      => array( array( 'post_status' => 'publish,future' ), false ),
	'any status'            => array( array( 'post_status' => 'any' ), false ),
	'without filters'       => array( array( 'suppress_filters' => true ), false ),
) );

/**
 * What WordPress finds for at least one of the words.
 */
function found_for_any( string $search, array $query ): array {
	return array_values( array_unique( array_merge( ...array_map( fn ( string $word ) => found_by_wordpress( $word, $query ), preg_split( '/\s+/', $search ) ) ) ) );
}

it( 'finds the same posts by relevance, and those with some of the words', function ( string $search, array $query, bool $is_answered ) {
	expect( is_answered( $query ) )->toBe( $is_answered )
		->and( found( $search, $query ) )->toEqualCanonicalizing( $is_answered ? found_for_any( $search, $query ) : found_by_wordpress( $search, $query ) );
} )->with( 'searches' )->with( 'queries' );

it( 'finds the same posts in another order', function ( string $search, array $query ) {
	$query   += array( 'orderby' => 'date' );
	$expected = found_by_wordpress( $search, $query );

	// Only when no post has all words does it show those with some of them.
	expect( found( $search, $query ) )->toBe( $expected || ! is_answered( $query ) ? $expected : found_by_wordpress( '', array( 'post__in' => found_for_any( $search, $query ) ? found_for_any( $search, $query ) : array( 0 ), 'post_type' => 'any' ) + $query ) );
} )->with( 'searches' )->with( 'queries' );

it( 'sorts as the query asks', function ( array $order ) {
	expect( found( 'walnut', $order ) )->toBe( found_by_wordpress( 'walnut', $order ) );
} )->with( array(
	'oldest first'  => array( array( 'orderby' => 'date', 'order' => 'ASC' ) ),
	'title'         => array( array( 'orderby' => 'title', 'order' => 'ASC' ) ),
	'several'       => array( array( 'orderby' => array( 'post_type' => 'ASC', 'ID' => 'DESC' ) ) ),
	'a feed'        => array( array( 'feed' => 'rss2' ) ),
) );

it( 'leaves to WordPress what only WordPress can do', function ( array $query, array $names ) {
	expect( is_answered( $query ) )->toBeFalse()
		->and( found( '', $query ) )->toEqualCanonicalizing( array_map( fn ( string $name ) => $this->posts[ $name ], $names ) );
} )->with( array(
	'exact'                         => array( array( 's' => 'Bench', 'exact' => true ), array( 'excerpt' ) ),
	'a phrase'                      => array( array( 's' => '"oak cabinet"' ), array( 'oak' ) ),
	'a phrase without its end'      => array( array( 's' => '"oak cabinet' ), array( 'oak' ) ),
	'a sentence'                    => array( array( 's' => 'brass hinges', 'sentence' => true ), array( 'oak' ) ),
	'an excluded word'              => array( array( 's' => 'cabinet -oak' ), array( 'walnut' ) ),
	'one excluded after a comma'    => array( array( 's' => 'cabinet,-oak' ), array( 'walnut' ) ),
) );

it( 'is not confused by things that only look like that', function ( string $search, array $names ) {
	expect( is_answered( array( 's' => $search ) ) )->toBeTrue()
		->and( array_slice( found( $search ), 0, count( $names ) ) )->toEqualCanonicalizing( array_map( fn ( string $name ) => $this->posts[ $name ], $names ) );
} )->with( array(
	'one word in quotation marks' => array( '"oak"', array( 'oak', 'page' ) ),
	'more than nine words'        => array( 'b c d e f g h j walnut cabinet', array( 'walnut' ) ),
	'a common word and another'   => array( 'the oak', array( 'oak', 'page' ) ),
	'a single letter'             => array( 'q oak', array( 'oak', 'page' ) ),
	'an apostrophe'               => array( "oak's", array( 'oak', 'page' ) ),
) );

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
	expect( is_answered( array( 's' => $search ) ) )->toBeTrue()
		->and( array( ...found( $search ), ...$hidden ) )->toEqualCanonicalizing( found_by_wordpress( $search ) );
} )->with( array(
	'subscriber'    => array( 'subscriber', 'cabinet', array( 'locked' ) ),
	'author'        => array( 'author', 'walnut', array( 'locked', 'private' ) ),
	'administrator' => array( 'administrator', 'cabinet', array( 'locked', 'private' ) ),
) );

it( 'never shows a visitor a post that is not public', function ( string $search, array $query ) {
	$hidden = array_intersect_key( $this->posts, array_flip( array( 'draft', 'future', 'private', 'locked' ) ) );

	expect( array_intersect( found( $search, $query ), $hidden ) )->toBe( array() );
} )->with( array( 'cabinet', 'walnut', 'draft', 'private cabinet', 'locked', 'lokced', 'futur' ) )->with( array(
	'by relevance' => array( array() ),
	'by date'      => array( array( 'orderby' => 'date' ) ),
) );

it( 'leaves editors to WordPress, who also look for what is not public', function ( Closure $is_editing ) {
	wp_set_current_user( get_user_by( 'login', 'admin' )->ID );

	expect( $is_editing( fn () => is_answered( array() ) ) )->toBeFalse();
} )->with( array(
	'a list in the admin'   => array(
		function ( Closure $search ) {
			set_current_screen( 'edit.php' );

			try {
				return $search();
			} finally {
				unset( $GLOBALS['current_screen'] );
			}
		},
	),
	'Ajax from the admin'   => array(
		function ( Closure $search ) {
			$_SERVER['HTTP_REFERER'] = admin_url( 'post.php?post=1' );

			try {
				return with_filter( 'wp_doing_ajax', '__return_true', $search );
			} finally {
				unset( $_SERVER['HTTP_REFERER'] );
			}
		},
	),
) );

it( 'answers visitors whose search goes through Ajax', function () {
	set_current_screen( 'edit.php' );
	$_SERVER['HTTP_REFERER'] = home_url( '/shop/' );

	try {
		$found = with_filter( 'wp_doing_ajax', '__return_true', fn () => array( is_answered( array( 'post_status' => 'publish' ) ), found( 'wlanut', array( 'post_status' => 'publish' ) ) ) );
	} finally {
		unset( $GLOBALS['current_screen'], $_SERVER['HTTP_REFERER'] );
	}

	expect( $found[0] )->toBeTrue()->and( $found[1] )->toContain( $this->posts['walnut'] );
} );

it( 'answers the search of the REST API', function () {
	$request = new WP_REST_Request( 'GET', '/wp/v2/posts' );
	$request->set_query_params( array( 'search' => 'walnut', 'per_page' => 1, 'orderby' => 'relevance' ) );
	$response = rest_do_request( $request );

	expect( $response->get_headers()['X-WP-Total'] )->toBe( 2 )
		->and( $response->get_data()[0]['id'] )->toBe( $this->posts['walnut'] );
} );
