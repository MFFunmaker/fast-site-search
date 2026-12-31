<?php

/**
 * Whatever changes a post in WordPress, the index follows.
 */

beforeEach( fn () => empty_site() );

it( 'follows a post through its life', function () {
	$id = a_post( 'Walnut cabinet', '', array( 'post_status' => 'draft' ) );
	expect( found( 'walnut' ) )->toBe( array() );

	wp_publish_post( $id );
	end_request();
	expect( found( 'walnut' ) )->toBe( array( $id ) );

	rename_post( $id, 'Oak cabinet' );
	expect( found( 'walnut' ) )->toBe( array() )->and( found( 'oak' ) )->toBe( array( $id ) );

	wp_trash_post( $id );
	end_request();
	expect( found( 'oak' ) )->toBe( array() );

	wp_untrash_post( $id );
	wp_publish_post( $id );
	end_request();
	expect( found( 'oak' ) )->toBe( array( $id ) );

	wp_delete_post( $id, true );
	end_request();
	expect( found( 'oak' ) )->toBe( array() )->and( index()->posts )->toBe( 0 );
} );

it( 'takes a post out that gets a password, and back in without it', function () {
	$id = a_post( 'Walnut cabinet' );
	wp_update_post( array( 'ID' => $id, 'post_password' => 'secret' ) );
	end_request();
	expect( index()->posts )->toBe( 0 );

	wp_update_post( array( 'ID' => $id, 'post_password' => '' ) );
	end_request();
	expect( found( 'walnut' ) )->toBe( array( $id ) );
} );

it( 'follows the terms of a post', function ( string $taxonomy, Closure $change, string $search, bool $is_found ) {
	$term = wp_insert_term( 'Marquetry', $taxonomy )['term_id'];
	$id   = a_post( 'Cabinet' );
	wp_set_object_terms( $id, array( $term ), $taxonomy );
	end_request();
	expect( found( 'marquetry' ) )->toBe( array( $id ) );

	$change( $id, $term, $taxonomy );
	end_request();

	if ( wp_next_scheduled( 'ikes_fast_site_search_work' ) ) {
		background_work();
	}

	expect( found( $search ) )->toBe( $is_found ? array( $id ) : array() );
} )->with( array( 'category', 'post_tag' ) )->with( array(
	'renamed'              => array( fn ( int $id, int $term, string $taxonomy ) => wp_update_term( $term, $taxonomy, array( 'name' => 'Inlay' ) ), 'inlay', true ),
	'renamed, old name'    => array( fn ( int $id, int $term, string $taxonomy ) => wp_update_term( $term, $taxonomy, array( 'name' => 'Inlay' ) ), 'marquetry', false ),
	'replaced'             => array( fn ( int $id, int $term, string $taxonomy ) => wp_set_object_terms( $id, array(), $taxonomy ), 'marquetry', false ),
	'taken off the post'   => array( fn ( int $id, int $term, string $taxonomy ) => wp_remove_object_terms( $id, $term, $taxonomy ), 'marquetry', false ),
	'deleted'              => array( fn ( int $id, int $term, string $taxonomy ) => wp_delete_term( $term, $taxonomy ), 'marquetry', false ),
	'joined by another'    => array( fn ( int $id, int $term, string $taxonomy ) => wp_add_object_terms( $id, wp_insert_term( 'Veneer', $taxonomy )['term_id'], $taxonomy ), 'veneer', true ),
) );

it( 'renames a category without a query for each of its posts', function () {
	$term = wp_insert_term( 'Marquetry', 'category' )['term_id'];

	for ( $i = 0; $i < 60; $i++ ) {
		wp_set_object_terms( wp_insert_post( array( 'post_title' => "Cabinet $i", 'post_status' => 'publish' ) ), array( $term ), 'category' );
	}

	end_request();
	background_work();
	wp_cache_flush();

	$statements = own_statements(
		function () use ( $term ) {
			wp_update_term( $term, 'category', array( 'name' => 'Inlay' ) );
			end_request();
		}
	);

	expect( count( $statements ) )->toBeLessThan( 6 );
	background_work();
	expect( found( 'inlay' ) )->toHaveCount( 60 );
} );

it( 'does nothing when a category changes in other ways', function () {
	$term = wp_insert_term( 'Marquetry', 'category' )['term_id'];
	$id   = a_post( 'Cabinet' );
	wp_set_object_terms( $id, array( $term ), 'category' );
	end_request();

	wp_update_term( $term, 'category', array( 'description' => 'Pictures in wood' ) );
	expect( index()->waiting )->toBe( 0 );
} );

it( 'follows an indexed custom field', function ( Closure $change, string $search, bool $is_found ) {
	$id   = a_post( 'Cabinet' );
	$meta = add_post_meta( $id, '_sku', 'KX9041' );
	end_request();
	expect( found( 'kx9041' ) )->toBe( array( $id ) );

	$change( $id, $meta );
	end_request();
	expect( found( $search ) )->toBe( $is_found ? array( $id ) : array() );
} )->with( array(
	'changed'                => array( fn ( int $id ) => update_post_meta( $id, '_sku', 'KX9042' ), 'kx9042', true ),
	'changed, old value'     => array( fn ( int $id ) => update_post_meta( $id, '_sku', 'KX9042' ), 'kx9041', false ),
	'deleted'                => array( fn ( int $id ) => delete_post_meta( $id, '_sku' ), 'kx9041', false ),
	'deleted from all posts' => array( fn ( int $id ) => delete_post_meta_by_key( '_sku' ), 'kx9041', false ),
	'given another name'     => array( fn ( int $id, int $meta ) => update_metadata_by_mid( 'post', $meta, 'KX9041', 'old_code' ), 'kx9041', false ),
) );

it( 'does not care about custom fields that are not indexed', function () {
	$id = a_post( 'Cabinet' );
	update_post_meta( $id, '_edit_lock', time() );
	expect( index()->waiting )->toBe( 0 );
} );

it( 'follows the author of a post', function ( Closure $change, string $search, bool $is_found ) {
	$author = wp_insert_user( array( 'user_login' => 'thessaly', 'user_pass' => 'x', 'display_name' => 'Thessaly' ) );
	$other  = wp_insert_user( array( 'user_login' => 'barnaby', 'user_pass' => 'x', 'display_name' => 'Barnaby' ) );
	$id     = a_post( 'Cabinet', '', array( 'post_author' => $author ) );
	expect( found( 'thessaly' ) )->toBe( array( $id ) );

	$change( $author, $other );
	end_request();
	background_work();
	expect( found( $search ) )->toBe( $is_found ? array( $id ) : array() );
} )->with( array(
	'renamed'                          => array( fn ( int $author, int $other ) => wp_update_user( array( 'ID' => $author, 'display_name' => 'Ondine' ) ), 'ondine', true ),
	'deleted, posts given to another'  => array( fn ( int $author, int $other ) => wp_delete_user( $author, $other ), 'barnaby', true ),
	'deleted, old name'                => array( fn ( int $author, int $other ) => wp_delete_user( $author, $other ), 'thessaly', false ),
) )->skip( fn () => is_multisite(), 'Users belong to the network there.' );

it( 'follows a post that gets another type', function () {
	register_post_type( 'hidden_kind', array( 'public' => false ) );
	$id = a_post( 'Walnut cabinet', '', array( 'post_type' => 'hidden_kind' ) );
	expect( found( 'walnut' ) )->toBe( array() );

	set_post_type( $id, 'page' );
	end_request();
	expect( found( 'walnut' ) )->toBe( array( $id ) );

	set_post_type( $id, 'hidden_kind' );
	end_request();
	expect( index()->posts )->toBe( 0 );
} );

it( 'does not read a post again for each comment', function () {
	$id         = a_post( 'Oak cabinet' );
	$statements = own_statements(
		function () use ( $id ) {
			wp_insert_comment( array( 'comment_post_ID' => $id, 'comment_content' => 'Nice', 'comment_approved' => 1 ) );
			end_request();
		}
	);

	expect( $statements )->toBe( array() );

	// WooCommerce saves the new rating of a product when its reviews have been counted.
	$statements = with_filter(
		'wp_update_comment_count',
		clean_post_cache( ... ),
		fn () => own_statements(
			function () use ( $id ) {
				wp_insert_comment( array( 'comment_post_ID' => $id, 'comment_content' => 'Five stars', 'comment_approved' => 1 ) );
				end_request();
			}
		),
		20
	);

	expect( $statements )->toBe( array() );

	// Something else in the same request still counts.
	wp_insert_comment( array( 'comment_post_ID' => $id, 'comment_content' => 'Again', 'comment_approved' => 1 ) );
	rename_post( $id, 'Walnut cabinet' );
	expect( found( 'walnut' ) )->toBe( array( $id ) );
} );

it( 'reads posts again when another plugin asks for it', function () {
	$id   = a_post( 'Cabinet' );
	$text = 'marquetry';

	with_filter(
		'ikes_fast_site_search_fields',
		function ( array $fields ) use ( &$text ) {
			return array( 'extra' => $text ) + $fields;
		},
		function () use ( $id, &$text ) {
			$weights = fn ( array $weights ) => array( 'extra' => 1 ) + $weights;

			do_action( 'ikes_fast_site_search_reindex', $id );
			end_request();
			expect( with_filter( 'ikes_fast_site_search_weights', $weights, fn () => found( 'marquetry' ) ) )->toBe( array( $id ) );

			$text = 'veneer';
			do_action( 'ikes_fast_site_search_reindex', array( $id ) );
			end_request();
			expect( with_filter( 'ikes_fast_site_search_weights', $weights, fn () => found( 'veneer' ) ) )->toBe( array( $id ) );
		}
	);
} );

it( 'lets another plugin leave posts out', function () {
	$hidden = a_post( 'Oak cabinet' );
	$shown  = a_post( 'Oak table' );

	with_filter(
		'ikes_fast_site_search_post_ids',
		fn ( array $ids ) => array_diff( $ids, array( $hidden ) ),
		function () use ( $hidden, $shown ) {
			do_action( 'ikes_fast_site_search_reindex', array( $hidden, $shown ) );
			end_request();
			expect( found( 'oak' ) )->toBe( array( $shown ) )->and( index()->posts )->toBe( 1 );

			check_everything();
			expect( found( 'oak' ) )->toBe( array( $shown ) )->and( index()->posts )->toBe( 1 );
		}
	);

	// The daily check notices that nobody leaves it out any more.
	check_everything();
	expect( found( 'oak' ) )->toEqualCanonicalizing( array( $hidden, $shown ) )->and( index()->posts )->toBe( 2 );
} );

it( 'indexes a change that is made late in the shutdown', function () {
	$id   = a_post( 'Oak cabinet' );
	$late = fn () => wp_update_post( array( 'ID' => $id, 'post_title' => 'Fir cabinet' ) );
	with_filter( 'shutdown', $late, fn () => end_request(), 2000 );

	background_work();
	expect( found( 'fir' ) )->toBe( array( $id ) );
} );

it( 'finds a change that nobody told WordPress about, within a day', function () {
	global $wpdb;
	$changed = a_post( 'Oak cabinet' );
	$gone    = a_post( 'Oak table' );
	$hidden  = a_post( 'Oak shelf' );
	$wpdb->update( $wpdb->posts, array( 'post_title' => 'Fir cabinet', 'post_modified' => '2030-01-01 00:00:00' ), array( 'ID' => $changed ) );
	$wpdb->delete( $wpdb->posts, array( 'ID' => $gone ) );
	$wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => $hidden ) );
	$wpdb->insert( $wpdb->posts, array( 'post_title' => 'Fir shelf', 'post_status' => 'publish', 'post_modified' => '2030-01-01 00:00:00' ) );
	$new = $wpdb->insert_id;

	check_everything();
	expect( found( 'fir' ) )->toEqualCanonicalizing( array( $changed, $new ) )->and( index()->posts )->toBe( 2 );
} );

it( 'looks at every post only once a day', function () {
	$id = a_post( 'Oak cabinet' );
	$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_title' => 'Fir cabinet', 'post_modified' => '2030-01-01 00:00:00' ), array( 'ID' => $id ) );

	hourly_check();
	expect( found( 'oak' ) )->toBe( array( $id ) );
} );

it( 'does not index drafts, revisions and menus', function () {
	$id = a_post( 'Oak cabinet' );
	wp_save_post_revision( $id );
	rename_post( $id, 'Walnut cabinet' );
	wp_create_nav_menu( 'Oak menu' );
	a_post( 'Oak draft', '', array( 'post_status' => 'draft' ) );
	a_post( 'Oak picture', '', array( 'post_type' => 'attachment', 'post_status' => 'inherit' ) );

	expect( index()->posts )->toBe( 1 )->and( index()->waiting )->toBe( 0 );
} );

it( 'has nothing to say about an empty site, and breaks nothing', function () {
	expect( found( 'walnut' ) )->toBe( array() )->and( $GLOBALS['wpdb']->last_error )->toBe( '' );
} );
