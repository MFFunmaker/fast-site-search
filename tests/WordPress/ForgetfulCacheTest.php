<?php

/**
 * On a site with Redis or the like, WordPress works with this cache while a post is printed. No block or shortcode should
 * notice that, and nothing of what they put into it should get into the real one.
 */

use IkesFastSiteSearch\Indexing\Infrastructure\ForgetfulCache;

/**
 * What a site has in its cache already.
 */
function a_filled_cache(): WP_Object_Cache {
	$cache = new WP_Object_Cache();
	// When the tests themselves run with Redis, something can be left there.
	$cache->flush();
	$cache->set_multiple( array( 'wood' => 'Oak', 'price' => 96, 'none' => false, 'gone' => 'Elm', 'also gone' => 'Ash', 'bench' => (object) array( 'wood' => 'Oak' ) ) );
	$cache->set( 'wood', 'Walnut', 'team' );

	return $cache;
}

/**
 * Uses a cache in every way that WordPress has for it.
 *
 * @return list<mixed> All that it answers.
 */
function answers_of( object $cache ): array {
	$here                       = $GLOBALS['wp_object_cache'];
	$GLOBALS['wp_object_cache'] = $cache;
	$answers                    = array();
	$ask                        = function ( string $key, string $group = '' ) use ( &$answers ): mixed {
		$answers[] = array( $value = wp_cache_get( $key, $group, false, $is_there ), $is_there );
		return $value;
	};

	try {
		array_map( $ask, array( 'wood', 'price', 'none', 'nothing' ) );
		$ask( 'wood', 'team' );
		$ask( 'wood', 'default' );

		$answers[] = array( wp_cache_add( 'wood', 'Pine' ), wp_cache_add( 'new', 'Pine' ), wp_cache_add( 'new', 'Fir' ), wp_cache_add( 'none', 'Fir' ) );
		$answers[] = array( wp_cache_replace( 'wood', 'Maple' ), wp_cache_replace( 'nothing', 'Maple' ), wp_cache_replace( 'new', 'Maple' ) );
		array_map( $ask, array( 'wood', 'new', 'nothing', 'none' ) );

		$answers[] = array( wp_cache_set( 'wood', false ), wp_cache_set( 'wood', 'Teak', 'team' ) );
		$ask( 'wood' );
		$ask( 'wood', 'team' );

		$answers[] = array( wp_cache_incr( 'price' ), wp_cache_incr( 'price', 3 ), wp_cache_decr( 'price', 2 ), wp_cache_decr( 'price', 1000 ), wp_cache_incr( 'nothing' ), wp_cache_decr( 'nothing' ) );
		$ask( 'price' );

		$answers[] = wp_cache_set_multiple( array( 'a' => 1, 'b' => null ) );
		$answers[] = wp_cache_add_multiple( array( 'a' => 2, 'c' => 3 ) );
		$answers[] = wp_cache_get_multiple( array( 'a', 'b', 'c', 'gone', 'nothing' ) );

		$answers[] = array( wp_cache_delete( 'gone' ), wp_cache_delete( 'gone' ), wp_cache_delete( 'new' ), wp_cache_delete( 'nothing' ) );
		$answers[] = wp_cache_delete_multiple( array( 'also gone', 'a', 'nothing' ) );
		array_map( $ask, array( 'gone', 'new', 'also gone', 'a', 'c' ) );

		// Whoever changes an object later doesn't change the cache.
		$table = (object) array( 'wood' => 'Birch' );
		wp_cache_set( 'table', $table );
		$table->wood = $ask( 'table' )->wood = $ask( 'bench' )->wood = 'Balsa';
		$ask( 'table' );
		$ask( 'bench' );
	} finally {
		$GLOBALS['wp_object_cache'] = $here;
	}

	return $answers;
}

it( 'answers like the cache that it takes the place of', function () {
	expect( answers_of( new ForgetfulCache( a_filled_cache() ) ) )->toEqual( answers_of( a_filled_cache() ) );
} )->skip( fn () => (bool) wp_using_ext_object_cache(), 'Redis counts below zero, and WordPress does not.' );

it( 'keeps everything new, deleted, or flushed to itself without touching the real cache', function () {
	$real  = a_filled_cache();
	$cache = new ForgetfulCache( $real );
	answers_of( $cache );
	$cache->flush_group( 'team' );
	$cache->flush();
	$cache->cas( 'token', 'wood', 'Pine' );
	$cache->append( 'wood', '2' );

	expect( $real->cache )->toEqual( a_filled_cache()->cache );
} );

it( 'has the other methods of the real one, and its counters by any name', function () {
	$real  = a_filled_cache();
	$cache = new ForgetfulCache( $real );

	expect( $cache->increment( 'price', 4 ) )->toBe( 100 )->and( $cache->decrement( 'price', 1 ) )->toBe( 99 )->and( $real->get( 'price' ) )->toBe( 96 );

	$cache->add_global_groups( 'woods' );
	expect( wp_json_encode( $real->global_groups ) )->toContain( '"woods"' );
} );

it( 'has other values for each site of a network', function () {
	$cache = new ForgetfulCache( a_filled_cache() );
	$cache->set( 'chair', 'Oak' );
	$GLOBALS['blog_id'] = 2;

	try {
		expect( $cache->get( 'chair' ) )->toBeFalse();
	} finally {
		$GLOBALS['blog_id'] = 1;
	}

	expect( $cache->get( 'chair' ) )->toBe( 'Oak' );
} );
