<?php
/**
 * wp eval-file benchmark/load.php <folder>: makes a post of every document of a collection, in place of all posts that
 * the site has. bin/benchmark calls it.
 */

PHP_SAPI === 'cli' || exit;

global $wpdb;

if ( ! str_contains( DB_NAME, 'test' ) ) {
	WP_CLI::error( 'This replaces every post, and the database "' . DB_NAME . '" is not one for tests.' );
}

foreach ( array( $wpdb->posts, $wpdb->postmeta, $wpdb->term_relationships ) as $table ) {
	$wpdb->query( "TRUNCATE $table" );
}

$categories = array();

// Names that no search has, or they would change the ranking.
foreach ( array( 'Qzxa', 'Qzxb', 'Qzxc', 'Qzxd', 'Qzxe' ) as $name ) {
	$term         = term_exists( $name, 'category' ) ?: wp_insert_term( $name, 'category' );
	$categories[] = (int) $term['term_taxonomy_id'];
}

$columns = 'ID, post_author, post_date, post_date_gmt, post_modified, post_modified_gmt, post_title, post_content, post_excerpt, post_status, post_name, post_type, to_ping, pinged, post_content_filtered';
$rows    = array();
$size    = 0;
$id      = 0;
$write   = function () use ( &$rows, &$size, $columns, $wpdb ): void {
	if ( $rows && ! $wpdb->query( "INSERT INTO $wpdb->posts ($columns) VALUES " . implode( ',', $rows ) ) ) {
		WP_CLI::error( $wpdb->last_error );
	}

	$rows = array();
	$size = 0;
};

foreach ( new SplFileObject( "$args[0]/corpus.jsonl" ) as $line ) {
	$document = json_decode( $line, true );

	if ( ! $document ) {
		continue;
	}

	++$id;
	$date   = gmdate( 'Y-m-d H:i:s', 1_500_000_000 + $id * 600 );
	$text   = '<!-- wp:paragraph --><p>' . esc_html( $document['text'] ) . '</p><!-- /wp:paragraph -->';
	$rows[] = $wpdb->prepare( '(%d, 1, %s, %s, %s, %s, %s, %s, "", "publish", %s, %s, "", "", "")', $id, $date, $date, $date, $date, esc_html( $document['title'] ?? '' ), $text, $document['_id'], $id % 10 ? 'post' : 'page' );
	$size  += strlen( end( $rows ) );

	if ( $size > 2_000_000 ) {
		$write();
	}
}

$write();
$wpdb->query( "INSERT INTO $wpdb->term_relationships (object_id, term_taxonomy_id) SELECT ID, ELT( 1 + ID % 5, " . implode( ', ', $categories ) . " ) FROM $wpdb->posts" );
$wpdb->query( "ANALYZE TABLE $wpdb->posts, $wpdb->term_relationships" );
wp_cache_flush();
WP_CLI::log( number_format( $id ) . ' posts' );
