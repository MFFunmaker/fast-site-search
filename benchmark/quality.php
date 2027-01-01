<?php
/**
 * wp eval-file benchmark/quality.php <folder> [wordpress|fulltext] [searches]: how good and how fast the first ten
 * results are, for searches whose right answers people have judged. It prints the mean nDCG@10: 1 is a perfect order.
 *
 * Without a second argument the site searches as it is set up, so this also measures another plugin that is active.
 * "fulltext" is the database's own search, for which a test site's posts table gets a key.
 */

PHP_SAPI === 'cli' || exit;

global $wpdb;
$by     = $args[1] ?? 'site';
$most   = (int) ( $args[2] ?? 250 );
$judged = array();

foreach ( array_slice( file( "$args[0]/qrels/test.tsv", FILE_IGNORE_NEW_LINES ), 1 ) as $row ) {
	[ $query, $document, $grade ]  = explode( "\t", $row );
	$judged[ $query ][ $document ] = (int) $grade;
}

$searches = array();

foreach ( file( "$args[0]/queries.jsonl", FILE_IGNORE_NEW_LINES ) as $row ) {
	$row = json_decode( $row, true );

	if ( isset( $judged[ $row['_id'] ] ) ) {
		// Some collections have both a question and what a person would type.
		$searches[ $row['_id'] ] = $row['metadata']['query'] ?? $row['text'];
	}
}

if ( count( $searches ) > $most ) {
	// Always the same ones.
	mt_srand( 5 );
	$searches = array_intersect_key( $searches, array_flip( (array) array_rand( $searches, $most ) ) );
}

if ( $by === 'wordpress' ) {
	add_filter( 'ikes_fast_site_search_answers', '__return_false' );
}

if ( $by === 'fulltext' && ! $wpdb->get_results( "SHOW INDEX FROM $wpdb->posts WHERE Key_name = 'benchmark'" ) ) {
	if ( ! str_contains( DB_NAME, 'test' ) ) {
		WP_CLI::error( 'This adds a key to the posts table, and the database "' . DB_NAME . '" is not one for tests.' );
	}

	$wpdb->query( "ALTER TABLE $wpdb->posts ADD FULLTEXT KEY benchmark (post_title, post_content)" );
}

$find = $by === 'fulltext'
	? fn ( string $search ) => $wpdb->get_col( $wpdb->prepare( "SELECT post_name FROM $wpdb->posts WHERE MATCH (post_title, post_content) AGAINST (%s) AND post_status = 'publish' LIMIT 10", $search ) )
	: fn ( string $search ) => array_column( ( new WP_Query( array( 's' => $search, 'posts_per_page' => 10, 'cache_results' => false ) ) )->posts, 'post_name' );

$gain = function ( array $grades ): float {
	$sum = 0;

	foreach ( array_values( $grades ) as $i => $grade ) {
		$sum += ( 2 ** $grade - 1 ) / log( $i + 2, 2 );
	}

	return $sum;
};

$scores = array();
$times  = array();

foreach ( $searches as $id => $search ) {
	$start   = hrtime( true );
	$found   = $find( $search );
	$times[] = ( hrtime( true ) - $start ) / 1e6;
	$best    = $judged[ $id ];
	rsort( $best );
	$scores[] = $gain( array_map( fn ( string $name ) => $judged[ $id ][ $name ] ?? 0, $found ) ) / max( 1e-9, $gain( array_slice( $best, 0, 10 ) ) );
}

sort( $times );
$n = count( $times );
WP_CLI::log( sprintf( '%-10s %3d searches: nDCG@10 %.4f, median %.1f ms, 95%% under %.1f ms', $by, $n, array_sum( $scores ) / $n, $times[ intdiv( $n, 2 ) ], $times[ (int) ( $n * .95 ) ] ) );
