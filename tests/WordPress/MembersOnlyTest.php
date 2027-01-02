<?php

/**
 * Posts that only members may read: the index has their title, their terms and their author, and nothing of their text.
 * What the membership plugins themselves say is tried with the real ones, by tests/plugins/members-only.php.
 */

use IkesFastSiteSearch\Indexing\Infrastructure\MembersOnly;
use IkesFastSiteSearch\Indexing\WordPress\RuleWatcher;
use IkesFastSiteSearch\Indexing\WordPress\Worker;
use IkesFastSiteSearch\Searching\WordPress\WordPressFallback;
use IkesFastSiteSearch\Searching\WordPress\WordPressSearch;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

beforeEach( fn () => empty_site() );

/**
 * Does something on a site where only members may read these posts.
 *
 * @template T
 *
 * @param list<int>    $post_ids
 * @param Closure(): T $work
 *
 * @return T
 */
function while_members_only( array $post_ids, Closure $work ): mixed {
	return with_filter( 'ikes_fast_site_search_members_only', fn ( array $members_only ) => array( ...$members_only, ...$post_ids ), $work );
}

/**
 * What happens in the background after the rules of a membership plugin have changed.
 */
function compare_in_background(): void {
	expect( wp_next_scheduled( 'ikes_fast_site_search_compare', array( 0 ) ) )->not->toBeFalse();
	wp_clear_scheduled_hook( 'ikes_fast_site_search_compare', array( 0 ) );
	new_request();
	do_action( 'ikes_fast_site_search_compare', 0 );
}

/**
 * What happens on each page that somebody opens, whatever it shows.
 */
function open_a_page(): void {
	with_filter( 'doing_it_wrong_trigger_error', '__return_false', fn () => do_action( 'init' ) );
}

/**
 * One that can only schedule work.
 */
function a_worker(): Worker {
	$nothing = fn () => throw new RuntimeException( 'Nothing should be done at once' );

	return new Worker( $nothing, $nothing, $nothing, $nothing, $nothing, $nothing, $nothing );
}

/**
 * @return int How many indexes there are now, with the one that is being made.
 */
function stored_generations(): int {
	return count( array_filter( array( ...array_values( array_intersect_key( json_decode( get_option( 'ikes_fast_site_search_index' ), true ), array( 'live' => 1, 'next' => 1 ) ) ) ) ) );
}

it( 'finds a post for members by its title, its terms and its author, and by nothing else', function () {
	$author = wp_insert_user( array( 'user_login' => 'thessaly', 'user_pass' => 'x', 'display_name' => 'Thessaly' ) );
	$id     = a_post( 'Handbook', 'The door code is zanzibar.', array( 'post_excerpt' => 'All about marzipan.', 'post_author' => $author, 'meta_input' => array( '_sku' => 'KX9041' ) ) );
	wp_set_object_terms( $id, wp_insert_term( 'Lounge', 'category' )['term_id'], 'category' );
	wp_set_post_tags( $id, 'quietly' );
	$add = fn ( array $fields ) => array( 'extra' => 'Something about saffron.', 'content' => $fields['content'] . ' And cardamom.' ) + $fields;

	while_members_only(
		array( $id ),
		fn () => with_filter(
			'ikes_fast_site_search_fields',
			$add,
			fn () => with_filter(
				'ikes_fast_site_search_batch_fields',
				fn ( array $fields ) => array_map( fn ( array $of_post ) => array( 'shop' => 'With turmeric.' ) + $of_post, $fields ),
				function () use ( $id ) {
					do_action( 'ikes_fast_site_search_reindex', $id );
					end_request();
				}
			)
		)
	);

	foreach ( array( 'handbook', 'lounge', 'quietly', 'thessaly', 'lounge handbook' ) as $words ) {
		expect( found( $words ) )->toBe( array( $id ), $words );
	}

	foreach ( array( 'zanzibar', 'marzipan', 'kx9041', 'saffron', 'cardamom', 'turmeric' ) as $words ) {
		expect( found( $words ) )->toBe( array(), $words );
	}
} );

it( 'has nothing left of the text of a post that is protected later', function () {
	$id    = a_post( 'Handbook', 'The door code is zanzibar.' );
	$other = a_post( 'Cookbook', 'Pepper from the island.' );
	expect( found( 'zanzibar' ) )->toBe( array( $id ) )->and( found( 'zanzibra' ) )->toBe( array( $id ) )->and( tables_with_word( 'zanzibar' ) )->not->toBe( array() );

	while_members_only(
		array( $id ),
		function () use ( $id ) {
			do_action( 'ikes_fast_site_search_reindex', $id );
			end_request();
		}
	);

	expect( found( 'zanzibar' ) )->toBe( array() )
		->and( found( 'zanzibra' ) )->toBe( array() )
		->and( found( 'handbook' ) )->toBe( array( $id ) )
		->and( found( 'pepper' ) )->toBe( array( $other ) )
		->and( tables_with_word( 'zanzibar' ) )->toBe( array() )
		->and( index()->posts )->toBe( 2 );

	// And opened again.
	do_action( 'ikes_fast_site_search_reindex', $id );
	end_request();
	expect( found( 'zanzibar' ) )->toBe( array( $id ) );
} );

it( 'never reads a text for members into a new index', function () {
	$id = a_post( 'Handbook', 'The door code is zanzibar.' );

	while_members_only(
		array( $id ),
		function () {
			with_filter( 'ikes_fast_site_search_taxonomies', fn () => array( 'category' ), fn () => hourly_check() );
			expect( found( 'zanzibar' ) )->toBe( array() )->and( tables_with_word( 'zanzibar' ) )->toBe( array() );
		}
	);
} );

it( 'asks for a visitor who is not logged in, whoever saves the post', function () {
	$admin = get_user_by( 'login', 'admin' )->ID;
	$asked = array();
	$seen  = 0;
	$ask   = function ( array $members_only, array $post_ids ) use ( &$asked ) {
		$asked[] = get_current_user_id();

		return is_user_logged_in() ? $members_only : $post_ids;
	};
	$look  = function ( array $fields ) use ( &$seen ) {
		$seen = get_current_user_id();

		return $fields;
	};

	wp_set_current_user( $admin );
	$id = with_filter(
		'ikes_fast_site_search_members_only',
		$ask,
		function () use ( $look, &$asked ) {
			$id = with_filter( 'ikes_fast_site_search_fields', $look, fn () => a_post( 'Handbook', 'The door code is zanzibar.' ) );
			// A plugin may only know in the next request whom the post is for.
			expect( $asked )->toBe( array() )->and( found( 'zanzibar' ) )->toBe( array() )->and( found( 'handbook' ) )->toBe( array( $id ) );
			background_work();

			return $id;
		}
	);

	expect( array_unique( $asked ) )->toBe( array( 0 ) )
		->and( get_current_user_id() )->toBe( $admin )
		->and( $seen )->toBe( $admin )
		->and( found( 'zanzibar' ) )->toBe( array() )
		->and( found( 'handbook' ) )->toBe( array( $id ) );

	wp_set_current_user( 0 );
} );

it( 'asks the same, whatever page is being shown', function () {
	global $wp_query, $wp_the_query, $post;
	$id  = a_post( 'Handbook', 'The door code is zanzibar.' );
	$was = array( $wp_query, $wp_the_query, $post );
	// Paid Memberships Pro takes the author for the post when the page is about an author who has the same number.
	$ask = fn ( array $members_only, array $post_ids ) => is_singular() || get_queried_object() || get_post() ? $members_only : $post_ids;

	try {
		$wp_the_query = new WP_Query( array( 'p' => $id ) );
		$wp_query     = $wp_the_query;
		$post         = get_post( $id );

		with_filter(
			'ikes_fast_site_search_members_only',
			$ask,
			function () use ( $id ) {
				do_action( 'ikes_fast_site_search_reindex', $id );
				end_request();
			}
		);

		expect( found( 'zanzibar' ) )->toBe( array() )
			->and( is_singular() )->toBeTrue()
			->and( is_main_query() )->toBeTrue()
			->and( get_the_ID() )->toBe( $id );
	} finally {
		[ $wp_query, $wp_the_query, $post ] = $was;
	}
} );

it( 'does no work on the index while WordPress leaves out a plugin that fails', function () {
	$id = a_post( 'Handbook', 'The door code is zanzibar.' );
	while_members_only( array( $id ), fn () => hourly_check() );
	$is_active = new ReflectionProperty( wp_recovery_mode(), 'is_active' );
	$is_active->setValue( wp_recovery_mode(), true );

	try {
		// The plugin that keeps the post for members may be the one that is missing.
		wp_update_post( array( 'ID' => $id, 'post_title' => 'Handbook of doors' ) );
		end_request();
		do_action( 'ikes_fast_site_search_check' );
	} finally {
		$is_active->setValue( wp_recovery_mode(), false );
	}

	expect( found( 'zanzibar' ) )->toBe( array() )->and( index()->waiting )->toBe( 1 );

	while_members_only( array( $id ), fn () => background_work() );
	expect( found( 'zanzibar' ) )->toBe( array() )->and( found( 'doors' ) )->toBe( array( $id ) );
} );

it( 'finds out by itself, within an hour, when others may read a post than before', function () {
	$id    = a_post( 'Handbook', 'The door code is zanzibar.' );
	$other = a_post( 'Cookbook', 'Pepper from Zanzibar.' );

	// A site that protects posts by a rule of its own, and says nothing when that changes.
	$rule = array( $id );
	$ask  = function ( array $members_only ) use ( &$rule ) {
		return array( ...$members_only, ...$rule );
	};

	with_filter(
		'ikes_fast_site_search_members_only',
		$ask,
		function () use ( $id, $other, &$rule ) {
			hourly_check();
			expect( found( 'zanzibar' ) )->toBe( array( $other ) );

			$rule = array( $other );
			hourly_check();
			expect( found( 'zanzibar' ) )->toBe( array( $id ) );

			$rule = array( $id, $other );
			hourly_check();
			expect( found( 'zanzibar' ) )->toBe( array() );

			$rule = array();
			hourly_check();
			expect( found( 'zanzibar' ) )->toBe( array( $other, $id ) );
		}
	);
} );

it( 'reads only those posts again', function () {
	$ids  = array( a_post( 'Handbook', 'The door code is zanzibar.' ), a_post( 'Cookbook' ), a_post( 'Songbook' ) );
	$read = array();
	$note = function ( array $post_ids ) use ( &$read ) {
		array_push( $read, ...$post_ids );

		return $post_ids;
	};

	while_members_only( array( $ids[0] ), fn () => with_filter( 'ikes_fast_site_search_post_ids', $note, fn () => array( hourly_check(), hourly_check() ) ) );
	expect( $read )->toBe( array( $ids[0] ) );
} );

it( 'follows soon when a plugin that protects posts is turned on or off', function () {
	$id = a_post( 'Handbook', 'The door code is zanzibar.' );

	while_members_only(
		array( $id ),
		function () use ( $id ) {
			do_action( 'activated_plugin', 'members/members.php', false );
			compare_in_background();
			expect( found( 'zanzibar' ) )->toBe( array() )->and( found( 'handbook' ) )->toBe( array( $id ) );
		}
	);

	// Nothing protects posts any more, and nothing asks for the filter.
	new_request();
	do_action( 'deactivated_plugin', 'members/members.php', false );
	compare_in_background();
	expect( found( 'zanzibar' ) )->toBe( array( $id ) );
} );

it( 'follows soon when a rule changes, or what it is about', function ( string $change, bool $is_rule ) {
	$id         = a_post( 'Handbook' );
	$parent     = a_post( 'Books' );
	$parent_cat = wp_insert_term( 'Restricted Parent', 'category' )['term_id'];
	update_option( 'no_rule', 1 );
	add_post_meta( $id, 'a_rule', 'gold' );
	add_term_meta( 1, 'a_rule', 'gold' );
	new_request();
	_set_cron_array( array() );

	( new RuleWatcher( array( 'a_rule', 'table_of_rules' ), a_worker() ) )->boot();
	get_option( 'a_rule' );
	get_post_meta( $id, 'a_rule', true );
	$GLOBALS['wpdb']->query( "SELECT 'a_rule'" );

	match ( $change ) {
		'nothing'                  => null,
		'another option'           => update_option( 'no_rule', 2 ),
		'another field is deleted' => array( add_post_meta( $id, 'no_rule', 1 ), delete_post_meta( $id, 'no_rule' ) ),
		'an option'                => update_option( 'a_rule', 'gold' ),
		'a field'                  => update_post_meta( $id, 'a_rule', 'silver' ),
		'a field is deleted'       => delete_post_meta( $id, 'a_rule' ),
		'of a term'                => delete_term_meta( 1, 'a_rule' ),
		'a table'                  => $GLOBALS['wpdb']->query( "\n\tdelete FROM {$GLOBALS['wpdb']->options} WHERE option_name = 'table_of_rules'" ),
		'a post is saved'          => wp_update_post( array( 'ID' => $id, 'post_title' => 'Handbook of doors' ) ),
		'a page is put below one'  => wp_update_post( array( 'ID' => $id, 'post_parent' => $parent ) ),
		'a category description'   => wp_update_term( 1, 'category', array( 'description' => 'Unrelated description edit.' ) ),
		'a category is moved'      => wp_update_term( 1, 'category', array( 'parent' => $parent_cat ) ),
	};

	expect( wp_next_scheduled( 'ikes_fast_site_search_compare', array( 0 ) ) )->toBeFalse();
	end_request();
	expect( (bool) wp_next_scheduled( 'ikes_fast_site_search_compare', array( 0 ) ) )->toBe( $is_rule );

	delete_option( 'a_rule' );
	delete_option( 'no_rule' );
	delete_term_meta( 1, 'a_rule' );
} )->with( array(
	array( 'nothing', false ),
	array( 'another option', false ),
	array( 'another field is deleted', false ),
	array( 'an option', true ),
	array( 'a field', true ),
	array( 'a field is deleted', true ),
	array( 'of a term', true ),
	array( 'a table', true ),
	array( 'a post is saved', false ),
	array( 'a page is put below one', true ),
	array( 'a category description', false ),
	array( 'a category is moved', true ),
) );

it( 'follows soon also when WordPress loses the event for that', function () {
	$id = a_post( 'Handbook', 'The door code is zanzibar.' );

	while_members_only(
		array( $id ),
		function () {
			do_action( 'activated_plugin', 'members/members.php', false );
			// A slow event of another plugin writes the list as it was before.
			wp_clear_scheduled_hook( 'ikes_fast_site_search_compare', array( 0 ) );
			new_request();
			open_a_page();
			// It could also be running at this moment.
			expect( wp_next_scheduled( 'ikes_fast_site_search_compare', array( 0 ) ) )->toBeFalse();

			$change = get_option( Worker::UNCOMPARED_OPTION );
			update_option( Worker::UNCOMPARED_OPTION, str_replace( (string) (int) $change, (string) ( time() - 61 ), $change ) );
			open_a_page();
			compare_in_background();
			expect( found( 'zanzibar' ) )->toBe( array() );

			open_a_page();
			expect( wp_next_scheduled( 'ikes_fast_site_search_compare', array( 0 ) ) )->toBeFalse()
				->and( get_option( Worker::UNCOMPARED_OPTION ) )->toBeFalse();
		}
	);
} );

it( 'compares all posts also when the rule changed while the clock of the server was ahead', function () {
	$id = a_post( 'Handbook', 'The door code is zanzibar.' );

	while_members_only(
		array( $id ),
		function () {
			do_action( 'activated_plugin', 'members/members.php', false );
			// The clock is right again.
			$change = get_option( Worker::UNCOMPARED_OPTION );
			$ahead  = time() + 30 * DAY_IN_SECONDS;
			update_option( Worker::UNCOMPARED_OPTION, str_replace( (string) (int) $change, (string) $ahead, $change ) );
			wp_clear_scheduled_hook( 'ikes_fast_site_search_compare', array( 0 ) );
			wp_schedule_single_event( $ahead, 'ikes_fast_site_search_compare', array( 0 ) );
			new_request();
			open_a_page();

			// The one that is a month away would look like it in a month.
			expect( wp_next_scheduled( 'ikes_fast_site_search_compare', array( 0 ) ) )->toBeLessThan( time() + 10 )
				->and( array_column( _get_cron_array(), 'ikes_fast_site_search_compare' ) )->toHaveCount( 1 );
			compare_in_background();
			expect( found( 'zanzibar' ) )->toBe( array() );
		}
	);
} );

it( 'compares all posts once more when a rule changes meanwhile', function () {
	a_post( 'Handbook', 'The door code is zanzibar.' );
	do_action( 'activated_plugin', 'members/members.php', false );
	$first = get_option( Worker::UNCOMPARED_OPTION );
	$look  = function ( array $members_only ) {
		do_action( 'activated_plugin', 'groups/groups.php', false );

		return $members_only;
	};

	with_filter( 'ikes_fast_site_search_members_only', $look, fn () => compare_in_background() );
	expect( get_option( Worker::UNCOMPARED_OPTION ) )->not->toBeFalse()->not->toBe( $first );

	compare_in_background();
	expect( get_option( Worker::UNCOMPARED_OPTION ) )->toBeFalse();
} );

it( 'waits with the comparison until no other process is at work', function () {
	$id   = a_post( 'Handbook', 'The door code is zanzibar.' );
	$lock = index_lock( new Database( another_connection() ) );
	expect( $lock->acquire() )->toBeTrue();

	while_members_only(
		array( $id ),
		function () use ( $lock ) {
			do_action( 'ikes_fast_site_search_compare', 0 );
			expect( found( 'zanzibar' ) )->toHaveCount( 1 )->and( wp_next_scheduled( 'ikes_fast_site_search_compare', array( 0 ) ) )->toBeGreaterThan( time() + 20 );

			$lock->release();
			compare_in_background();
			expect( found( 'zanzibar' ) )->toBe( array() );
		}
	);
} );

it( 'goes on later with a comparison that takes too long', function () {
	global $wpdb;
	$row = "( 1, 'publish', 'post', '2020-01-01', '2020-01-01', '2020-01-01', '2020-01-01', 'Handbook', 'The door code is zanzibar.', '', '', '', '' )";
	$wpdb->query( "INSERT INTO $wpdb->posts ( post_author, post_status, post_type, post_date, post_date_gmt, post_modified, post_modified_gmt, post_title, post_content, post_excerpt, to_ping, pinged, post_content_filtered ) VALUES " . implode( ',', array_fill( 0, 501, $row ) ) );
	check_everything();
	$last = (int) $wpdb->get_var( "SELECT MAX( ID ) FROM $wpdb->posts" );
	$slow = function ( array $members_only, array $post_ids ) {
		static $is_asked = false;

		// Half the time that this process has, which is as long as it works.
		$is_asked || usleep( 500_000 );
		$is_asked = true;

		return $post_ids;
	};

	do_action( 'activated_plugin', 'members/members.php', false );
	$change = get_option( Worker::UNCOMPARED_OPTION );
	set_time_limit( 1 );

	try {
		with_filter( 'ikes_fast_site_search_members_only', $slow, fn () => do_action( 'ikes_fast_site_search_compare', 0 ) );
	} finally {
		set_time_limit( 0 );
	}

	expect( wp_next_scheduled( 'ikes_fast_site_search_compare', array( $last - 1, $change ) ) )->not->toBeFalse()
		->and( index()->waiting )->toBeGreaterThan( 0 )
		->and( get_option( Worker::UNCOMPARED_OPTION ) )->toBe( $change );

	// The rest is one post. What was found before is still known.
	with_filter( 'ikes_fast_site_search_members_only', fn ( array $members_only, array $post_ids ) => $post_ids, fn () => do_action( 'ikes_fast_site_search_compare', $last - 1, $change ) );
	expect( found( 'zanzibar' ) )->toBe( array() )->and( index()->waiting )->toBe( 0 )
		->and( get_option( Worker::UNCOMPARED_OPTION ) )->toBeFalse();
} );

it( 'follows in every index, also in one that is being made', function () {
	$ids = array( a_post( 'Handbook', 'The door code is zanzibar.' ), a_post( 'Cookbook' ) );

	// The new index has read all posts, and waits because too many of them failed.
	$fail = fn ( array $fields, int $post_id ) => $post_id === $ids[1] ? throw new RuntimeException( 'A faulty plugin' ) : $fields;
	with_filter( 'ikes_fast_site_search_taxonomies', fn () => array( 'category' ), fn () => with_filter( 'ikes_fast_site_search_fields', $fail, fn () => hourly_check() ) );
	expect( stored_generations() )->toBe( 2 )->and( tables_with_word( 'zanzibar' ) )->toHaveCount( 2 * count( array( 'terms', 'words', 'posts' ) ) );

	while_members_only(
		array( $ids[0] ),
		function () {
			with_filter( 'ikes_fast_site_search_taxonomies', fn () => array( 'category' ), fn () => do_action( 'ikes_fast_site_search_compare', 0 ) );
			expect( tables_with_word( 'zanzibar' ) )->toBe( array() );
		}
	);
} );

it( 'does not mind nonsense from the filter', function ( mixed $nonsense ) {
	$id = a_post( 'Handbook', 'The door code is zanzibar.' );

	with_filter(
		'ikes_fast_site_search_members_only',
		fn () => $nonsense,
		function () use ( $id ) {
			hourly_check();
			do_action( 'ikes_fast_site_search_reindex', $id );
			end_request();
			expect( found( 'handbook' ) )->toBe( array( $id ) )->and( found( 'zanzibar' ) )->toBe( array( $id ) )->and( index()->failures )->toBe( array() );
		}
	);
} )->with( array(
	'nothing'            => array( null ),
	'a word'             => array( 'members' ),
	'no'                 => array( false ),
	'posts of elsewhere' => array( array( 999999, -5, 0 ) ),
	'no numbers'         => array( array( 'handbook', array( 5 ), null, 1.5, new stdClass() ) ),
) );

it( 'keeps the text back when nobody can say who may read a post', function () {
	$bad  = a_post( 'Handbook', 'The door code is zanzibar.' );
	$good = a_post( 'Cookbook', 'Pepper from Zanzibar.' );
	$fail = fn ( array $members_only, array $post_ids ) => in_array( $bad, $post_ids, true ) ? throw new RuntimeException( 'A faulty plugin' ) : $members_only;

	$warnings = with_filter( 'ikes_fast_site_search_members_only', $fail, fn () => warnings_of( fn () => hourly_check() ) );

	expect( found( 'zanzibar' ) )->toBe( array( $good ) )
		->and( found( 'handbook' ) )->toBe( array( $bad ) )
		->and( index()->failures )->toBe( array() )
		->and( implode( ' ', $warnings ) )->toContain( 'A faulty plugin' );
} );

it( 'takes the text out also while another plugin fails at the post', function ( string $hook, bool $is_found ) {
	$id    = a_post( 'Handbook', 'The door code is zanzibar.' );
	$other = a_post( 'Cookbook', 'Pepper from Zanzibar.' );
	wp_set_object_terms( $id, wp_insert_term( 'Lounge', 'category' )['term_id'], 'category' );
	end_request();
	$fail = fn () => throw new RuntimeException( 'A faulty plugin' );

	$warnings = while_members_only( array( $id ), fn () => with_filter( $hook, $fail, fn () => warnings_of( fn () => check_everything() ) ) );

	expect( found( 'zanzibar' ) )->toBe( array( $other ) )
		->and( found( 'handbook lounge' ) )->toBe( $is_found ? array( $id ) : array() )
		->and( found( '"code is zanzibar"' ) )->toBe( array() )
		->and( implode( ' ', $warnings ) )->toContain( 'A faulty plugin' );
} )->with( array(
	// Here nobody can say whether it may be found at all.
	array( 'ikes_fast_site_search_post_ids', false ),
	array( 'ikes_fast_site_search_batch_fields', true ),
	array( 'ikes_fast_site_search_fields', true ),
) );

it( 'gives nothing away either of a post that another plugin keeps out of the index', function () {
	$id = a_post( 'Handbook of doors', 'The code is zanzibar.' );

	with_filter(
		'ikes_fast_site_search_post_ids',
		fn ( array $ids ) => array_diff( $ids, array( $id ) ),
		function () use ( $id ) {
			$look = function () {
				hourly_check();

				// The last two are answered by WordPress.
				foreach ( array( 'handbook', '"of doors"', '"code is zanzibar"' ) as $search ) {
					expect( found( $search ) )->toBe( array() );
				}
			};

			check_everything();
			while_members_only( array( $id ), $look );
			$look();
		}
	);
} );

it( 'gives nothing away either when WordPress has to answer', function () {
	$handbook = a_post( 'Handbook of doors', 'The code is zanzibar.', array( 'post_excerpt' => 'All about marzipan.' ) );
	$cookbook = a_post( 'Cookbook of doors', 'Pepper from Zanzibar and more marzipan.' );
	while_members_only( array( $handbook ), fn () => hourly_check() );

	$signs    = str_repeat( '%', 1500 );
	$expected = array(
		// Words next to each other, in the content, in the excerpt and in the title.
		'"code is zanzibar"'            => array(),
		'"about marzipan"'              => array(),
		'"from zanzibar"'               => array( $cookbook ),
		'"handbook of"'                 => array( $handbook ),
		'"of doors" zanzibar'           => array( $cookbook ),
		// Whoever sees that a post is missing knows what is in it.
		'doors -zanzibar'               => array( $handbook ),
		'doors -handbook'               => array( $cookbook ),
		// Not SQL, but words.
		'"posts.post_content LIKE is"'  => array(),
		// In SQL, WordPress writes each percent sign as 66 characters.
		"\"nobody wrote\" -$signs"      => array(),
		"handbook -$signs"              => array( $handbook ),
	);

	foreach ( $expected as $words => $posts ) {
		expect( is_answered( array( 's' => $words ) ) )->toBeFalse( $words )->and( found( $words ) )->toBe( $posts, $words );
	}

	expect( found( 'The code is zanzibar.', array( 'exact' => true, 'sentence' => true ) ) )->toBe( array() )
		->and( by_wordpress( fn () => found( 'zanzibar' ) ) )->toBe( array( $cookbook ) );

	// Who works on the site sees everything there.
	wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
	set_current_screen( 'edit.php' );

	try {
		expect( found( '"code is zanzibar"' ) )->toBe( array( $handbook ) );
	} finally {
		unset( $GLOBALS['current_screen'] );
	}
} );

it( 'gives nothing away either at an address of the admin, which anybody can call', function ( Closure $user ) {
	$handbook = a_post( 'Handbook of doors', 'The code is zanzibar.' );
	while_members_only( array( $handbook ), fn () => hourly_check() );
	wp_set_current_user( $user() );
	set_current_screen( 'edit.php' );

	try {
		expect( found( 'zanzibar' ) )->toBe( array() )
			->and( found( '"code is zanzibar"' ) )->toBe( array() )
			->and( found( 'doors -zanzibar' ) )->toBe( array( $handbook ) );
	} finally {
		unset( $GLOBALS['current_screen'] );
	}
} )->with( array(
	'a visitor' => array( fn () => 0 ),
	'a member'  => array( fn () => wp_insert_user( array( 'user_login' => 'member', 'user_pass' => 'x', 'role' => 'subscriber' ) ) ),
) );

it( 'gives nothing away either of what only WordPress looks at', function () {
	// The index leaves out what no page shows. So it has the same words of this post before and after.
	$id = a_post( 'Handbook', '<!-- The code is zanzibar. -->' );
	expect( found( '"code is zanzibar"' ) )->toBe( array( $id ) );

	while_members_only( array( $id ), fn () => hourly_check() );
	expect( found( '"code is zanzibar"' ) )->toBe( array() )->and( found( 'handbook' ) )->toBe( array( $id ) );
} );

it( 'gives nothing away either by the order', function () {
	// WordPress puts a post first that has the whole search in its text. With seven words it does so also when all are in the title.
	$title    = 'New salary report year 2027 office Lisbon staff';
	$hidden   = a_post( $title, 'Lisbon office staff report a new salary in the year 2027.' );
	$open     = a_post( $title, 'For everybody.', array( 'post_date' => '2021-01-01 00:00:00' ) );
	$sentence = fn () => found( 'Lisbon office staff report a new salary in the year 2027', array( 'post_type' => array( 'post', 'attachment' ) ) );
	expect( $sentence() )->toBe( array( $hidden, $open ) );

	while_members_only( array( $hidden ), fn () => hourly_check() );
	expect( $sentence() )->toBe( array( $open, $hidden ) );
} );

it( 'gives nothing away either when there are too many such posts for one statement', function () {
	global $wpdb;
	$handbook = a_post( 'Handbook of doors', 'The code is zanzibar.' );
	$cookbook = a_post( 'Cookbook of doors', 'Pepper from Zanzibar.' );
	while_members_only( array( $handbook ), fn () => hourly_check() );
	$table = $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}ikes\\_fast\\_site\\_search\\_%\\_posts'" );
	$rows  = array_map( fn ( int $id ) => "( $id, 1, '2020-01-01', '', '', 1 )", range( 1_000_000_001, 1_000_025_000 ) );
	$wpdb->query( "INSERT INTO $table ( post_id, kind_id, modified, fingerprint, entry, hidden ) VALUES " . implode( ',', $rows ) );

	try {
		with_filter(
			'query',
			fn ( string $sql ) => $sql === 'SELECT @@max_allowed_packet' ? 'SELECT 500000' : $sql,
			function () use ( $handbook, $cookbook ) {
				// Then WordPress only gets to see the titles of all posts.
				expect( found( '"code is zanzibar"' ) )->toBe( array() )->and( found( '"from zanzibar"' ) )->toBe( array() )
					->and( found( '"of doors"' ) )->toEqualCanonicalizing( array( $handbook, $cookbook ) );
			}
		);
	} finally {
		$wpdb->query( "DELETE FROM $table WHERE post_id > 1000000000" );
	}
} );

it( 'rather finds nothing than leave out a condition', function () {
	$steps = ini_set( 'pcre.backtrack_limit', '0' );

	try {
		// Now PHP gives up on every pattern, as it does on a statement that is too much for it.
		$limited = ( new WordPressSearch( " AND wp_posts.post_title LIKE '%oak%'" ) )->on_titles( array( 'where' => " AND wp_posts.post_status = 'publish'" ), 'wp_posts.ID = 7' );
		expect( $limited['where'] )->toContain( '( 1 = 1  AND 1 = 0 )' );
	} finally {
		ini_set( 'pcre.backtrack_limit', $steps );
	}
} );

it( 'gives nothing away either when the index fails or another plugin has changed the search', function ( Closure $during ) {
	// A plugin for Markdown keeps what was written in the last of these.
	$handbook = a_post( 'Handbook', 'The code is zanzibar.', array( 'post_content_filtered' => 'The code is zanzibar.' ) );
	$cookbook = a_post( 'Cookbook', 'Pepper from Zanzibar.' );
	$column   = a_post( 'What post_content is', 'A column.' );
	while_members_only( array( $handbook ), fn () => hourly_check() );

	$during(
		function () use ( $handbook, $cookbook, $column ) {
			expect( found( 'zanzibar' ) )->toBe( array( $cookbook ) )->and( found( 'handbook' ) )->toBe( array( $handbook ) )
				->and( found( "handbook -o'clock -zanzibar" ) )->toBe( found( "handbook -o'clock -marzipan" ) )
				->and( found( 'zanzibar -' . str_repeat( '%', 1500 ) ) )->not->toContain( $handbook )
				->and( found( 'post_content' ) )->toBe( array( $column ) );
		}
	);
} )->with( array(
	'a table is damaged'             => array( fn ( Closure $search ) => while_failing( '/ikes_fast_site_search_\d+_terms/', $search ) ),
	'a filter fails'                 => array( fn ( Closure $search ) => warnings_of( fn () => with_filter( 'ikes_fast_site_search_weights', fn () => throw new RuntimeException( 'A faulty plugin' ), $search ) ) ),
	'it is looked for in more'       => array( fn ( Closure $search ) => with_filter( 'posts_search', fn ( string $sql ) => (string) preg_replace( "/\(\S+\.post_title LIKE ('[^']+')\)/", '$0 OR (post_content_filtered LIKE $1)', $sql ), $search ) ),
	'it is written in another way'   => array( fn ( Closure $search ) => with_filter( 'posts_search', fn ( string $sql ) => str_replace( "{$GLOBALS['wpdb']->posts}.", '', (string) preg_replace( "/'((?:[^'\\\\]++|\\\\.)*+)'/", '"$1"', $sql ) ), $search ) ),
	'and there is another OR'        => array( fn ( Closure $search ) => with_filter( 'posts_where', fn ( string $sql ) => preg_replace( "/\(\S+\.post_title LIKE ('[^']+')\)/", '$0 OR (post_content_filtered LIKE $1)', $sql ) . ' OR 1 = 0', $search ) ),
	'it is looked for elsewhere too' => array( fn ( Closure $search ) => with_filter( 'posts_where', fn ( string $sql, WP_Query $query ) => "$sql OR post_content LIKE '%" . esc_sql( $query->get( 's' ) ) . "%'", $search ) ),
	'it is looked for differently'   => array( fn ( Closure $search ) => with_filter( 'posts_search', fn ( string $sql, WP_Query $query ) => " AND CONCAT( post_title, post_content ) LIKE '%" . esc_sql( $query->get( 's' ) ) . "%'", $search ) ),
	'a full text index has it'       => array(
		function ( Closure $search ) {
			global $wpdb;
			$wpdb->query( "ALTER TABLE $wpdb->posts ADD FULLTEXT texts ( post_title, post_content )" );

			try {
				with_filter( 'posts_search', fn ( string $sql, WP_Query $query ) => " AND MATCH ( post_title, $wpdb->posts.post_content ) AGAINST ( '" . esc_sql( rtrim( $query->get( 's' ), ' -%' ) ) . "' IN BOOLEAN MODE )", $search );
			} finally {
				$wpdb->query( "ALTER TABLE $wpdb->posts DROP INDEX texts" );
			}
		},
	),
) );

it( 'gives nothing away in the feed of a search\'s comments', function () {
	$handbook = a_post( 'Handbook', 'The code is zanzibar.' );
	$cookbook = a_post( 'Cookbook', 'Pepper from Zanzibar.' );

	foreach ( array( $handbook, $cookbook ) as $id ) {
		wp_insert_comment( array( 'comment_post_ID' => $id, 'comment_content' => 'Thank you', 'comment_approved' => 1 ) );
	}

	while_members_only( array( $handbook ), fn () => hourly_check() );
	$commented = fn ( string $words, array $more = array() ) => array_map( fn ( WP_Comment $comment ) => (int) $comment->comment_post_ID, ( new WP_Query( $more + array( 's' => $words, 'feed' => 'rss2', 'withcomments' => 1 ) ) )->comments ?? array() );

	expect( $commented( 'zanzibar' ) )->toBe( array( $cookbook ) )
		->and( $commented( 'handbook' ) )->toBe( array( $handbook ) )
		->and( $commented( 'cookbook -zanzibar' ) )->toBe( array() )
		->and( $commented( 'handbook', array( 'p' => $handbook ) ) )->toBe( array( $handbook ) )
		->and( $commented( 'zanzibar', array( 'p' => $handbook ) ) )->toBe( array() )
		->and( with_filter( 'posts_search', fn ( string $sql ) => str_replace( ' OR ', '  OR ', $sql ) . ' OR 1 = 0', fn () => $commented( 'zanzibar' ) ) )->toBe( array( $cookbook ) )
		->and( $GLOBALS['wpdb']->last_error )->toBe( '' );
} );

it( 'leaves WordPress\'s own answers alone on a site without such posts', function () {
	a_post( 'Handbook', 'The code is zanzibar.' );
	$request = fn () => ( new WP_Query( array( 's' => '"code is"', 'fields' => 'ids' ) ) )->request;
	$with    = $request();
	take_plugin_away();

	expect( $GLOBALS['wpdb']->remove_placeholder_escape( $with ) )->toBe( $GLOBALS['wpdb']->remove_placeholder_escape( $request() ) );
} );

it( 'costs a site without such posts next to nothing', function () {
	$id       = a_post( 'Handbook', 'The door code is zanzibar.' );
	$switches = 0;
	$count    = function () use ( &$switches ) {
		++$switches;
	};
	$admin    = get_user_by( 'login', 'admin' )->ID;
	wp_set_current_user( $admin );

	$statements = with_filter(
		'set_current_user',
		$count,
		fn () => own_statements( fn () => hourly_check() )
	);

	wp_set_current_user( 0 );

	expect( $switches )->toBe( 0 )
		->and( array_filter( $statements, fn ( string $sql ) => str_contains( $sql, 'members_only' ) ) )->toHaveCount( 1 )
		->and( array_filter( get_declared_classes(), fn ( string $name ) => str_starts_with( $name, 'IkesFastSiteSearch\\Indexing\\Infrastructure\\Membership\\' ) ) )->toBe( array() )
		->and( found( 'zanzibar' ) )->toBe( array( $id ) );
} );

it( 'treats post_password_required hooks as active membership protection, ignores unlock cookies, and blocks authors from others\' password posts', function () {
	$owner  = wp_insert_user( array( 'user_login' => 'owner_pw', 'user_pass' => 'x', 'role' => 'administrator' ) );
	$author = wp_insert_user( array( 'user_login' => 'author_pw', 'user_pass' => 'x', 'role' => 'author' ) );
	$locked = a_post( 'Locked Note', 'Secret passphrase zanzibar.', array( 'post_author' => $owner, 'post_password' => 'topsecret' ) );
	$hooked = a_post( 'Custom Guard', 'Hidden via filter marzipan.', array( 'post_author' => $owner ) );

	// Filter on post_password_required activates MembersOnly::is_active() and keeps the uncompared option cache-safe.
	expect( str_ends_with( Worker::UNCOMPARED_OPTION, '_time' ) )->toBeTrue();
	with_filter(
		'post_password_required',
		fn ( bool $required, WP_Post $post ) => $required || (int) $post->ID === $hooked,
		function () use ( $hooked ) {
			expect( MembersOnly::is_active() )->toBeTrue();
			$members = new MembersOnly( new Database( $GLOBALS['wpdb'] ), $GLOBALS['wpdb'] );
			expect( $members->among( array( $hooked ) ) )->toBe( array( $hooked ) );
		}
	);

	// Unlock cookie in $_COOKIE, $_REQUEST, and HTTP_COOKIE must not leak a password-protected post during MembersOnly::among().
	$cookie_name                = 'wp-postpass_' . COOKIEHASH;
	$_COOKIE[ $cookie_name ]    = 'pretend-valid-cookie';
	$_REQUEST[ $cookie_name ]   = 'pretend-valid-cookie';
	$_SERVER['HTTP_COOKIE']     = "$cookie_name=pretend-valid-cookie";

	try {
		$members = new MembersOnly( new Database( $GLOBALS['wpdb'] ), $GLOBALS['wpdb'] );
		$seen    = with_filter(
			'post_password_required',
			fn ( bool $required ) => $required && ! isset( $_COOKIE[ $cookie_name ] ) && ! isset( $_REQUEST[ $cookie_name ] ) && ! isset( $_SERVER['HTTP_COOKIE'] ),
			fn () => $members->among( array( $locked ) )
		);
		expect( $seen )->toBe( array( $locked ) )
			->and( $_COOKIE[ $cookie_name ] ?? null )->toBe( 'pretend-valid-cookie' )
			->and( $_REQUEST[ $cookie_name ] ?? null )->toBe( 'pretend-valid-cookie' )
			->and( $_SERVER['HTTP_COOKIE'] ?? null )->toBe( "$cookie_name=pretend-valid-cookie" );
	} finally {
		unset( $_COOKIE[ $cookie_name ], $_REQUEST[ $cookie_name ], $_SERVER['HTTP_COOKIE'] );
	}

	// A logged-in Author (edit_posts, no edit_others_posts) in an editor-looking Ajax context where is_for_editors() is true
	// must still NOT match another user's password post in WordPress fallback.
	$before_referer          = $_SERVER['HTTP_REFERER'] ?? null;
	$_SERVER['HTTP_REFERER'] = admin_url( 'edit.php' );
	wp_set_current_user( $author );

	try {
		with_filter(
			'wp_doing_ajax',
			'__return_true',
			function () {
				expect( WordPressFallback::is_for_editors( new WP_Query() ) )->toBeTrue()
					->and( WordPressFallback::can_read_members_only() )->toBeFalse()
					->and( found( '"passphrase zanzibar"' ) )->toBe( array() );
			}
		);
	} finally {
		wp_set_current_user( 0 );

		if ( $before_referer === null ) {
			unset( $_SERVER['HTTP_REFERER'] );
		} else {
			$_SERVER['HTTP_REFERER'] = $before_referer;
		}
	}
} );

it( 'shows WordPress only the title of a post of which nobody has asked who may read it', function () {
	a_post( 'Cookbook', 'Pepper from the island.' );
	register_post_type( 'recipe', array( 'public' => true ) );

	try {
		$id = a_post( 'Handbook', 'The door code is zanzibar.', array( 'post_type' => 'recipe' ) );

		expect( found( 'zanzibar', array( 'post_type' => 'recipe' ) ) )->toBe( array( $id ) );

		while_members_only(
			array(),
			function () use ( $id ) {
				expect( found( 'zanzibar', array( 'post_type' => 'recipe' ) ) )->toBe( array() )
					->and( found( 'zanzibar', array( 'post_type' => array( 'post', 'recipe' ) ) ) )->toBe( array() )
					->and( found( 'handbook', array( 'post_type' => 'recipe' ) ) )->toBe( array( $id ) )
					->and( found( '"pepper from"', array( 'post_type' => array( 'post', 'recipe' ) ) ) )->toHaveCount( 1 );
			}
		);
	} finally {
		unregister_post_type( 'recipe' );
	}
} );
