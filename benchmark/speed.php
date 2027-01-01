<?php

use IkesFastSiteSearch\Indexing\Infrastructure\TermPages;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

/**
 * wp eval-file benchmark/speed.php [wordpress]: how long searches of several kinds take, each a whole WP_Query without
 * any cache. The words are the site's own, so this works on any site and changes nothing there.
 */

PHP_SAPI === 'cli' || exit;

global $wpdb;
$state = json_decode( (string) get_option( 'ikes_fast_site_search_index' ), true );

if ( empty( $state['live']['number'] ) ) {
	WP_CLI::error( 'The index is not ready. Run: wp ikes-fast-site-search rebuild' );
}

$pages    = new TermPages( new Database( $wpdb ), "{$wpdb->prefix}ikes_fast_site_search_{$state['live']['number']}_terms" );
$all      = array_merge( ...array_map( fn ( string $letter ) => $pages->beginning_with( $letter ), range( 'a', 'z' ) ) );
$all      = array_filter( $all, fn ( string $term ) => preg_match( '/^[a-z]{5,12}$/D', $term ) === 1, ARRAY_FILTER_USE_KEY );
$posts    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_status = 'publish'" );
$words    = function ( int $least, int $most ) use ( $all ) {
	$some = array_keys( array_filter( $all, fn ( int $of_term ) => $of_term >= $least && $of_term <= $most ) );
	usort( $some, fn ( string $one, string $other ) => crc32( $one ) <=> crc32( $other ) );

	return array_slice( $some, 0, 20 );
};
$usual    = $words( (int) round( $posts / 200 ), (int) round( $posts / 50 ) );
$rare     = $words( 3, 10 );
arsort( $all );
$common   = array_diff( array_slice( array_keys( $all ), 0, 60 ), array( 'their', 'these', 'which', 'there', 'about', 'other', 'where', 'after', 'would', 'being', 'could', 'should', 'through', 'between' ) );
$common   = array_slice( $common, 0, 20 );
unset( $pages, $all );
$category = (int) $wpdb->get_var( "SELECT term_id FROM $wpdb->term_taxonomy WHERE taxonomy = 'category' ORDER BY term_id DESC LIMIT 1" );
$year     = (int) $wpdb->get_var( "SELECT YEAR( MIN( post_date ) ) FROM $wpdb->posts WHERE post_status = 'publish'" );
$pairs    = fn ( array $some, array $others ) => array_map( fn ( string $one, string $other ) => "$one $other", array_slice( $some, 0, count( $others ) ), array_slice( $others, 0, count( $some ) ) );
$misspell = fn ( string $word ) => substr_replace( $word, $word[3] . $word[2], 2, 2 );

$kinds = array(
	'a rare word'                   => array( $rare, array() ),
	'a usual word'                  => array( $usual, array() ),
	'a very common word'            => array( $common, array() ),
	'two very common words'         => array( $pairs( $common, array_reverse( $common ) ), array() ),
	'a common and a rare word'      => array( $pairs( $common, $rare ), array() ),
	'eight words'                   => array( array_map( fn ( int $i ) => implode( ' ', array( ...array_slice( $common, $i, 4 ), ...array_slice( $usual, $i, 4 ) ) ), range( 0, 15 ) ), array() ),
	'the 20 most common words'      => array( array( implode( ' ', $common ) ), array() ),
	'20 misspelled words'           => array( array( implode( ' ', array_map( $misspell, $usual ) ) ), array() ),
	'the first two letters'         => array( array_values( array_unique( array_map( fn ( string $word ) => substr( $word, 0, 2 ), $common ) ) ), array() ),
	'a misspelled word'             => array( array_map( $misspell, $usual ), array() ),
	'three words that nobody has'   => array( array( 'qwxzzk vbnmpq plkjzz', 'xqzzwv kkjjqq wwvvxx' ), array() ),
	'common, in one category'       => array( $common, array( 'cat' => $category ) ),
	'common, in one year'           => array( $common, array( 'year' => $year ) ),
	'common, newest first'          => array( $common, array( 'orderby' => 'date' ) ),
	'common, page 50'               => array( $common, array( 'paged' => 50 ) ),
);

if ( ( $args[0] ?? '' ) === 'wordpress' ) {
	add_filter( 'ikes_fast_site_search_answers', '__return_false' );
	$kinds = array_map( fn ( array $kind ) => array( array_slice( $kind[0], 0, 3 ), $kind[1] ), $kinds );
}

foreach ( $kinds as $name => [ $searches, $more ] ) {
	$times  = array();
	$memory = 0;

	foreach ( $searches as $search ) {
		$best = INF;

		for ( $round = 0; $round < 3; $round++ ) {
			wp_cache_flush();
			wp_load_alloptions();
			gc_collect_cycles();
			memory_reset_peak_usage();
			$before = memory_get_usage();
			$start  = hrtime( true );
			new WP_Query( $more + array( 's' => $search, 'posts_per_page' => 10, 'cache_results' => false ) );
			$best   = min( $best, ( hrtime( true ) - $start ) / 1e6 );
			$memory = max( $memory, memory_get_peak_usage() - $before );
		}

		$times[] = $best;
	}

	sort( $times );
	WP_CLI::log( $times ? sprintf( '%-28s median %7.1f ms, slowest %7.1f ms, up to %3d MB', $name, $times[ intdiv( count( $times ), 2 ) ], end( $times ), $memory / 1_048_576 ) : "$name: the site has no such words" );
}
