<?php

/**
 * Loads the WordPress site that bin/test-site made.
 */

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

// PHPUnit loads this file inside a function, and WordPress expects to be loaded outside of one.
global $wpdb, $wp, $wp_query, $wp_rewrite, $wp_the_query, $shortcode_tags, $wp_theme_directories, $wp_filter;

$site = (string) getenv( 'WP_TESTS_PATH' );

if ( ! is_file( "$site/wp-load.php" ) ) {
	exit( "Set WP_TESTS_PATH to the folder of a site that bin/test-site made.\n" );
}

define( 'DISABLE_WP_CRON', true );
$_SERVER['HTTP_HOST'] = 'example.test';

require "$site/wp-load.php";
require_once ABSPATH . 'wp-admin/includes/admin.php';

if ( ! str_contains( DB_NAME, 'test' ) ) {
	exit( "The tests empty the database, and \"" . DB_NAME . "\" is not one for tests.\n" );
}

// The tests end requests of their own, and this would end PHPUnit's output with them.
remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 );

require __DIR__ . '/helpers.php';
