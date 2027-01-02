<?php

/**
 * With many posts the conditions of a query are asked in quicker ways than WordPress would. The posts are the same.
 */

use IkesFastSiteSearch\Searching\Infrastructure\PostFilter;
use IkesFastSiteSearch\Searching\Infrastructure\PostOrder;
use IkesFastSiteSearch\Searching\Infrastructure\QueryEligibility;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

beforeEach( function () {
	empty_site();
	$this->db = new Database( $GLOBALS['wpdb'] );
	fill_site();
} );

/**
 * 2,500 posts of all kinds, far too many to save one by one.
 */
function fill_site(): void {
	global $wpdb;
	mt_srand( 7 );
	$one  = fn ( array $of ) => $of[ mt_rand( 0, count( $of ) - 1 ) ];
	$rows = array(
		$wpdb->posts              => array(),
		$wpdb->postmeta           => array(),
		$wpdb->term_relationships => array(),
	);

	for ( $i = 0, $id = 100_000; $i < 2500; $i++ ) {
		$id                    += mt_rand( 1, 9 );
		$date                   = gmdate( 'Y-m-d H:i:s', 1_400_000_000 + mt_rand( 0, 200_000_000 ) );
		$rows[ $wpdb->posts ][] = "($id, {$one( array( 1, 1, 2 ) )}, '$date', '$date', '$date', '$date', 'Title {$one( range( 1, 500 ) )}', '', '', '{$one( array( 'publish', 'publish', 'publish', 'draft' ) )}', '{$one( array( 'post', 'post', 'page' ) )}', '', '', '')";

		foreach ( array( 901, 902, 903, 904 ) as $term ) {
			if ( mt_rand( 0, 2 ) === 0 ) {
				$rows[ $wpdb->term_relationships ][] = "($id, $term)";
			}
		}

		if ( mt_rand( 0, 3 ) ) {
			$rows[ $wpdb->postmeta ][] = "($id, 'price', '" . mt_rand( 1, 200 ) . "')";
			$rows[ $wpdb->postmeta ][] = "($id, 'colour', '{$one( array( 'red', 'Red wine', "o''clock", 'wp_posts.ID' ) )}')";
		}
	}

	$columns = array(
		$wpdb->posts              => 'ID, post_author, post_date, post_date_gmt, post_modified, post_modified_gmt, post_title, post_content, post_excerpt, post_status, post_type, to_ping, pinged, post_content_filtered',
		$wpdb->postmeta           => 'post_id, meta_key, meta_value',
		$wpdb->term_relationships => 'object_id, term_taxonomy_id',
	);

	foreach ( $rows as $table => $values ) {
		foreach ( array_chunk( $values, 500 ) as $chunk ) {
			$wpdb->query( "INSERT INTO $table ({$columns[ $table ]}) VALUES " . implode( ',', $chunk ) );
		}
	}

	$wpdb->query( "INSERT INTO $wpdb->terms (term_id, name, slug) VALUES (901, 'A', 'a'), (902, 'B', 'b'), (903, 'C', 'c'), (904, 'D', 'd')" );
	$wpdb->query( "INSERT INTO $wpdb->term_taxonomy (term_taxonomy_id, term_id, taxonomy, description, count) VALUES (901, 901, 'category', '', 5), (902, 902, 'category', '', 5), (903, 903, 'post_tag', '', 5), (904, 904, 'post_tag', '', 5)" );
	wp_cache_flush();
}

/**
 * @return array{string, string, string, string} What WordPress joins, its conditions, groups and order.
 */
function clauses_of( array $query ): array {
	$clauses = array();
	$listen  = function ( array $given ) use ( &$clauses ) {
		$clauses = $given;
		return $given;
	};
	with_filter( 'posts_clauses_request', $listen, fn () => new WP_Query( $query + array( 'posts_per_page' => 5, 'ignore_sticky_posts' => true ) ) );

	return array( $clauses['join'], $clauses['where'], $clauses['groupby'], $clauses['orderby'] );
}

$terms = fn ( int $term, string $taxonomy = 'category', string $operator = 'IN' ) => array( 'taxonomy' => $taxonomy, 'terms' => array( $term ), 'operator' => $operator );
$price = array( 'key' => 'price', 'value' => array( 50, 120 ), 'type' => 'NUMERIC', 'compare' => 'BETWEEN' );

dataset( 'filters', array(
	'nothing'                      => array( array(), 'nothing' ),
	'types'                        => array( array( 'post_type' => array( 'post', 'page' ) ), 'nothing' ),
	'a category'                   => array( array( 'cat' => 901 ), 'without posts' ),
	'two categories'               => array( array( 'category__in' => array( 901, 902 ) ), 'without posts' ),
	'both of two'                  => array( array( 'category__and' => array( 901, 902 ) ), 'with posts' ),
	'not a category'               => array( array( 'category__not_in' => array( 901 ) ), 'with posts' ),
	'a category and a tag'         => array( array( 'tax_query' => array( $terms( 901 ), $terms( 903, 'post_tag' ) ) ), 'without posts' ),
	'a category or a tag'          => array( array( 'tax_query' => array( 'relation' => 'OR', $terms( 901 ), $terms( 903, 'post_tag' ) ) ), 'without posts' ),
	'a category and not a tag'     => array( array( 'tax_query' => array( $terms( 901 ), $terms( 903, 'post_tag', 'NOT IN' ) ) ), 'without posts' ),
	'a category or not a tag'      => array( array( 'tax_query' => array( 'relation' => 'OR', $terms( 901 ), $terms( 903, 'post_tag', 'NOT IN' ) ) ), 'with posts' ),
	'groups of terms'              => array( array( 'tax_query' => array( 'relation' => 'OR', $terms( 901 ), array( $terms( 902 ), $terms( 904, 'post_tag' ) ) ) ), 'without posts' ),
	'no category at all'           => array( array( 'tax_query' => array( $terms( 901, 'category', 'NOT EXISTS' ) ) ), 'with posts' ),
	'a price'                      => array( array( 'meta_query' => array( $price ) ), 'without posts' ),
	'a price or a colour'          => array( array( 'meta_query' => array( 'relation' => 'OR', $price, array( 'key' => 'colour', 'value' => 'red', 'compare' => 'LIKE' ) ) ), 'without posts' ),
	'a price and a colour'         => array( array( 'meta_query' => array( $price, array( 'key' => 'colour', 'value' => "o'clock" ) ) ), 'without posts' ),
	'a value that looks like SQL'  => array( array( 'meta_key' => 'colour', 'meta_value' => 'wp_posts.ID' ), 'with posts' ),
	'no price'                     => array( array( 'meta_query' => array( array( 'key' => 'price', 'compare' => 'NOT EXISTS' ) ) ), 'with posts' ),
	'a category and a price'       => array( array( 'cat' => 901, 'meta_query' => array( $price ) ), 'without posts' ),
	'not a category, and a price'  => array( array( 'category__not_in' => array( 901 ), 'meta_query' => array( $price ) ), 'without posts' ),
	'a year'                       => array( array( 'year' => 2017 ), 'with posts' ),
	'a year and a price'           => array( array( 'year' => 2017, 'meta_query' => array( $price ) ), 'with posts' ),
	'an author'                    => array( array( 'author' => 2 ), 'with posts' ),
	'some posts'                   => array( array( 'post__in' => range( 100_000, 106_000, 2 ) ), 'nothing' ),
	'all but some posts'           => array( array( 'post__not_in' => range( 100_000, 106_000, 3 ), 'cat' => 901 ), 'without posts' ),
) );

/**
 * Which way a filter goes, as it says itself.
 */
function way_of( QueryEligibility $eligibility ): string {
	$others = ( new ReflectionProperty( $eligibility, 'others' ) )->getValue( $eligibility );

	if ( ! $others ) {
		return 'nothing';
	}

	return str_starts_with( ( new ReflectionProperty( PostFilter::class, 'from' ) )->getValue( $others ), $GLOBALS['wpdb']->posts . ' ' ) ? 'with posts' : 'without posts';
}

it( 'finds the posts that WordPress would', function ( array $query, string $way ) {
	global $wpdb;
	[ $join, $where ] = clauses_of( $query );
	$expected         = array_map( intval( ... ), $this->db->column( "SELECT DISTINCT $wpdb->posts.ID FROM $wpdb->posts $join WHERE 1=1 $where ORDER BY $wpdb->posts.ID" ) );
	$eligibility      = new QueryEligibility( $this->db, $wpdb->posts, $join, $where );

	expect( $expected )->not->toBe( array() )->and( way_of( $eligibility ) )->toBe( $way );

	// The index gives only posts of the right types and statuses to it.
	$scores = array();

	foreach ( $this->db->rows( "SELECT ID, post_type, post_status FROM $wpdb->posts ORDER BY ID DESC" ) as $row ) {
		if ( $eligibility->allows( $row['post_type'], $row['post_status'] ) ) {
			$scores[ (int) $row['ID'] ] = (float) $row['ID'];
		}
	}

	expect( count( $scores ) )->toBeGreaterThan( 1000 );
	$few  = array_slice( $scores, 200, 600, true );
	$kept = fn ( array $scores ) => array_filter( $scores, fn ( int $id ) => in_array( $id, $expected, true ), ARRAY_FILTER_USE_KEY );

	// First a few, which are looked up, then all, and then a few again.
	expect( $eligibility->filter( $few ) )->toBe( $kept( $few ) )
		->and( $eligibility->filter( $scores ) )->toBe( $kept( $scores ) )
		->and( $eligibility->filter( $few ) )->toBe( $kept( $few ) )
		->and( $eligibility->filter( array() ) )->toBe( array() );

	// And whatever the index gives, only these are shown.
	$all = array_map( intval( ... ), $this->db->column( "SELECT ID FROM $wpdb->posts ORDER BY ID DESC" ) );
	expect( $eligibility->among( $all ) )->toBe( array_reverse( $expected ) )
		->and( ( new QueryEligibility( $this->db, $wpdb->posts, $join, $where ) )->among( array_slice( $all, 0, 50 ) ) )->toBe( array_values( array_intersect( array_slice( $all, 0, 50 ), $expected ) ) );
} )->with( 'filters' );

it( 'puts many posts in the order that WordPress would', function ( array $query ) {
	global $wpdb;
	[ $join, $where, $groupby, $orderby ] = clauses_of( $query );
	$group    = $groupby ? "GROUP BY $groupby" : '';
	$expected = array_map( intval( ... ), $this->db->column( "SELECT $wpdb->posts.ID FROM $wpdb->posts $join WHERE 1=1 $where $group ORDER BY $orderby, $wpdb->posts.ID DESC" ) );
	$order    = new PostOrder( $this->db, $wpdb->posts, $join, $where, $groupby, $orderby );
	$shuffled = $expected;
	shuffle( $shuffled );

	expect( count( $expected ) )->toBeGreaterThan( 1000 )
		->and( $order->slice( $shuffled, 0, null ) )->toBe( $expected )
		->and( $order->slice( $shuffled, 700, 10 ) )->toBe( array_slice( $expected, 700, 10 ) )
		->and( $order->slice( $shuffled, 990, null ) )->toBe( array_slice( $expected, 990 ) )
		->and( $order->slice( array_slice( $expected, 5, 100 ), 20, 10 ) )->toBe( array_slice( $expected, 25, 10 ) );
} )->with( array(
	'newest first' => array( array( 'orderby' => 'date' ) ),
	'oldest first' => array( array( 'orderby' => 'date', 'order' => 'ASC' ) ),
	'by title'     => array( array( 'orderby' => 'title', 'order' => 'ASC' ) ),
	'by price'     => array( array( 'orderby' => 'meta_value_num', 'meta_key' => 'price', 'order' => 'ASC', 'post_type' => array( 'post', 'page' ) ) ),
	'by type'      => array( array( 'orderby' => array( 'type' => 'ASC', 'modified' => 'DESC' ), 'post_type' => array( 'post', 'page' ) ) ),
) );

it( 'never lets the database compare each post that was found with all others', function ( array $query, int $more ) {
	global $wpdb;
	[ $join, $where, $groupby, $orderby ] = clauses_of( $query );
	$columns = 'post_author, post_date, post_date_gmt, post_modified, post_modified_gmt, post_title, post_content, post_excerpt, post_status, post_type, to_ping, pinged, post_content_filtered';

	// Four times as many posts.
	for ( $i = 0; $i < 2; $i++ ) {
		$wpdb->query( "INSERT INTO $wpdb->posts ($columns) SELECT $columns FROM $wpdb->posts" );
	}

	$expected = array_map( intval( ... ), $this->db->column( "SELECT ID FROM $wpdb->posts WHERE 1=1 $where ORDER BY $orderby, ID DESC" ) );
	$order    = new PostOrder( $this->db, $wpdb->posts, $join, $where, $groupby, $orderby );
	$others   = array();
	$explain  = function ( string $sql ) use ( &$others ) {
		if ( str_starts_with( $sql, 'SELECT' ) ) {
			// How the database goes from a row of the first table to one of the next. What it makes of a long list comes before that.
			$tables = array_filter( $GLOBALS['wpdb']->dbh->query( "EXPLAIN $sql" )->fetch_all( MYSQLI_ASSOC ), fn ( array $table ) => in_array( $table['select_type'], array( 'SIMPLE', 'PRIMARY' ), true ) );
			$others = array_merge( $others, array_slice( array_column( $tables, 'type' ), 1 ) );
		}

		return $sql;
	};

	expect( count( $expected ) )->toBeGreaterThan( 4000 );
	// Only the last ones are found, and others that are gone by now. So looking at the first ones of all posts doesn't help.
	$ids = array( ...array_slice( $expected, -1001 ), ...range( 1, $more ) );

	with_filter( 'query', $explain, fn () => expect( $order->slice( $ids, 0, 10 ) )->toBe( array_slice( $expected, -1001, 10 ) ) );
	expect( array_diff( $others, array( 'eq_ref' ) ) )->toBe( array() );
} )->with( array(
	'newest first' => array( array( 'orderby' => 'date' ) ),
	'oldest first' => array( array( 'orderby' => 'date', 'order' => 'ASC' ) ),
	'by title'     => array( array( 'orderby' => 'title', 'order' => 'ASC' ) ),
) )->with( array( 'many' => 10, 'very many' => 5000 ) );

it( 'never uses IGNORE INDEX (PRIMARY) on joined orderby=date queries with over 5,000 IDs', function () {
	global $wpdb;
	[ $join, $where, $groupby, $orderby ] = clauses_of( array( 'cat' => 901, 'orderby' => 'date' ) );
	$group    = $groupby ? "GROUP BY $groupby" : '';
	$expected = array_map( intval( ... ), $this->db->column( "SELECT $wpdb->posts.ID FROM $wpdb->posts $join WHERE 1=1 $where $group ORDER BY $orderby, $wpdb->posts.ID DESC" ) );
	$order    = new PostOrder( $this->db, $wpdb->posts, $join, $where, $groupby, $orderby );
	$queries  = array();
	$ids      = array( ...$expected, ...range( 1, 5050 ) );

	$sliced = with_filter(
		'query',
		function ( string $sql ) use ( &$queries ) {
			if ( str_starts_with( $sql, 'SELECT' ) ) {
				$queries[] = $sql;
			}

			return $sql;
		},
		fn () => $order->slice( $ids, 0, 10 )
	);

	expect( $sliced )->toBe( array_slice( $expected, 0, 10 ) )
		->and( implode( "\n", $queries ) )->not->toContain( 'IGNORE INDEX (PRIMARY)' );
} );

it( 'takes a percent sign in the condition of another plugin for what it is', function ( string $order ) {
	global $wpdb;
	[ $join, $where, $groupby, $orderby ] = clauses_of( array( 'orderby' => 'date', 'order' => $order ) );
	$where   .= " AND $wpdb->posts.post_title NOT LIKE '%s:4:\\\"None\\\"%' AND $wpdb->posts.post_title NOT LIKE '%d%%f%'";
	$expected = array_map( intval( ... ), $this->db->column( "SELECT ID FROM $wpdb->posts WHERE 1=1 $where ORDER BY $orderby, ID DESC" ) );

	expect( count( $expected ) )->toBeGreaterThan( 1000 )
		->and( ( new PostOrder( $this->db, $wpdb->posts, $join, $where, $groupby, $orderby ) )->slice( $expected, 0, 10 ) )->toBe( array_slice( $expected, 0, 10 ) )
		->and( ( new PostOrder( $this->db, $wpdb->posts, $join, $where, $groupby, $orderby ) )->slice( $expected, 990, 10 ) )->toBe( array_slice( $expected, 990, 10 ) );
} )->with( array( 'DESC', 'ASC' ) );

it( 'gives other posts each time when a query asks for that', function () {
	global $wpdb;
	[ $join, $where, $groupby, $orderby ] = clauses_of( array( 'orderby' => 'rand' ) );
	$order = new PostOrder( $this->db, $wpdb->posts, $join, $where, $groupby, $orderby );
	$ids   = array_map( intval( ... ), $this->db->column( "SELECT ID FROM $wpdb->posts WHERE post_type = 'post' AND post_status = 'publish'" ) );

	expect( $order->is_random() )->toBeTrue()
		->and( $order->slice( $ids, 0, 20 ) )->not->toBe( $order->slice( $ids, 0, 20 ) );
} );

it( 'keeps the results of each list of posts apart', function () {
	$all = array( a_post( 'Oak table' ), a_post( 'Oak bench' ), a_post( 'Oak shelf' ) );

	foreach ( array( array( $all[0] ), $all, array( $all[1], $all[2] ) ) as $some ) {
		expect( found( 'oak', array( 'post__in' => $some ) ) )->toEqualCanonicalizing( $some )
			->and( found( 'oak', array( 'post__not_in' => $some ) ) )->toEqualCanonicalizing( array_values( array_diff( $all, $some ) ) );
	}
} );
