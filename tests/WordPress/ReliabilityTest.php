<?php

/**
 * Failures, edits at the same moment and other processes: no change to a post is ever lost, and no request breaks.
 */

use IkesFastSiteSearch\Indexing\Infrastructure\TermPage;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

beforeEach( fn () => empty_site() );

/**
 * Makes reading these posts fail, as another plugin's faulty filter would.
 */
function while_unreadable( array $post_ids, Closure $work ): mixed {
	return with_filter(
		'ikes_fast_site_search_fields',
		fn ( array $fields, int $post_id ) => in_array( $post_id, $post_ids, true ) ? throw new RuntimeException( 'A faulty filter' ) : $fields,
		$work
	);
}

it( 'keeps a change that could not be indexed, tells why, and tries it again', function () {
	$id = a_post( 'Walnut cabinet' );

	while_unreadable(
		array( $id ),
		function () use ( $id ) {
			rename_post( $id, 'Oak cabinet' );
			expect( found( 'walnut' ) )->toBe( array( $id ) )->and( index()->failures )->toBe( array( $id => 'A faulty filter' ) );

			hourly_check();
			expect( index()->failures )->toHaveCount( 1 );
		}
	);

	hourly_check();
	expect( index()->failures )->toBe( array() )->and( found( 'oak' ) )->toBe( array( $id ) );
} );

it( 'does not let one post that fails hold up the others', function () {
	$bad  = a_post( 'Walnut cabinet' );
	$good = while_unreadable(
		array( $bad ),
		function () use ( $bad ) {
			wp_update_post( array( 'ID' => $bad, 'post_title' => 'Oak cabinet' ) );

			return a_post( 'Cherry cabinet' );
		}
	);

	expect( found( 'cherry' ) )->toBe( array( $good ) )->and( index()->failures )->toHaveCount( 1 );
} );

it( 'takes no post out of the index because it could not be read', function () {
	$id = a_post( 'Oak cabinet' );
	while_failing( '/SELECT p\.ID, (LENGTH|p\.post_type)/', fn () => rename_post( $id, 'Fir cabinet' ) );

	expect( index()->posts )->toBe( 1 )->and( found( 'oak' ) )->toBe( array( $id ) );

	hourly_check();
	expect( found( 'fir' ) )->toBe( array( $id ) );
} );

/**
 * Many posts that have "oak" somewhere, because words that are in few posts are in no row of the table "postings".
 */
function others_with_oak( string $table ): void {
	for ( $i = 0; $table === 'postings' && $i <= TermPage::FEW; $i++ ) {
		a_post( "Shelf $i", 'A shelf, and some of it is oak.' );
	}
}

it( 'replaces a post completely or not at all', function ( string $table ) {
	others_with_oak( $table );
	$id = a_post( 'Walnut cabinet' );
	while_failing( "/^\s*(INSERT|REPLACE|UPDATE|DELETE)\D+\w*ikes_fast_site_search_\d+_$table/", fn () => rename_post( $id, 'Oak cabinet' ) );

	expect( found( 'walnut' ) )->toBe( array( $id ) )->and( found( 'oak' ) )->not->toContain( $id );

	hourly_check();
	expect( found( 'walnut' ) )->toBe( array() )
		->and( found( 'oak' )[0] )->toBe( $id )
		// Its other words were counted once.
		->and( found( 'cabinett' ) )->toBe( array( $id ) );
} )->with( array( 'postings', 'terms', 'words', 'posts', 'fields', 'kinds' ) );

it( 'replaces a post completely or not at all, also where its rows go past WordPress', function ( string $table ) {
	global $wpdb;
	others_with_oak( $table );
	$id     = a_post( 'Walnut cabinet' );
	$number = json_decode( (string) get_option( 'ikes_fast_site_search_index' ), true )['live']['number'];

	// Nobody listens to the statements here, so the database itself has to refuse them.
	$wpdb->query( "CREATE TRIGGER refuses BEFORE INSERT ON {$wpdb->prefix}ikes_fast_site_search_{$number}_$table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The disk is full'" );

	try {
		rename_post( $id, 'Oak cabinet' );
		expect( index()->failures )->toBe( array( $id => "Ike's Fast Site Search: The disk is full" ) )
			->and( found( 'walnut' ) )->toBe( array( $id ) )
			->and( found( 'oak' ) )->not->toContain( $id );
	} finally {
		$wpdb->query( 'DROP TRIGGER refuses' );
	}

	hourly_check();
	expect( index()->failures )->toBe( array() )
		->and( found( 'walnut' ) )->toBe( array() )
		->and( found( 'oak' )[0] )->toBe( $id )
		->and( found( 'cabinett' ) )->toBe( array( $id ) );
} )->with( array( 'postings', 'terms', 'words', 'posts' ) );

it( 'loses no change while the whole index is out of order', function () {
	$id = a_post( 'Walnut cabinet' );

	// Even setting a change aside fails.
	while_failing( '/^\s*(INSERT|REPLACE|UPDATE|DELETE)(?!.*\(post_id, revision\)).*ikes_fast_site_search_\d/s', fn () => rename_post( $id, 'Oak cabinet' ) );
	expect( index()->waiting )->toBe( 1 );

	background_work();
	expect( index()->waiting )->toBe( 0 )->and( found( 'oak' ) )->toBe( array( $id ) );
} );

it( 'loses no change when the connection is lost', function ( string $moment ) {
	global $wpdb;
	$id        = a_post( 'Oak cabinet' );
	$is_killed = false;
	$kill      = function ( string $sql ) use ( &$kill, &$is_killed, $moment, $wpdb ) {
		if ( preg_match( $moment, $sql ) ) {
			$is_killed = true;
			remove_filter( 'query', $kill );
			another_connection()->query( 'KILL ' . (int) mysqli_thread_id( $wpdb->dbh ) );
			usleep( 100_000 );
		}

		return $sql;
	};

	$wpdb->suppress_errors();
	with_filter( 'query', $kill, fn () => warnings_of( fn () => rename_post( $id, 'Fir cabinet' ) ) );
	$wpdb->suppress_errors( false );
	expect( $is_killed )->toBeTrue();

	// WordPress connects again by itself, and repeats only the last statement.
	hourly_check();
	expect( found( 'fir' ) )->toBe( array( $id ) )->and( found( 'oak' ) )->toBe( array() )->and( index()->posts )->toBe( 1 );
} )->with( array(
	'at the end of the transaction' => '/^COMMIT/',
	'in the middle of it'           => '/^INSERT INTO \S+_posts/',
	'before it'                     => '/^START TRANSACTION/',
) );

it( 'does not break a request because the index is damaged', function () {
	global $wpdb;
	$id = a_post( 'Oak cabinet' );

	foreach ( $wpdb->get_col( "SHOW TABLES LIKE '%ikes\_fast\_site\_search\_%'" ) as $table ) {
		$wpdb->query( "DROP TABLE $table" );
	}

	$warnings = warnings_of( fn () => rename_post( $id, 'Fir cabinet' ) );
	expect( get_the_title( $id ) )->toBe( 'Fir cabinet' )->and( $warnings )->not->toBe( array() );

	// WordPress answers.
	warnings_of( fn () => expect( found( 'fir' ) )->toBe( array( $id ) ) );

	// It mends itself.
	hourly_check();
	expect( index()->is_searchable )->toBeTrue()->and( is_answered( array( 's' => 'fir' ) ) )->toBeTrue()->and( found( 'fir' ) )->toBe( array( $id ) );
} );

it( 'finds everything again after a statement has failed, in the same request and in later ones', function () {
	$ids = array( a_post( 'Oak cabinet' ), a_post( 'Cherry cabinet' ), a_post( 'Oak table' ) );
	while_failing( '/SELECT first, terms/', fn () => found( 'oak cabinet' ) );

	expect( found( 'oak cabinet' ) )->toBe( array( $ids[0], $ids[2], $ids[1] ) );
	new_request();
	expect( found( 'oak cabinet' ) )->toBe( array( $ids[0], $ids[2], $ids[1] ) );
} );

it( 'does not break a request because an index can not be made', function () {
	delete_option( 'ikes_fast_site_search_index' );
	while_failing( '/CREATE TABLE/', fn () => hourly_check() );
	expect( wp_next_scheduled( 'ikes_fast_site_search_work' ) )->not->toBeFalse()->and( index()->is_searchable )->toBeFalse();

	background_work();
	expect( index()->is_searchable )->toBeTrue();
} );

it( 'indexes a post again that changed while it was being indexed', function () {
	$id   = a_post( 'Walnut cabinet' );
	$edit = function ( array $fields ) use ( &$edit, $id ) {
		remove_filter( 'ikes_fast_site_search_fields', $edit );
		// Another request saves the post after its text was read.
		wp_update_post( array( 'ID' => $id, 'post_title' => 'Cherry cabinet' ) );

		return $fields;
	};

	with_filter( 'ikes_fast_site_search_fields', $edit, fn () => rename_post( $id, 'Oak cabinet' ) );
	background_work();
	expect( index()->waiting )->toBe( 0 )->and( found( 'cherry' ) )->toBe( array( $id ) )->and( found( 'oak' ) )->toBe( array() );
} );

it( 'waits while another process is indexing', function () {
	$other = index_lock( new Database( another_connection() ) );
	expect( $other->acquire() )->toBeTrue();

	$start = hrtime( true ) / 1e9;
	$id    = a_post( 'Walnut cabinet' );
	expect( hrtime( true ) / 1e9 - $start )->toBeLessThan( 1 )
		->and( found( 'walnut' ) )->toBe( array() )
		->and( index()->waiting )->toBe( 1 )
		// The other one needs time, so there is no use in trying again at once.
		->and( wp_next_scheduled( 'ikes_fast_site_search_work' ) )->toBeGreaterThan( time() + 20 );

	$other->release();
	background_work();
	expect( found( 'walnut' ) )->toBe( array( $id ) );
} );

it( 'does not wait for ever for a process that died', function () {
	expect( index_lock()->acquire() )->toBeTrue()->and( index_lock()->acquire() )->toBeFalse();

	// Its time is up.
	$GLOBALS['wpdb']->query( "UPDATE {$GLOBALS['wpdb']->options} SET option_value = '1000-x' WHERE option_name = 'ikes_fast_site_search_lock'" );
	$id = a_post( 'Walnut cabinet' );
	expect( found( 'walnut' ) )->toBe( array( $id ) );
} );

it( 'does not write to the index after another process has taken over', function () {
	global $wpdb;
	$id   = a_post( 'Walnut cabinet' );
	$take = function ( array $fields ) use ( $wpdb ) {
		$wpdb->query( "UPDATE $wpdb->options SET option_value = '99999999999-other' WHERE option_name = 'ikes_fast_site_search_lock'" );
		return $fields;
	};

	with_filter( 'ikes_fast_site_search_fields', $take, fn () => warnings_of( fn () => rename_post( $id, 'Oak cabinet' ) ) );
	expect( found( 'oak' ) )->toBe( array() )->and( index()->waiting )->toBe( 1 );

	$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name = 'ikes_fast_site_search_lock'" );
	background_work();
	expect( found( 'oak' ) )->toBe( array( $id ) );
} );

it( 'gives the lock back after a failure', function () {
	$id = a_post( 'Walnut cabinet' );
	while_unreadable( array( $id ), fn () => rename_post( $id, 'Oak cabinet' ) );
	while_failing( '/START TRANSACTION/', fn () => rename_post( $id, 'Fir cabinet' ) );

	expect( index_lock()->acquire() )->toBeTrue();
	index_lock()->release();
	$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name = 'ikes_fast_site_search_lock'" );
} );

it( 'goes on with work that a killed process left', function () {
	// The request that saved the post died before its shutdown, and its event was lost with it.
	$id = wp_insert_post( array( 'post_title' => 'Oak cabinet', 'post_status' => 'publish' ) );
	_set_cron_array( array() );
	expect( index()->waiting )->toBe( 1 );

	hourly_check();
	expect( found( 'oak' ) )->toBe( array( $id ) );
} );

it( 'has an hourly check scheduled, whatever happens to the schedule', function () {
	_set_cron_array( array() );
	new_request();

	foreach ( $GLOBALS['wp_filter']['init']->callbacks as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			if ( $callback['function'] instanceof Closure && str_starts_with( (string) ( new ReflectionFunction( $callback['function'] ) )->getClosureScopeClass()?->getName(), 'IkesFastSiteSearch\\' ) ) {
				$callback['function']();
			}
		}
	}

	expect( wp_next_scheduled( 'ikes_fast_site_search_check' ) )->not->toBeFalse();
} );

it( 'does not collect in memory what WordPress and other plugins remember of each post', function () {
	a_post( 'Oak cabinet' );
	add_option( 'ikes_fast_site_search_test', 'yes' );
	$GLOBALS['wpdb']->queries = array( 'an old statement' );
	// Redis would still have it, but this is about the memory of the process.
	wp_cache_add_non_persistent_groups( 'ikes_fast_site_search_test' );
	wp_cache_set( 'old', 'something', 'ikes_fast_site_search_test' );

	with_filter( 'ikes_fast_site_search_taxonomies', fn () => array( 'category' ), fn () => hourly_check() );

	expect( $GLOBALS['wpdb']->queries )->not->toContain( 'an old statement' )
		->and( wp_cache_get( 'old', 'ikes_fast_site_search_test' ) )->toBeFalse()
		->and( get_option( 'ikes_fast_site_search_test' ) )->toBe( 'yes' );
	delete_option( 'ikes_fast_site_search_test' );
} );

it( 'leaves many changed posts to the background when the visitor would have to wait', function () {
	foreach ( range( 1, 6 ) as $i ) {
		wp_insert_post( array( 'post_title' => "Oak cabinet $i", 'post_status' => 'publish' ) );
	}

	end_request();
	expect( index()->waiting )->toBe( 6 );
	background_work();
	expect( found( 'oak' ) )->toHaveCount( 6 );
} )->skip( fn () => function_exists( 'fastcgi_finish_request' ), 'PHP can let the visitor go first here.' );

it( 'knows how long a statement may be', function () {
	$db   = new Database( $GLOBALS['wpdb'] );
	$most = (int) $db->value( 'SELECT @@max_allowed_packet' );

	expect( $db->accepts( str_repeat( 'x', (int) ( 0.8 * $most ) ) ) )->toBeTrue()
		->and( $db->accepts( str_repeat( 'x', $most ) ) )->toBeFalse();
} );
