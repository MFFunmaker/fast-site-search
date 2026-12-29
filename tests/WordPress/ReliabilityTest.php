<?php

/**
 * Failures, edits at the same moment and other processes: no change to a post is ever lost.
 */

use FastSiteSearch\Core\Infrastructure\Database;
use FastSiteSearch\Core\Infrastructure\Lock;

beforeEach( fn () => empty_site() );

/**
 * Makes reading these posts fail, as another plugin's faulty filter would.
 *
 * @return Closure Ends it.
 */
function failing_posts( int ...$post_ids ): Closure {
	$filter = function ( array $fields, int $post_id ) use ( $post_ids ) {
		if ( in_array( $post_id, $post_ids, true ) ) {
			throw new RuntimeException( 'A faulty filter.' );
		}

		return $fields;
	};

	add_filter( 'fast_site_search_fields', $filter, 10, 2 );

	return fn () => remove_filter( 'fast_site_search_fields', $filter );
}

/**
 * Runs the work that was left for WP-Cron.
 */
function run_cron( string $hook = 'fast_site_search_index' ): void {
	expect( (bool) wp_next_scheduled( $hook ) )->toBeTrue();
	wp_clear_scheduled_hook( $hook );
	do_action( $hook );
}

function rename_post( int $id, string $title ): void {
	wp_update_post( array( 'ID' => $id, 'post_title' => $title ) );
	end_request();
}

it( 'keeps a change that could not be indexed and tries it again', function () {
	$id      = a_post( 'Walnut cabinet' );
	$restore = failing_posts( $id );

	rename_post( $id, 'Oak cabinet' );
	expect( waiting() )->toBe( 1 )->and( found( 'walnut' ) )->toBe( array( $id ) );

	// Still broken after an hour.
	run_cron( 'fast_site_search_retry' );
	expect( waiting() )->toBe( 1 );

	$restore();
	run_cron( 'fast_site_search_retry' );
	expect( waiting() )->toBe( 0 )->and( found( 'oak' ) )->toBe( array( $id ) );
} );

it( 'does not let one post that fails hold up the others', function () {
	$bad     = a_post( 'Walnut cabinet' );
	$restore = failing_posts( $bad );
	wp_update_post( array( 'ID' => $bad, 'post_title' => 'Oak cabinet' ) );
	$good = a_post( 'Cherry cabinet' );
	$next = a_post( 'Maple cabinet' );
	$restore();

	expect( found( 'cherry' ) )->toBe( array( $good ) )
		->and( found( 'maple' ) )->toBe( array( $next ) )
		->and( waiting() )->toBe( 1 );
} );

it( 'becomes ready although a post fails', function () {
	$id      = a_post( 'Walnut cabinet' );
	$restore = failing_posts( $id );
	delete_option( 'fast_site_search_ready' );
	rename_post( $id, 'Oak cabinet' );
	$restore();

	expect( get_option( 'fast_site_search_ready' ) )->toBe( '1' );
} );

it( 'replaces a post completely or not at all', function () {
	global $wpdb;
	$id = a_post( 'Walnut cabinet' );

	// The last table that is written fails, after the old rows were deleted.
	$break = fn ( string $sql ) => str_contains( $sql, 'INSERT INTO ' . $wpdb->prefix . 'fast_site_search_postings' ) ? 'INSERT INTO no_such_table VALUES (1)' : $sql;
	add_filter( 'query', $break );
	$wpdb->suppress_errors();
	rename_post( $id, 'Oak cabinet' );
	$wpdb->suppress_errors( false );
	remove_filter( 'query', $break );

	expect( found( 'walnut' ) )->toBe( array( $id ) )->and( waiting() )->toBe( 1 );
} );

it( 'loses no change while the whole index is out of order', function () {
	global $wpdb;
	$id = a_post( 'Walnut cabinet' );

	// Even setting a change aside fails.
	$break = fn ( string $sql ) => preg_match( '/^\s*(INSERT INTO|UPDATE|DELETE FROM) \S+fast_site_search_(?!changes \(post_id\))/', $sql ) ? 'UPDATE no_such_table SET x = 1' : $sql;
	add_filter( 'query', $break );
	$wpdb->suppress_errors();
	rename_post( $id, 'Oak cabinet' );
	$wpdb->suppress_errors( false );
	remove_filter( 'query', $break );
	expect( waiting() )->toBe( 1 );

	run_cron();
	expect( waiting() )->toBe( 0 )->and( found( 'oak' ) )->toBe( array( $id ) );
} );

it( 'indexes a post again that changed while it was being indexed', function () {
	global $wpdb;
	$id = a_post( 'Walnut cabinet' );

	// Another request saves the post after its text was read and before the change is ticked off.
	$edit = function ( array $fields, int $post_id ) use ( &$edit, $wpdb ) {
		remove_filter( 'fast_site_search_fields', $edit );
		$wpdb->update( $wpdb->posts, array( 'post_title' => 'Cherry cabinet' ), array( 'ID' => $post_id ) );
		$wpdb->query( "UPDATE {$wpdb->prefix}fast_site_search_changes SET revision = revision + 1 WHERE post_id = $post_id" );

		return $fields;
	};

	add_filter( 'fast_site_search_fields', $edit, 10, 2 );
	wp_update_post( array( 'ID' => $id, 'post_title' => 'Oak cabinet' ) );
	end_request();
	expect( waiting() )->toBe( 1 )->and( found( 'oak' ) )->toBe( array( $id ) );

	do_action( 'fast_site_search_index' );
	expect( waiting() )->toBe( 0 )->and( found( 'cherry' ) )->toBe( array( $id ) )->and( found( 'oak' ) )->toBe( array() );
} );

it( 'waits while another process is indexing', function () {
	// A second connection, since a connection never waits for its own lock.
	$other = new Lock( new Database( new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST ) ), DB_NAME . '.' . $GLOBALS['wpdb']->prefix . 'fast_site_search' );
	expect( $other->acquire() )->toBeTrue();

	$id = a_post( 'Walnut cabinet' );
	expect( found( 'walnut' ) )->toBe( array() )
		->and( waiting() )->toBe( 1 )
		->and( (bool) wp_next_scheduled( 'fast_site_search_index' ) )->toBeTrue();

	$other->release();
	run_cron();
	expect( found( 'walnut' ) )->toBe( array( $id ) );
} );

it( 'gives the lock back after a failure', function () {
	$id      = a_post( 'Walnut cabinet' );
	$restore = failing_posts( $id );
	rename_post( $id, 'Oak cabinet' );
	$restore();

	$other = new Lock( new Database( new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST ) ), DB_NAME . '.' . $GLOBALS['wpdb']->prefix . 'fast_site_search' );
	expect( $other->acquire() )->toBeTrue();
	$other->release();
} );

it( 'has the same index whether a post is indexed once or many times', function () {
	global $wpdb;
	$rows = fn () => array(
		$wpdb->get_results( "SELECT * FROM {$wpdb->prefix}fast_site_search_postings ORDER BY term_id, post_id, field_id", ARRAY_A ),
		$wpdb->get_results( "SELECT * FROM {$wpdb->prefix}fast_site_search_fields ORDER BY id", ARRAY_A ),
	);

	$id     = a_post( 'Walnut cabinet', 'A cabinet with two walnut doors.' );
	$before = $rows();

	for ( $i = 0; $i < 3; $i++ ) {
		wp_update_post( array( 'ID' => $id ) );
		end_request();
	}

	expect( $rows() )->toBe( $before );
} );

it( 'finds a word at once that no post had for a while', function () {
	wp_delete_post( a_post( 'Walnut cabinet' ), true );
	end_request();
	do_action( 'fast_site_search_settle' );

	$id = a_post( 'Walnut table' );
	expect( found( 'walnut' ) )->toBe( array( $id ) );
} );
