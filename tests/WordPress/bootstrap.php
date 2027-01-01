<?php

/**
 * Loads the WordPress site that bin/test-site made.
 */

PHP_SAPI === 'cli' || exit;

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

// PHPUnit loads this file inside a function, and WordPress expects to be loaded outside of one.
global $wpdb, $wp, $wp_query, $wp_rewrite, $wp_the_query, $shortcode_tags, $wp_theme_directories, $wp_filter;

/**
 * Tests that could not run must not look like tests that passed.
 */
$give_up = static function ( string $why ): never {
	fwrite( STDERR, "$why\n" );
	exit( 1 );
};

$site = (string) getenv( 'WP_TESTS_PATH' );

if ( ! is_file( "$site/wp-load.php" ) ) {
	$give_up( 'Set WP_TESTS_PATH to the folder of a site that bin/test-site made.' );
}

define( 'DISABLE_WP_CRON', true );
define( 'WP_DEBUG', true );
$_SERVER['HTTP_HOST']   = 'example.test';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

require "$site/wp-load.php";
require_once ABSPATH . 'wp-admin/includes/admin.php';

if ( ! str_contains( DB_NAME, 'test' ) ) {
	$give_up( 'The tests empty the database, and "' . DB_NAME . '" is not one for tests.' );
}

if ( ! is_plugin_active( 'ikes-fast-site-search/ikes-fast-site-search.php' ) || realpath( WP_PLUGIN_DIR . '/ikes-fast-site-search' ) !== dirname( __DIR__, 2 ) ) {
	$give_up( "The site in $site does not have this copy of the plugin, or it is not active." );
}

// The tests end requests of their own, and this would end PHPUnit's output with them.
remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 );

require __DIR__ . '/helpers.php';
