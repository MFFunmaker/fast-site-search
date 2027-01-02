<?php

/**
 * Every site of a network has an index of its own.
 */

use IkesFastSiteSearch\Indexing\Infrastructure\Tables;
use IkesFastSiteSearch\Indexing\WordPress\Worker;
use IkesFastSiteSearch\Plugin;
use IkesFastSiteSearch\Searching\Infrastructure\PostsLeftOut;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

if ( ! is_multisite() ) {
	return;
}

beforeEach( function () {
	foreach ( get_sites( array( 'fields' => 'ids', 'site__not_in' => array( get_main_site_id() ) ) ) as $site_id ) {
		wp_delete_site( $site_id );
	}

	empty_site();
	$this->other = wp_insert_site( array( 'domain' => 'example.test', 'path' => '/other/', 'title' => 'Other', 'user_id' => 1 ) );
	on_site( $this->other, function () {
		array_map( fn ( int $id ) => wp_delete_post( $id, true ), get_posts( array( 'post_type' => 'any', 'fields' => 'ids', 'numberposts' => -1 ) ) );
		end_request();
	} );
} );

/**
 * @template T
 *
 * @param Closure(): T $work
 *
 * @return T
 */
function on_site( int $site_id, Closure $work ): mixed {
	switch_to_blog( $site_id );

	try {
		return $work();
	} finally {
		restore_current_blog();
	}
}

/**
 * @return list<string>
 */
function tables_of( int $site_id ): array {
	return Tables::all( new Database( $GLOBALS['wpdb'] ), $GLOBALS['wpdb']->get_blog_prefix( $site_id ) );
}

it( 'makes an index for a new site as soon as someone visits it', function () {
	on_site( $this->other, function () {
		expect( wp_next_scheduled( 'ikes_fast_site_search_check' ) )->toBeFalse();
		new_request();
		with_filter( 'doing_it_wrong_trigger_error', '__return_false', fn () => do_action( 'init' ) );
		expect( wp_next_scheduled( 'ikes_fast_site_search_check' ) )->toBeLessThanOrEqual( time() );

		hourly_check();
		$id = a_post( 'Oak cabinet' );
		expect( found( 'oak' ) )->toBe( array( $id ) )
			->and( is_answered( array( 's' => 'oak' ) ) )->toBeTrue();
	} );

	expect( found( 'oak' ) )->toBe( array() );
} );

it( 'notes a change on the site where it happens', function () {
	on_site( $this->other, fn () => hourly_check() );
	$here = a_post( 'Oak cabinet' );

	// One request writes on both sites, as a plugin that copies posts does.
	$there = on_site( $this->other, fn () => wp_insert_post( array( 'post_title' => 'Oak bench', 'post_status' => 'publish' ) ) );
	wp_update_post( array( 'ID' => $here, 'post_title' => 'Oak table' ) );
	end_request();

	expect( found( 'table' ) )->toBe( array( $here ) )
		->and( found( 'bench' ) )->toBe( array() );

	on_site( $this->other, function () use ( $there ) {
		background_work();
		expect( found( 'bench' ) )->toBe( array( $there ) )
			->and( found( 'table' ) )->toBe( array() );
	} );
} );

it( 'searches each site in its own language', function () {
	$english = a_post( 'Müller42' );

	$german = on_site( $this->other, function () {
		with_filter( 'get_available_languages', fn () => array( 'de_DE' ), fn () => update_option( 'WPLANG', 'de_DE' ) );
		hourly_check();

		return a_post( 'Müller42' );
	} );

	expect( found( 'mueller42' ) )->toBe( array() )
		->and( found( 'muller42' ) )->toBe( array( $english ) )
		->and( on_site( $this->other, fn () => found( 'mueller42' ) ) )->toBe( array( $german ) )
		->and( on_site( $this->other, fn () => found( 'muller42' ) ) )->toBe( array() );
} );

it( 'lets each site have settings of its own', function () {
	$here  = array( a_post( 'Oak cabinet', 'Made of pine.' ), a_post( 'Cabinet', 'Made of oak.' ) );
	$there = on_site( $this->other, function () {
		update_option( 'ikes_fast_site_search_tuning', array( 'weights' => array( 'title' => 0 ), 'synonyms' => array( array( 'oak', 'elm' ) ) ) );
		update_option( 'ikes_fast_site_search_selection', array( 'left_out_types' => array( 'page' ), 'meta_keys' => array() ) );
		hourly_check();
		a_post( 'Oak guide', 'About elm.', array( 'post_type' => 'page' ) );

		return array( a_post( 'Oak cabinet', 'Made of pine.' ), a_post( 'Cabinet', 'Made of elm.' ) );
	} );

	expect( found( 'oak' ) )->toBe( $here )
		->and( on_site( $this->other, fn () => found( 'oak' ) ) )->toBe( array( $there[1] ) );

	// Also in one request that prepares the plugin before it goes to the other site.
	take_plugin_away();
	( new Plugin() )->uninstall();
	expect( on_site( $this->other, fn () => array( get_option( 'ikes_fast_site_search_tuning' ), get_option( 'ikes_fast_site_search_selection' ) ) ) )->toBe( array( false, false ) );
} );

it( 'leaves out on each site only what its own owner has left out', function () {
	$here  = array( a_post( 'Oak cabinet' ), a_post( 'Oak page', '', array( 'post_type' => 'page' ) ) );
	$there = on_site( $this->other, function () {
		update_option( 'ikes_fast_site_search_tuning', array( 'rules' => array( 'older:2:page' ) ) );
		hourly_check();
		$single = a_post( 'Oak bench' );
		update_post_meta( $single, PostsLeftOut::SINGLE, '1' );
		a_post( 'Oak guide', '', array( 'post_type' => 'page' ) );

		return a_post( 'Oak chest' );
	} );

	// By the index, and by WordPress, in the same request.
	foreach ( array( 'oak', 'oak -elm' ) as $search ) {
		expect( found( $search ) )->toEqualCanonicalizing( $here )
			->and( on_site( $this->other, fn () => found( $search ) ) )->toBe( array( $there ) )
			->and( found( $search ) )->toEqualCanonicalizing( $here );
	}
} );

it( 'renames an author on every site', function () {
	$author = wp_insert_user( array( 'user_login' => 'thessaly', 'user_pass' => 'x', 'display_name' => 'Thessaly' ) );
	add_user_to_blog( $this->other, $author, 'author' );
	$here  = a_post( 'Oak cabinet', '', array( 'post_author' => $author ) );
	$there = on_site( $this->other, function () use ( $author ) {
		hourly_check();

		return a_post( 'Oak bench', '', array( 'post_author' => $author ) );
	} );

	wp_update_user( array( 'ID' => $author, 'display_name' => 'Ondine' ) );
	end_request();
	background_work();

	expect( found( 'ondine' ) )->toBe( array( $here ) );

	on_site( $this->other, function () use ( $there ) {
		background_work();
		expect( found( 'ondine' ) )->toBe( array( $there ) )
			->and( found( 'thessaly' ) )->toBe( array() );
	} );
} );

it( 'goes with a site that is deleted', function () {
	on_site( $this->other, fn () => hourly_check() );
	expect( tables_of( $this->other ) )->not->toBe( array() );
	$here = tables_of( get_main_site_id() );

	wp_delete_site( $this->other );
	expect( tables_of( $this->other ) )->toBe( array() )
		->and( tables_of( get_main_site_id() ) )->toBe( $here );
} );

it( 'stops on every site when it is turned off for the network', function ( bool $everywhere ) {
	on_site( $this->other, fn () => hourly_check() );
	do_action( 'deactivate_ikes-fast-site-search/ikes-fast-site-search.php', $everywhere );

	$is_stopped = fn () => ! wp_next_scheduled( 'ikes_fast_site_search_check' ) && ! index()->is_searchable;
	expect( $is_stopped() )->toBeTrue()
		->and( on_site( $this->other, $is_stopped ) )->toBe( $everywhere );
} )->with( array( 'for the network' => true, 'for one site' => false ) );

it( 'leaves nothing behind on any site when it is deleted', function () {
	on_site( $this->other, function () {
		hourly_check();
		update_post_meta( a_post( 'Oak cabinet' ), PostsLeftOut::SINGLE, '1' );
	} );
	take_plugin_away();
	( new Plugin() )->uninstall();

	foreach ( array( get_main_site_id(), $this->other ) as $site_id ) {
		$options = on_site( $site_id, fn () => $GLOBALS['wpdb']->get_col( "SELECT option_name FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '%ikes\\_fast\\_site\\_search%' OR ( option_name = 'cron' AND option_value LIKE '%ikes\\_fast\\_site\\_search%' )" ) );
		expect( $options )->toBe( array() )
			->and( tables_of( $site_id ) )->toBe( array() )
			->and( on_site( $site_id, fn () => $GLOBALS['wpdb']->get_col( "SELECT meta_key FROM {$GLOBALS['wpdb']->postmeta} WHERE meta_key LIKE '%ikes\\_fast\\_site\\_search%'" ) ) )->toBe( array() );
	}
} );

it( 'looks on every site after something has changed for the whole network', function ( Closure $change, bool $everywhere ) {
	on_site( $this->other, fn () => hourly_check() );
	$sites = array( get_main_site_id(), $this->other );

	foreach ( $sites as $site_id ) {
		on_site( $site_id, fn () => _set_cron_array( array() ) );
	}

	// WordPress would ask its server for more updates.
	remove_action( 'upgrader_process_complete', array( 'Language_Pack_Upgrader', 'async_upgrade' ), 20 );
	array_map( fn ( string $ask ) => remove_action( 'upgrader_process_complete', $ask ), array( 'wp_version_check', 'wp_update_plugins', 'wp_update_themes' ) );
	$change();
	$is_asked = fn () => wp_next_scheduled( 'ikes_fast_site_search_work' ) !== false;
	expect( $is_asked() )->toBeTrue()->and( on_site( $this->other, $is_asked ) )->toBe( $everywhere );
} )->with( array(
	'a plugin is turned on for all'  => array( fn () => do_action( 'activated_plugin', 'acme/acme.php', true ), true ),
	'a plugin is turned off for all' => array( fn () => do_action( 'deactivated_plugin', 'acme/acme.php', true ), true ),
	'a plugin is turned on for one'  => array( fn () => do_action( 'activated_plugin', 'acme/acme.php', false ), false ),
	'an update'                      => array( fn () => do_action( 'upgrader_process_complete', null, array() ), true ),
) );

it( 'leaves the sites of another network alone', function () {
	global $wpdb;
	on_site( $this->other, fn () => hourly_check() );
	$wpdb->insert( $wpdb->site, array( 'domain' => 'elsewhere.test', 'path' => '/' ) );
	$network = $wpdb->insert_id;
	$wpdb->update( $wpdb->blogs, array( 'site_id' => $network ), array( 'blog_id' => $this->other ) );
	clean_blog_cache( $this->other );

	try {
		do_action( 'deactivate_ikes-fast-site-search/ikes-fast-site-search.php', true );
		expect( index()->is_searchable )->toBeFalse()
			->and( on_site( $this->other, fn () => index()->is_searchable ) )->toBeTrue();
	} finally {
		$wpdb->update( $wpdb->blogs, array( 'site_id' => get_current_network_id() ), array( 'blog_id' => $this->other ) );
		$wpdb->delete( $wpdb->site, array( 'id' => $network ) );
		clean_blog_cache( $this->other );
	}
} );

it( 'does the work of one site only for who has its own address for that', function () {
	$here = Worker::cron_token();

	expect( Worker::is_valid_cron_token( $here ) )->toBeTrue()
		->and( on_site( $this->other, fn () => Worker::is_valid_cron_token( $here ) ) )->toBeFalse()
		->and( on_site( $this->other, fn () => Worker::is_valid_cron_token( Worker::cron_token() ) ) )->toBeTrue();
} );
