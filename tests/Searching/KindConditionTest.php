<?php

use IkesFastSiteSearch\Searching\Infrastructure\KindCondition;

it( 'tells which kinds of post meet a condition', function ( string $sql, ?bool $post, ?bool $page, bool $is_complete ) {
	$condition = KindCondition::of( $sql, 'wp_posts' );

	expect( $condition->allows( 'post', 'publish' ) )->toBe( $post )
		->and( $condition->allows( 'page', 'publish' ) )->toBe( $page )
		->and( $condition->others() === array() )->toBe( $is_complete );
} )->with( array(
	'one type'                       => array( "1 = 1 AND wp_posts.post_type = 'post'", true, false, true ),
	'several types'                  => array( "wp_posts.post_type IN ('post', 'page')", true, true, true ),
	'not a type'                     => array( "wp_posts.post_type NOT IN ('page')", true, false, true ),
	'not equal'                      => array( "wp_posts.post_type <> 'page'", true, false, true ),
	'without the table'              => array( "post_type = 'post'", true, false, true ),
	'in backticks'                   => array( "`wp_posts`.`post_type` = 'post'", true, false, true ),
	'in capitals'                    => array( "wp_posts.post_type = 'POST'", true, false, true ),
	'as WordPress writes it'         => array( " 1 = 1 AND ((wp_posts.post_type = 'post' AND (wp_posts.post_status = 'publish' OR wp_posts.post_status = 'acf-disabled')) OR (wp_posts.post_type = 'page' AND (wp_posts.post_status = 'private')))", true, false, true ),
	'another column of another table' => array( "wp_other.post_type = 'post'", null, null, false ),
	'an author'                      => array( "wp_posts.post_author = 5 AND wp_posts.post_type = 'post'", null, false, false ),
	'an author or a type'            => array( "wp_posts.post_author = 5 OR wp_posts.post_type = 'post'", true, null, false ),
	'not both'                       => array( "NOT ( wp_posts.post_type = 'post' AND wp_posts.post_status = 'publish' )", false, true, true ),
	'a password'                     => array( "wp_posts.post_password = ''", true, true, true ),
	'some password'                  => array( "wp_posts.post_password <> ''", false, false, true ),
	'never'                          => array( '0 = 1', false, false, true ),
	'dates with BETWEEN and AND'     => array( "wp_posts.post_date BETWEEN '2020' AND '2021' AND wp_posts.post_type = 'post'", null, false, false ),
	'BETWEEN with functions'         => array( "1 = 1 AND wp_posts.post_date BETWEEN DATE_SUB(NOW(), INTERVAL 7 DAY) AND NOW() AND wp_posts.post_type = 'post'", null, false, false ),
	'CASE WHEN with AND'             => array( "CASE WHEN wp_posts.post_author = 1 AND wp_posts.menu_order = 0 THEN 1 ELSE 0 END = 1 AND wp_posts.post_type = 'post'", null, false, false ),
	'MySQL || operator'              => array( "wp_posts.post_type = 'post' AND wp_posts.post_author = 5 || wp_posts.post_type = 'page'", null, null, false ),
	'MySQL XOR operator'             => array( "wp_posts.post_type = 'post' AND wp_posts.post_author = 5 XOR 1 = 1", null, null, false ),
	'leading-zero numeric literal'   => array( "1 = 01 AND wp_posts.post_type = 'post'", true, false, true ),
	'number compared to empty text'  => array( "0 = '' AND wp_posts.post_type = 'post'", null, false, false ),
	'empty SQL'                      => array( '', null, null, true ),
	'a subquery with its own types'  => array( "wp_posts.ID IN ( SELECT ID FROM x WHERE post_type = 'page' OR 1 = 1 ) AND wp_posts.post_type = 'post'", null, false, false ),
	'a sum in parentheses'           => array( "( wp_posts.menu_order + 1 ) > 5 AND wp_posts.post_type = 'post'", null, false, false ),
	'words that look like SQL'       => array( "wp_posts.post_title = 'x\\' OR wp_posts.post_type = \\'page' AND wp_posts.post_type = 'post'", null, false, false ),
	'doubled quotes'                 => array( "wp_posts.post_title = 'it''s OR 1' AND wp_posts.post_type = 'post'", null, false, false ),
	'a type compared with LIKE'      => array( "wp_posts.post_type LIKE 'po%'", null, null, false ),
	'a type compared with a column'  => array( 'wp_posts.post_type = wp_posts.post_status', null, null, false ),
	'types from a subquery'          => array( 'wp_posts.post_type IN ( SELECT name FROM types )', null, null, false ),
	'something that is no condition' => array( "wp_posts.post_type = 'post' ) OR ( 1 = 1", null, null, false ),
) );

it( 'gives the conditions that are about something else', function ( string $sql, array $others ) {
	$found = KindCondition::of( $sql, 'wp_posts' )->others();
	expect( array_values( $found ) )->toBe( $others );

	foreach ( $found as $at => $condition ) {
		expect( substr( $sql, $at, strlen( $condition ) ) )->toBe( $condition );
	}
} )->with( array(
	'none'                 => array( "1 = 1 AND wp_posts.post_type = 'post'", array() ),
	'one'                  => array( "1 = 1 AND wp_posts.post_author IN (5) AND wp_posts.post_type = 'post'", array( 'wp_posts.post_author IN (5)' ) ),
	'as they are written'  => array( "( a.b=1  OR CAST(c.d AS CHAR) = 'AND  )' ) AND wp_posts.post_type = 'post' AND NOT f(x)", array( "( a.b=1  OR CAST(c.d AS CHAR) = 'AND  )' )", 'NOT f(x)' ) ),
	'mixed in parentheses' => array( "( wp_posts.post_type = 'post' AND a.b = 1 ) AND ( wp_posts.post_status = 'publish' )", array( "( wp_posts.post_type = 'post' AND a.b = 1 )" ) ),
	'with OR'              => array( "wp_posts.post_type = 'post' AND a.b = 1 OR a.c = 2", array( "wp_posts.post_type = 'post' AND a.b = 1 OR a.c = 2" ) ),
	'BETWEEN functions'    => array( "1 = 1 AND wp_posts.post_date BETWEEN DATE_SUB(NOW(), INTERVAL 7 DAY) AND NOW() AND wp_posts.post_type = 'post'", array( 'wp_posts.post_date BETWEEN DATE_SUB(NOW(), INTERVAL 7 DAY) AND NOW()' ) ),
	'CASE WHEN with AND'   => array( "CASE WHEN wp_posts.post_author = 1 AND wp_posts.menu_order = 0 THEN 1 ELSE 0 END = 1 AND wp_posts.post_type = 'post'", array( 'CASE WHEN wp_posts.post_author = 1 AND wp_posts.menu_order = 0 THEN 1 ELSE 0 END = 1' ) ),
	'block comment'        => array( "1 = 1 AND /* check type AND status */ wp_posts.post_author = 1 AND wp_posts.post_type = 'post'", array( '/* check type AND status */ wp_posts.post_author = 1' ) ),
	'with a wrong end'     => array( 'a.b = 1 ) AND a.c = 2', array( 'a.b = 1 ) AND a.c = 2' ) ),
) );

it( 'needs little memory for a long list of posts', function () {
	// Taking such a list apart number by number took more memory than many sites have.
	$ids = implode( ', ', range( 100_001, 200_000 ) );
	$sql = "wp_posts.ID IN ($ids) AND wp_posts.post_type = 'post'";

	memory_reset_peak_usage();
	$before    = memory_get_usage();
	$condition = KindCondition::of( $sql, 'wp_posts' );

	expect( $condition->allows( 'page', 'publish' ) )->toBeFalse()
		->and( $condition->others() )->toBe( array( "wp_posts.ID IN ($ids)" ) )
		->and( memory_get_peak_usage() - $before )->toBeLessThan( 5_000_000 );
} );

it( 'never says no when the database would say yes', function () {
	// Random conditions, worked out in PHP with three outcomes each of the unknown parts could have.
	mt_srand( 11 );
	$make = function ( int $depth ) use ( &$make ): array {
		if ( $depth === 0 || mt_rand( 0, 3 ) === 0 ) {
			return match ( mt_rand( 0, 3 ) ) {
				0 => array( "wp_posts.post_type = 'post'", fn ( string $type, bool $x ) => $type === 'post' ),
				1 => array( "wp_posts.post_type NOT IN ('post','news')", fn ( string $type, bool $x ) => $type === 'page' ),
				2 => array( "wp_posts.post_status != 'publish'", fn ( string $type, bool $x ) => false ),
				3 => array( 'wp_posts.post_author IN (1,2)', fn ( string $type, bool $x ) => $x ),
			};
		}

		[ $a_sql, $a ] = $make( $depth - 1 );
		[ $b_sql, $b ] = $make( $depth - 1 );

		return match ( mt_rand( 0, 2 ) ) {
			0 => array( "( $a_sql AND $b_sql )", fn ( string $type, bool $x ) => $a( $type, $x ) && $b( $type, $x ) ),
			1 => array( "( $a_sql OR $b_sql )", fn ( string $type, bool $x ) => $a( $type, $x ) || $b( $type, $x ) ),
			2 => array( "NOT ( $a_sql )", fn ( string $type, bool $x ) => ! $a( $type, $x ) ),
		};
	};

	for ( $i = 0; $i < 500; $i++ ) {
		[ $sql, $is_met ] = $make( 4 );
		$condition        = KindCondition::of( $sql, 'wp_posts' );

		foreach ( array( 'post', 'page', 'news' ) as $type ) {
			$answer   = $condition->allows( $type, 'publish' );
			$possible = array( $is_met( $type, true ), $is_met( $type, false ) );

			if ( $answer !== null && $possible !== array( $answer, $answer ) ) {
				throw new Exception( "$type: $sql" );
			}

			if ( ! $condition->others() && $answer === null ) {
				throw new Exception( "It should know: $sql" );
			}
		}
	}

	expect( $i )->toBe( 500 );
} );

it( 'checks allowed type/status coverage in O(|AST|) and memoizes parsed conditions', function () {
	$wp_where = " 1 = 1 AND ((wp_posts.post_type = 'post' AND (wp_posts.post_status = 'publish')) OR (wp_posts.post_type = 'page' AND (wp_posts.post_status = 'publish')) OR (wp_posts.post_type = 'product' AND (wp_posts.post_status = 'publish')))";
	$first    = KindCondition::of( $wp_where, 'wp_posts' );
	$second   = KindCondition::of( $wp_where, 'wp_posts' );

	expect( $second )->toBe( $first )
		->and( $first->allows_only( array( 'post' => true, 'page' => true, 'product' => true ), array( 'publish' => true ) ) )->toBeTrue()
		->and( $first->allows_only( array( 'post' => true, 'page' => true ), array( 'publish' => true ) ) )->toBeFalse()
		->and( $first->allows_only( array( 'post' => true, 'page' => true, 'product' => true ), array( 'draft' => true ) ) )->toBeFalse()
		->and( implode( ' AND ', $first->kinds_sql() ) )->toContain( "wp_posts.post_type = 'product'" );

	// Negations, unconstrained statuses, and unknown OR branches must soundly fall back (return false).
	$negated      = KindCondition::of( "1 = 1 AND wp_posts.post_type != 'revision' AND wp_posts.post_status = 'publish'", 'wp_posts' );
	$no_status    = KindCondition::of( "1 = 1 AND wp_posts.post_type = 'post'", 'wp_posts' );
	$unknown_or   = KindCondition::of( "1 = 1 AND (wp_posts.post_author = 5 OR (wp_posts.post_type = 'post' AND wp_posts.post_status = 'publish'))", 'wp_posts' );
	$unknown_and  = KindCondition::of( "1 = 1 AND wp_posts.post_author = 5 AND wp_posts.post_type = 'post' AND wp_posts.post_status = 'publish'", 'wp_posts' );

	expect( $negated->allows_only( array( 'post' => true ), array( 'publish' => true ) ) )->toBeFalse()
		->and( $no_status->allows_only( array( 'post' => true ), array( 'publish' => true ) ) )->toBeFalse()
		->and( $unknown_or->allows_only( array( 'post' => true ), array( 'publish' => true ) ) )->toBeFalse()
		->and( $unknown_and->allows_only( array( 'post' => true ), array( 'publish' => true ) ) )->toBeTrue();
} );
