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

	wp_update_post( array( 'ID' => $id, 'post_title' => 'Oak cabinet' ) );
	end_request();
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
	expect( found( 'oak' ) )->toBe( array() );
} );

it( 'follows the terms of a post', function ( string $taxonomy, Closure $change, bool $still_found ) {
	$term = wp_insert_term( 'Marquetry', $taxonomy )['term_id'];
	$id   = a_post( 'Cabinet' );
	wp_set_object_terms( $id, array( $term ), $taxonomy );
	end_request();
	expect( found( 'marquetry' ) )->toBe( array( $id ) );

	$change( $id, $term, $taxonomy );
	end_request();
	expect( found( 'marquetry' ) )->toBe( $still_found ? array( $id ) : array() );
} )->with( array( 'category', 'post_tag' ) )->with( array(
	'renamed'              => array( fn ( int $id, int $term, string $taxonomy ) => wp_update_term( $term, $taxonomy, array( 'name' => 'Inlay' ) ), false ),
	'replaced'             => array( fn ( int $id, int $term, string $taxonomy ) => wp_set_object_terms( $id, array(), $taxonomy ), false ),
	'taken off the post'   => array( fn ( int $id, int $term, string $taxonomy ) => wp_remove_object_terms( $id, $term, $taxonomy ), false ),
	'deleted'              => array( fn ( int $id, int $term, string $taxonomy ) => wp_delete_term( $term, $taxonomy ), false ),
	'joined by another'    => array( fn ( int $id, int $term, string $taxonomy ) => wp_add_object_terms( $id, wp_insert_term( 'Veneer', $taxonomy )['term_id'], $taxonomy ), true ),
) );

it( 'follows an indexed custom field', function ( Closure $change, string $search, bool $is_found ) {
	$id = a_post( 'Cabinet' );
	update_post_meta( $id, '_sku', 'KX9041' );
	end_request();
	expect( found( 'kx9041' ) )->toBe( array( $id ) );

	$change( $id );
	end_request();
	expect( found( $search ) )->toBe( $is_found ? array( $id ) : array() );
} )->with( array(
	'changed'                => array( fn ( int $id ) => update_post_meta( $id, '_sku', 'KX9042' ), 'kx9042', true ),
	'changed, old value'     => array( fn ( int $id ) => update_post_meta( $id, '_sku', 'KX9042' ), 'kx9041', false ),
	'deleted'                => array( fn ( int $id ) => delete_post_meta( $id, '_sku' ), 'kx9041', false ),
	'deleted from all posts' => array( fn ( int $id ) => delete_post_meta_by_key( '_sku' ), 'kx9041', false ),
) );

it( 'follows the author of a post', function ( Closure $change, string $search, bool $is_found ) {
	$author = wp_insert_user( array( 'user_login' => 'thessaly', 'user_pass' => 'x', 'display_name' => 'Thessaly' ) );
	$other  = wp_insert_user( array( 'user_login' => 'barnaby', 'user_pass' => 'x', 'display_name' => 'Barnaby' ) );
	$id     = a_post( 'Cabinet', '', array( 'post_author' => $author ) );
	expect( found( 'thessaly' ) )->toBe( array( $id ) );

	$change( $author, $other );
	end_request();
	expect( found( $search ) )->toBe( $is_found ? array( $id ) : array() );
} )->with( array(
	'renamed'                          => array( fn ( int $author, int $other ) => wp_update_user( array( 'ID' => $author, 'display_name' => 'Ondine' ) ), 'ondine', true ),
	'deleted, posts given to another'  => array( fn ( int $author, int $other ) => wp_delete_user( $author, $other ), 'barnaby', true ),
	'deleted, old name'                => array( fn ( int $author, int $other ) => wp_delete_user( $author, $other ), 'thessaly', false ),
) );

it( 'follows a post that gets another type', function () {
	register_post_type( 'hidden_kind', array( 'public' => false ) );
	$id = a_post( 'Walnut cabinet', '', array( 'post_type' => 'hidden_kind' ) );
	expect( found( 'walnut' ) )->toBe( array() );

	set_post_type( $id, 'page' );
	end_request();
	expect( found( 'walnut' ) )->toBe( array( $id ) );
} );

it( 'has nothing to say about an empty site, and breaks nothing', function () {
	expect( found( 'walnut' ) )->toBe( array() )->and( $GLOBALS['wpdb']->last_error )->toBe( '' );
} );
