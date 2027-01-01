<?php

/**
 * Add-ons announce the fields that they add, so that the index follows when one is turned on, changed or turned off.
 */

beforeEach( fn () => empty_site() );

/**
 * Does something on a site with a plugin that adds barcodes.
 *
 * @template T
 *
 * @param Closure(): T $work
 *
 * @return T
 */
function with_barcodes( Closure $work, string $barcode = '4006381333931', array $field = array( 'label' => 'Barcodes', 'weight' => 5 ) ): mixed {
	$add      = fn ( array $fields ) => array_map( fn ( array $of_post ) => array( 'barcodes' => $barcode ) + $of_post, $fields );
	$announce = fn ( array $fields ) => array( 'barcodes' => $field ) + $fields;

	return with_filter( 'ikes_fast_site_search_batch_fields', $add, fn () => with_filter( 'ikes_fast_site_search_added_fields', $announce, $work ) );
}

/**
 * @return list<string> What of add-ons the index that answers searches was made with.
 */
function influences(): array {
	$influences = json_decode( (string) get_option( 'ikes_fast_site_search_index' ), true )['live']['influences'];

	return array_values( array_filter( $influences, fn ( string $influence ) => ! str_starts_with( $influence, 'content:' ) ) );
}

it( 'has what an add-on adds soon after it is turned on, and nothing of it after it is turned off', function () {
	$id = a_post( 'Oak cabinet' );

	with_barcodes(
		function () use ( $id ) {
			do_action( 'activated_plugin', 'ikes-fast-site-search-for-shops/shops.php', false );
			// The old index goes on answering until then.
			expect( is_answered( array( 's' => 'cabinet' ) ) )->toBeTrue()->and( found( '4006381333931' ) )->toBe( array() );

			background_work();
			expect( found( '4006381333931' ) )->toBe( array( $id ) )->and( influences() )->toBe( array( 'barcodes:1' ) );
		}
	);

	new_request();
	do_action( 'deactivated_plugin', 'ikes-fast-site-search-for-shops/shops.php', false );
	background_work();
	expect( found( '4006381333931' ) )->toBe( array() )->and( influences() )->toBe( array() )->and( found( 'cabinet' ) )->toBe( array( $id ) );
} );

it( 'leaves a changed post to the background while an add-on is off for a moment', function () {
	$hidden = a_post( 'Oak cabinet' );
	$with   = fn ( Closure $work ) => with_filter( 'ikes_fast_site_search_post_ids', fn ( array $ids ) => array_diff( $ids, array( $hidden ) ), fn () => with_barcodes( $work ) );
	$with( fn () => hourly_check() );
	expect( found( 'cabinet' ) )->toBe( array() );

	// Without the add-on nobody knows that this one has to stay out.
	rename_post( $hidden, 'Oak cupboard' );
	expect( found( 'cupboard' ) )->toBe( array() )->and( index()->waiting )->toBe( 1 );

	$with( fn () => background_work() );
	expect( found( 'cupboard' ) )->toBe( array() )->and( index()->waiting )->toBe( 0 );
} );

it( 'reads all posts again when an add-on starts to add something else', function () {
	$id = a_post( 'Oak cabinet' );
	with_barcodes( fn () => hourly_check() );
	with_barcodes( fn () => hourly_check(), '96385074' );
	expect( with_barcodes( fn () => found( '96385074' ) ) )->toBe( array() );

	with_barcodes( fn () => hourly_check(), '96385074', array( 'label' => 'Barcodes', 'weight' => 5, 'version' => 2 ) );
	expect( found( '96385074' ) )->toBe( array( $id ) )->and( influences() )->toBe( array( 'barcodes:2' ) );
} );

it( 'needs no new index when only the name or the weight of a field is another one', function () {
	a_post( 'Oak cabinet' );
	with_barcodes( fn () => hourly_check() );
	$option = get_option( 'ikes_fast_site_search_index' );

	with_barcodes( fn () => hourly_check(), '4006381333931', array( 'label' => 'Codes', 'weight' => 9 ) );
	expect( get_option( 'ikes_fast_site_search_index' ) )->toBe( $option );
} );

it( 'ranks by what an add-on says its field is worth, without asking for its name', function () {
	$plain = a_post( 'Walnut shelf' );
	$added = a_post( 'Bench' );
	$text  = fn ( array $fields, array $ids ) => array_replace_recursive( $fields, in_array( $added, $ids, true ) ? array( $added => array( 'woods' => 'Walnut.' ) ) : array() );
	$label = fn () => throw new RuntimeException( 'Its translation is not needed for a search.' );

	$found = fn ( int $weight ) => with_filter( 'ikes_fast_site_search_batch_fields', $text, fn () => with_filter( 'ikes_fast_site_search_added_fields', fn () => array( 'woods' => array( 'label' => $label, 'weight' => $weight ) ), function () {
		hourly_check();
		return found( 'walnut' );
	} ) );

	expect( $found( 8 ) )->toBe( array( $added, $plain ) )
		->and( $found( 1 ) )->toBe( array( $plain, $added ) )
		->and( $found( 0 ) )->toBe( array( $plain ) );
} );

it( 'takes a plain word for no product number in a field of an add-on that has those', function () {
	$bag   = a_post( 'Down sleeping bag for cold nights', 'Warm.' );
	$pad   = a_post( 'Sleeping pad', 'Goes under any sleeping bag.' );
	$codes = fn ( array $fields, array $ids ) => array_replace_recursive( $fields, in_array( $pad, $ids, true ) ? array( $pad => array( 'codes' => 'BAG-104 BAG-105' ) ) : array() );
	$first = fn ( array $field, string $words ) => with_filter( 'ikes_fast_site_search_batch_fields', $codes, fn () => with_filter( 'ikes_fast_site_search_added_fields', fn () => array( 'codes' => $field + array( 'label' => 'Codes', 'weight' => 5 ) ), function () use ( $words ) {
		hourly_check();
		return found( $words )[0];
	} ) );

	expect( $first( array(), 'bag' ) )->toBe( $pad )
		->and( $first( array( 'is_code' => true ), 'bag' ) )->toBe( $bag )
		->and( $first( array( 'is_code' => true ), 'BAG-105' ) )->toBe( $pad );
} );

it( 'does not mind nonsense from an add-on', function ( mixed $nonsense ) {
	$id = a_post( 'Oak cabinet' );

	with_filter(
		'ikes_fast_site_search_added_fields',
		fn () => $nonsense,
		function () use ( $id ) {
			hourly_check();
			$option = get_option( 'ikes_fast_site_search_index' );
			hourly_check();

			// Or a new index would be made every hour.
			expect( get_option( 'ikes_fast_site_search_index' ) )->toBe( $option )->and( found( 'oak' ) )->toBe( array( $id ) );
		}
	);
} )->with( array(
	'nothing'            => array( null ),
	'a name alone'       => array( array( 'barcodes' ) ),
	'names of our own'   => array( array( 'title' => array( 'weight' => 0 ), 'meta:_sku' => array( 'weight' => 0 ), 'taxonomy:category' => array(), '*' => array( 'weight' => 0 ), '' => array() ) ),
	'broken text'        => array( array( "bar\xffcodes" => array( 'label' => 'Barcodes' ) ) ),
	'other values'       => array( array( 'barcodes' => array( 'label' => array(), 'weight' => 'much', 'version' => array() ), 5 => array( 'weight' => INF ), 'sizes' => array( 'weight' => -3 ) ) ),
) );

it( 'leaves no work behind when it is turned off itself', function () {
	do_action( 'deactivate_ikes-fast-site-search/ikes-fast-site-search.php', false );
	do_action( 'deactivated_plugin', 'ikes-fast-site-search/ikes-fast-site-search.php', false );

	expect( wp_next_scheduled( 'ikes_fast_site_search_work' ) )->toBeFalse()->and( wp_next_scheduled( 'ikes_fast_site_search_check' ) )->toBeFalse();
} );
