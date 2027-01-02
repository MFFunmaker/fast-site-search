<?php

/**
 * What a search finds beyond the exact words, with the real tables. How the rules work together is in tests/Searching.
 */

beforeEach( fn () => empty_site() );

/**
 * @param array<string, string> $posts Contents by title.
 *
 * @return array<string, int> IDs by title.
 */
function posts_of( array $posts ): array {
	return array_combine( array_keys( $posts ), array_map( a_post( ... ), array_keys( $posts ), $posts ) );
}

/**
 * Many posts at once, indexed in the background.
 *
 * @param list<string> $titles
 */
function posts_titled( array $titles ): array {
	$ids = array_map( fn ( string $title ) => wp_insert_post( array( 'post_title' => $title, 'post_status' => 'publish' ) ), $titles );
	end_request();

	if ( wp_next_scheduled( 'ikes_fast_site_search_work' ) ) {
		background_work();
	}

	return $ids;
}

it( 'finds a word in another form, unfinished or misspelled', function ( string $search, bool $is_found ) {
	$id = a_post( 'Restored walnut cabinets', 'A biological study of joinery.' );
	a_post( 'Stool', 'Pine.' );

	expect( is_answered( array( 's' => $search ) ) )->toBeTrue()
		->and( found( $search ) )->toBe( $is_found ? array( $id ) : array() );
} )->with( array(
	'as it is'                 => array( 'walnut', true ),
	'singular'                 => array( 'cabinet', true ),
	'another ending'           => array( 'restoring', true ),
	'a related word'           => array( 'biology', true ),
	'unfinished'               => array( 'cabi', true ),
	'two letters'              => array( 'wa', true ),
	'unfinished, not the last' => array( 'cabi nothing', false ),
	'a letter too many'        => array( 'wallnut', true ),
	'a letter missing'         => array( 'walnt', true ),
	'two letters changed over' => array( 'wlanut', true ),
	'two mistakes'             => array( 'cabbinetts', true ),
	'too many mistakes'        => array( 'kabbinattz', false ),
	'the first letter wrong'   => array( 'qalnut', true ),
	'something else'           => array( 'upholstery', false ),
) );

it( 'corrects a short word among many that are nearly as near', function () {
	$titles = array();

	foreach ( array( 'a', 'e', 'i', 'o', 'u', 'y' ) as $vowel ) {
		foreach ( str_split( 'bdgklmnprw' ) as $last ) {
			$titles[] = "s$vowel$last";
		}
	}

	posts_titled( $titles );
	$site = a_post( 'Site' );

	expect( found( 'siet' ) )->toContain( $site );
} );

it( 'does not correct a word to one that no post has any more', function () {
	$walnut = a_post( 'Walnut' );
	$others = posts_titled( array_map( fn ( string $a ) => "wal{$a}ut", str_split( 'abcdefghijklmopqrstuvwyz' ) ) );
	expect( found( 'walxut' ) )->not->toBeEmpty();

	array_map( fn ( int $id ) => wp_delete_post( $id, true ), $others );
	end_request();

	if ( wp_next_scheduled( 'ikes_fast_site_search_work' ) ) {
		background_work();
	}

	expect( found( 'walxut' ) )->toBe( array( $walnut ) );

	// Nor does the index keep anything of a post that is now private.
	wp_update_post( array( 'ID' => $walnut, 'post_status' => 'private' ) );
	end_request();
	expect( found( 'walxut' ) )->toBe( array() )
		->and( found( 'waln' ) )->toBe( array() );
} );

it( 'finds the beginning of a rare word behind many common ones', function () {
	$rare   = a_post( 'Abcrare' );
	$titles = array_map( fn ( int $i ) => 'abc' . strtr( (string) $i, '0123456789', 'defghijklm' ), range( 10, 80 ) );
	posts_titled( array( ...$titles, ...$titles ) );

	expect( found( 'abc', array( 'post__in' => array( $rare ) ) ) )->toBe( array( $rare ) );
} );

it( 'does not take a short word for the beginning of a common one', function () {
	posts_titled( array( ...array_fill( 0, 20, 'Black category' ), ...array_fill( 0, 20, 'Blue catalog' ), ...array_fill( 0, 20, 'White catering' ) ) );
	$cat = a_post( 'A black cat', 'It sleeps all day on the bench by the door.' );

	expect( found( 'black cat' )[0] )->toBe( $cat )
		->and( found( 'cat' )[0] )->toBe( $cat );
} );

it( 'prefers a whole word in a long title to its beginning in a short one', function () {
	[ 'Oaktree' => $tree, 'Solid oak cabinet with brass hinges' => $oak ] = posts_of( array( 'Oaktree' => '', 'Solid oak cabinet with brass hinges' => '' ) );

	expect( found( 'oak' ) )->toBe( array( $oak, $tree ) );
} );

it( 'keeps numbers apart that mean something else', function ( string $search, array $titles ) {
	$posts = posts_of( array( '1.5 inch' => '', '15 inch' => '', '1 inch 5 lb' => '', 'AB-1234' => '', '12/70 shells' => '', 'Shop 2026' => 'https://example.com/2026/post' ) );

	expect( found( $search ) )->toEqualCanonicalizing( array_map( fn ( string $title ) => $posts[ $title ], $titles ) );
} )->with( array(
	'a decimal'                      => array( '1.5', array( '1.5 inch' ) ),
	'a whole number'                 => array( '15', array( '15 inch' ) ),
	'a product code'                 => array( 'ab-1234', array( 'AB-1234' ) ),
	'a product code without hyphen'  => array( 'AB1234', array( 'AB-1234' ) ),
	'part of one'                    => array( '1234', array( 'AB-1234' ) ),
	'a wrong product code'           => array( 'ab1235', array() ),
	'a gauge'                        => array( '12/70', array( '12/70 shells' ) ),
	'a year in an address'           => array( '2026', array( 'Shop 2026' ) ),
	'an address, written in one'     => array( 'examplecom2026post', array() ),
) );

it( 'finds Japanese, Chinese and Thai', function ( string $search, array $titles ) {
	$posts = posts_of( array( '私は猫が好きです' => '', '東京スカイツリーの営業時間' => '', '東京都' => '', '中文搜索引擎' => '', 'สวัสดีครับ' => '' ) );

	expect( found( $search ) )->toEqualCanonicalizing( array_map( fn ( string $title ) => $posts[ $title ], $titles ) );
} )->with( array(
	'one character'                 => array( '猫', array( '私は猫が好きです' ) ),
	'the last character'            => array( '都', array( '東京都' ) ),
	'a character in the middle'     => array( '京', array( '東京スカイツリーの営業時間', '東京都' ) ),
	'a word'                        => array( '搜索', array( '中文搜索引擎' ) ),
	'the end of a long search'      => array( '東京スカイツリーの営業時間', array( '東京スカイツリーの営業時間' ) ),
	'two words without a space'     => array( '東京搜索', array( '東京スカイツリーの営業時間', '東京都', '中文搜索引擎' ) ),
	'Thai'                          => array( 'สวัสดี', array( 'สวัสดีครับ' ) ),
) );

it( 'finds synonyms however they are written', function ( string $search ) {
	$id = a_post( 'Wireless couch' );
	a_post( 'Bench' );
	$synonyms = fn () => array( 'Wi-Fi' => array( 'Wireless' ), 'SOFA' => array( 'Couch' ), 'café' => array( 'couches' ), '1911' => array( 'wireless' ) );

	expect( with_filter( 'ikes_fast_site_search_synonyms', $synonyms, fn () => found( $search ) ) )->toBe( array( $id ) );
} )->with( array( 'wi-fi', 'wifi', 'sofa', 'Sofas', 'cafe', '1911' ) );

it( 'is not led astray by words that nobody has or everybody uses', function () {
	$posts = posts_of( array( 'Brass lamp' => 'For the desk.', 'Dog bed' => '', 'Desk' => '', 'The end' => '' ) );

	expect( found( 'lamp zzyzxq' ) )->toBe( array( $posts['Brass lamp'] ) )
		->and( found( 'the desk' ) )->toEqualCanonicalizing( array( $posts['Brass lamp'], $posts['Desk'] ) )
		->and( found( 'the' ) )->toEqualCanonicalizing( array( $posts['Brass lamp'], $posts['The end'] ) );
} );

it( 'finds in a shop what it has there', function () {
	// Two words that are together only in another category.
	[ $dress, $shoes, $bag ] = posts_titled( array( 'Red dress', 'Red shoes', 'Dress bag' ) );
	$term                    = wp_insert_term( 'Accessories', 'category' )['term_id'];
	wp_set_object_terms( $shoes, array( $term ), 'category' );
	wp_set_object_terms( $bag, array( $term ), 'category' );
	end_request();

	expect( found( 'red dress', array( 'cat' => $term ) ) )->toEqualCanonicalizing( array( $shoes, $bag ) )
		->and( found( 'red dress' )[0] )->toBe( $dress );
} );

it( 'puts what has a word in its name before what has it only in its product number', function () {
	$product = fn ( string $name, string $text, string $sku ) => a_post( $name, $text, array( 'meta_input' => array( '_sku' => $sku ) ) );
	$bag     = $product( 'Down sleeping bag for cold nights', 'Warm.', 'DWN-201' );
	$pad     = $product( 'Sleeping pad', 'Goes under any sleeping bag.', 'BAG-104' );
	$mat     = $product( 'Foam mat', 'For those who have no sleeping bag.', 'BAG-105' );

	expect( found( 'sleeping bag' )[0] )->toBe( $bag )
		->and( found( 'bag' )[0] )->toBe( $bag )
		->and( found( 'BAG-104' )[0] )->toBe( $pad )
		->and( found( 'bag105' )[0] )->toBe( $mat );
} );

it( 'keeps an answer in a persistent cache until something changes', function () {
	$oak  = a_post( 'Oak cabinet' );
	$pine = a_post( 'Pine cabinet' );
	$was  = wp_using_ext_object_cache( true );

	try {
		$search = fn () => found( 'oak cabinet' );
		expect( own_statements( $search ) )->not->toBe( array() )
			->and( own_statements( $search ) )->toHaveCount( 1 )
			->and( $search() )->toBe( array( $oak, $pine ) );

		// Anything that the answer depends on makes it another question.
		expect( with_filter( 'ikes_fast_site_search_weights', fn () => array( 'content' => 1 ), $search ) )->toBe( array() )
			->and( found( 'oak cabinet', array( 'post__in' => array( $pine ) ) ) )->toBe( array( $pine ) )
			->and( found( 'oak cabinet', array( 'posts_per_page' => 1 ) ) )->toBe( array( $oak ) );

		rename_post( $pine, 'Oak cabinet' );
		expect( $search() )->toBe( array( $pine, $oak ) );
		wp_delete_post( $pine, true );
		expect( $search() )->toBe( array( $oak ) );
	} finally {
		wp_using_ext_object_cache( (bool) $was );
	}
} );

it( 'finds a post without a single word where WordPress answers', function () {
	// Without a category and an author there are no words at all.
	$id = a_post( '★★★', more: array( 'post_type' => 'page', 'post_author' => 0 ) );

	expect( $GLOBALS['wpdb']->get_var( "SELECT LENGTH( entry ) FROM {$GLOBALS['wpdb']->prefix}ikes_fast_site_search_" . json_decode( get_option( 'ikes_fast_site_search_index' ) )->live->number . "_posts WHERE post_id = $id" ) )->toBe( '0' )
		->and( found( '★★★' ) )->toBe( array( $id ) );
} );

it( 'asks anew which words are very common, because each site of a network has its own', function () {
	a_post( 'Oak cabinet' );
	a_post( 'Oak' );
	a_post( 'Cabinet' );
	$with    = fn ( array $words ) => with_filter( 'wp_search_stopwords', fn () => $words, fn () => count( found( 'oak cabinet' ) ) );
	$without = $with( array( 'the' ) );

	expect( $with( array( 'oak' ) ) )->toBe( 2 )
		->and( $with( array( 'the' ) ) )->toBe( $without )
		->and( $with( array( 'cabinet' ) ) )->toBe( 2 );
} );
