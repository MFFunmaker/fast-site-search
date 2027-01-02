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

it( 'asks once for the names of all custom fields of a post, and not for each that is saved', function () {
	$id    = a_post( 'Cabinet' );
	$metas = array();

	foreach ( range( 1, 20 ) as $number ) {
		$metas[] = add_post_meta( $id, $number === 20 ? '_sku' : "field_$number", 'KX9041' );
	}

	end_request();
	$asked = 0;
	$count = function ( string $sql ) use ( &$asked ): string {
		$asked += str_contains( $sql, 'SELECT' ) && str_contains( $sql, $GLOBALS['wpdb']->postmeta ) ? 1 : 0;

		return $sql;
	};
	$save  = function () use ( $metas ): void {
		foreach ( array_slice( $metas, 0, 19 ) as $i => $meta ) {
			update_metadata_by_mid( 'post', $meta, 'KX' . wp_rand(), 'field_' . ( $i + 1 ) );
		}
	};
	$with = function ( Closure $work ) use ( $count, &$asked ): int {
		$asked = 0;
		with_filter( 'query', $count, $work );

		return $asked;
	};

	// WordPress itself reads each of them once. This is how WooCommerce saves a product.
	expect( $with( $save ) )->toBe( 20 )
		->and( $with( $save ) )->toBe( 19 )
		->and( index()->waiting )->toBe( 0 );

	// It had the name that is indexed, then it gets it back, and then it is another one that gets it.
	foreach ( array( array( 19, 'old_code', false ), array( 19, '_sku', true ), array( 19, 'old_code', false ), array( 3, '_sku', true ), array( 3, 'field_4', false ) ) as [ $which, $name, $is_found ] ) {
		update_metadata_by_mid( 'post', $metas[ $which ], 'KX9041', $name );
		end_request();
		expect( found( 'kx9041' ) )->toBe( $is_found ? array( $id ) : array() );
	}
} );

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

it( 'follows a category that an import renames while WordPress may forget nothing', function () {
	$term = wp_insert_term( 'Marquetry', 'category' )['term_id'];
	$id   = a_post( 'Cabinet' );
	wp_set_object_terms( $id, array( $term ), 'category' );
	end_request();
	get_term( $term, 'category' );
	$before = wp_suspend_cache_invalidation( true );

	try {
		wp_update_term( $term, 'category', array( 'name' => 'Inlay' ) );
	} finally {
		wp_suspend_cache_invalidation( $before );
	}

	end_request();
	background_work();
	expect( found( 'inlay' ) )->toBe( array( $id ) );
} );

it( 'follows a custom field that code changes by its name in other letters', function () {
	$id = a_post( 'Cabinet' );
	add_post_meta( $id, '_sku', 'KX9041' );
	end_request();

	// For the database it is the same one.
	update_post_meta( $id, '_SKU', 'KX9042' );
	end_request();
	expect( found( 'kx9042' ) )->toBe( get_post_meta( $id, '_sku', true ) === 'KX9042' ? array( $id ) : array() )->and( found( 'kx9041' ) )->toBe( array() );
} )->skip( fn () => ! str_contains( (string) $GLOBALS['wpdb']->get_var( "SELECT collation_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '{$GLOBALS['wpdb']->postmeta}' AND column_name = 'meta_key'" ), '_ci' ), 'Here they are two.' );

it( 'follows a custom field that a block of the post shows', function () {
	register_post_meta( 'post', 'material', array( 'show_in_rest' => true, 'single' => true, 'type' => 'string' ) );
	register_post_meta( 'post', 'weight', array( 'show_in_rest' => true, 'single' => true, 'type' => 'string' ) );

	try {
		$id = a_post( 'Cabinet', '<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"core/post-meta","args":{"key":"material"}}}}} --><p>Material</p><!-- /wp:paragraph -->' );
		update_post_meta( $id, 'material', 'Zebrawood' );
		end_request();
		run_events();
		expect( found( 'zebrawood' ) )->toBe( array( $id ) );

		update_post_meta( $id, 'material', 'Bubinga' );
		end_request();
		run_events();
		expect( found( 'bubinga' ) )->toBe( array( $id ) )->and( found( 'zebrawood' ) )->toBe( array() );

		// Nobody sees this one.
		update_post_meta( $id, 'weight', 'Heavy' );
		expect( index()->waiting )->toBe( 0 );
	} finally {
		unregister_post_meta( 'post', 'material' );
		unregister_post_meta( 'post', 'weight' );
	}
} );

it( 'follows such a custom field also when it goes', function ( Closure $change ) {
	register_post_meta( 'post', 'material', array( 'show_in_rest' => true, 'single' => true, 'type' => 'string' ) );
	// For who may write any HTML, WordPress keeps a block as json_encode() has made it.
	kses_remove_filters();

	try {
		$id   = a_post( 'Cabinet', '<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"core\/post-meta","args":{"key":"material"}}}}} --><p>Material</p><!-- /wp:paragraph -->' );
		$meta = add_post_meta( $id, 'material', 'Zebrawood' );
		// This one has the field too, and shows it nowhere.
		$other = a_post( 'Bench' );
		add_post_meta( $other, 'material', 'Zebrawood' );
		end_request();
		run_events();
		expect( found( 'zebrawood' ) )->toBe( array( $id ) );

		$change( $meta );
		expect( index()->waiting )->toBe( 1 );
		end_request();
		run_events();
		expect( found( 'zebrawood' ) )->toBe( array() );
	} finally {
		kses_init();
		unregister_post_meta( 'post', 'material' );
	}
} )->with( array(
	'from all posts at once'   => array( fn () => delete_post_meta_by_key( 'material' ) ),
	'because it gets a new name' => array( fn ( int $meta ) => update_metadata_by_mid( 'post', $meta, 'Zebrawood', 'old_material' ) ),
) );

it( 'finds very many changes that nobody told WordPress about', function () {
	global $wpdb;
	$wpdb->query( "INSERT INTO $wpdb->posts (post_title, post_content, post_excerpt, to_ping, pinged, post_content_filtered) VALUES " . implode( ', ', array_fill( 0, 5001, "('Bench', '', '', '', '', '')" ) ) );
	$limits = array();
	$look   = function ( string $sql ) use ( &$limits ) {
		// Those that are new or different, and those that are gone.
		if ( preg_match( '/^\s*SELECT (p\.ID|x\.post_id) FROM .*?(?:LIMIT (\d+)\s*)?$/s', $sql, $match ) ) {
			$limits[ $match[1] ][] = (int) ( $match[2] ?? 0 );
		}

		return $sql;
	};

	with_filter( 'query', $look, fn () => check_everything() );
	expect( index()->posts + index()->waiting )->toBe( 5001 )->and( $limits['p.ID'] )->toBe( array( 5000, 5000 ) );

	while ( index()->waiting ) {
		background_work();
	}

	$wpdb->query( "DELETE FROM $wpdb->posts" );
	$limits = array();
	with_filter( 'query', $look, fn () => check_everything() );
	expect( index()->posts + index()->waiting )->toBeLessThan( 5001 )->and( $limits['x.post_id'] )->toBe( array( 5000, 5000 ) );
} );

it( 'ticks off no change that came after the one that it has read', function () {
	global $wpdb;
	$term = wp_insert_term( 'Marquetry', 'category' )['term_id'];
	$id   = a_post( 'Cabinet' );
	wp_set_object_terms( $id, array( $term ), 'category' );
	end_request();
	$changes   = $wpdb->prefix . 'ikes_fast_site_search_' . json_decode( get_option( 'ikes_fast_site_search_index' ) )->live->number . '_changes';
	$revisions = array();

	// A process that is late would remove the change by this number.
	foreach ( array( 'Inlay', 'Veneer', 'Parquetry' ) as $name ) {
		wp_update_term( $term, 'category', array( 'name' => $name ) );
		$revisions[] = (int) $wpdb->get_var( "SELECT revision FROM $changes WHERE post_id = $id" );
		$wpdb->query( "DELETE FROM $changes" );
	}

	expect( array_unique( $revisions ) )->toHaveCount( 3 )->and( max( $revisions ) )->toBeLessThan( time() - YEAR_IN_SECONDS );
} );
