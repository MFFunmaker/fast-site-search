<?php

/**
 * What a reader sees of a post is in the index, and nothing else.
 */

use IkesFastSiteSearch\Indexing\Infrastructure\PostText;

it( 'takes from HTML the words that a reader sees', function ( string $html, string $text ) {
	$found = ( new PostText( array( 'gallery', 'et_pb_cta', 'vc_custom_heading', 'odd~name', 'box' ) ) )->of( $html );

	expect( trim( preg_replace( '/\s+/u', ' ', $found ) ) )->toBe( $text );
} )->with( array(
	'plain text'                             => array( 'Oak & walnut < pine', 'Oak & walnut < pine' ),
	'a word that is partly bold'             => array( 'wal<em>nut</em> <b>W</b>alnut 10<sup>th</sup>', 'walnut Walnut 10th' ),
	'paragraphs'                             => array( '<p>Oak</p><p>Walnut</p>', 'Oak Walnut' ),
	'cells of a table'                       => array( '<td>Oak</td><td>Walnut</td>', 'Oak Walnut' ),
	'a line break'                           => array( 'Oak<br>Walnut<br/>Pine', 'Oak Walnut Pine' ),
	'a tag that only starts like an inline'  => array( 'Oak<article>Walnut</article><b-card>Pine</b-card>', 'Oak Walnut Pine' ),
	'scripts and styles'                     => array( 'Oak<script>let walnut;</script><style>.pine{}</style><SCRIPT type="a>b">x</SCRIPT >', 'Oak' ),
	'comments'                               => array( 'Oak <!-- walnut <b>pine</b> --> elm', 'Oak elm' ),
	'an attribute with a tag in it'          => array( '<a title="1 > 2 <b>" href="#">Oak</a>', 'Oak' ),
	'entities'                               => array( 'Oak&nbsp;cabinet &amp; Caf&eacute; Smith&#8217;s', 'Oak cabinet & Café Smith’s' ),
	'a tag that never ends'                  => array( 'Oak <a href="walnut', 'Oak <a href="walnut' ),
	'less than'                              => array( 'If 3 < 5 then <em>oak</em>', 'If 3 < 5 then oak' ),
	'a shortcode around text'                => array( '[box color="red"]Oak[/box]', 'Oak' ),
	'a shortcode without text'               => array( 'Oak [gallery ids="1,2,3"] walnut', 'Oak walnut' ),
	'text in a page builder\'s shortcode'    => array( '[et_pb_cta title="Walnut Cabinet" button_text="Buy" url="/x"]Oak[/et_pb_cta]', 'Walnut Cabinet Buy Oak' ),
	'text in another page builder\'s'        => array( "[vc_custom_heading text='Walnut' el_class='pine']", 'Walnut' ),
	'brackets that are no shortcode'         => array( 'He wrote "teh" [sic] twice [1]', 'He wrote "teh" [sic] twice [1]' ),
	'a shortcode with a name like a pattern' => array( 'Oak [odd~name] walnut [gallery]', 'Oak walnut' ),
	'blocks'                                 => array( '<!-- wp:paragraph {"dropCap":true} --><p>Oak</p><!-- /wp:paragraph --><!-- wp:acme/latest {"kind":"walnut"} /-->', 'Oak' ),
	'what is entered into a block of ACF'    => array( '<!-- wp:acf/hero {"name":"acf/hero","data":{"headline":"Walnut Cabinet","_headline":"field_1","image":"77","body":"<p>Oak</p><p>top</p>"},"mode":"preview"} /-->Elm', 'Elm' ),
) );

it( 'reads very long texts', function () {
	// PCRE gives up on some of these when an expression is careless.
	$text = new PostText( array( 'gallery' ) );
	$long = str_repeat( '<p class="a">Oak <b>wal</b>nut "quoted [gallery ids="1"]</p>', 20_000 );

	expect( substr_count( $text->of( $long ), 'walnut' ) )->toBe( 20_000 )
		->and( strlen( $text->of( '<a ' . str_repeat( 'x="', 200_000 ) ) ) )->toBeGreaterThan( 0 )
		->and( strlen( $text->of( str_repeat( '<', 200_000 ) . str_repeat( '[gallery ', 50_000 ) ) ) )->toBeGreaterThan( 0 )
		->and( preg_last_error() )->toBe( PREG_NO_ERROR );
} );

it( 'takes twice as long for twice the text, whatever is in it', function ( string $again, string $end ) {
	$text  = new PostText( array( 'gallery' ) );
	$start = hrtime( true ) / 1e9;
	$text->of( str_repeat( $again, 100_000 ) . $end );

	// Otherwise it takes minutes.
	expect( hrtime( true ) / 1e9 - $start )->toBeLessThan( 2 );
} )->with( array(
	'shortcodes that end in quotes only' => array( '[gallery ', '" ] "' ),
	'tags that end in quotes only'       => array( '<a ', '" > "' ),
	'tags with quotes of both kinds'     => array( '<a "\'', '" > \'' ),
	'shortcodes with both kinds'         => array( '[gallery "\' ', '" ] \'' ),
	'scripts that never end'             => array( '<script ', '" > "' ),
	'comments that never end'            => array( '<!-- ', '' ),
) );

describe( 'a post', function () {
	beforeEach( fn () => empty_site() );

	it( 'is found by everything that belongs to it', function ( Closure $give, string $search ) {
		$id = a_post( 'Bench' );
		a_post( 'Stool' );
		$give( $id );
		end_request();

		if ( wp_next_scheduled( 'ikes_fast_site_search_work' ) ) {
			background_work();
		}

		expect( found( $search ) )->toBe( array( $id ) );
	} )->with( array(
		'its excerpt'                => array( fn ( int $id ) => wp_update_post( array( 'ID' => $id, 'post_excerpt' => 'Shaker' ) ), 'shaker' ),
		'its tag'                    => array( fn ( int $id ) => wp_set_post_tags( $id, 'Shaker & Co' ), 'shaker' ),
		'its product code'           => array( fn ( int $id ) => update_post_meta( $id, '_sku', 'AB-1234' ), 'ab1234' ),
		'one of two product codes'   => array( fn ( int $id ) => array( add_post_meta( $id, '_sku', 'KX9041' ), add_post_meta( $id, '_sku', 'KX9042' ) ), 'kx9042' ),
		'its author'                 => array( fn ( int $id ) => wp_update_post( array( 'ID' => $id, 'post_author' => wp_insert_user( array( 'user_login' => 'ondine', 'user_pass' => 'x', 'display_name' => 'Ondine D&#8217;Arcy' ) ) ) ), "d'arcy" ),
	) );

	it( 'gives a field that another plugin adds', function () {
		$add  = fn ( array $fields, int $id ) => $fields + array( 'sizes' => '<li>Queen</li><li>King</li>', 'price' => 5 );
		$more = fn ( array $fields, array $ids ) => array_map( fn ( array $of_post ) => $of_post + array( 'maker' => 'Thonet' ), $fields );

		[ $id ] = with_filter( 'ikes_fast_site_search_fields', $add, fn () => with_filter( 'ikes_fast_site_search_batch_fields', $more, fn () => array( a_post( 'Bed' ) ) ) );

		expect( found( 'king' ) )->toBe( array( $id ) )
			->and( found( 'thonet' ) )->toBe( array( $id ) )
			->and( found( 'queenking' ) )->toBe( array() );
	} );

	it( 'is not found by data that is only for programs', function () {
		$id = a_post( 'Bench' );
		update_post_meta( $id, '_sku', array( 'walnut' => 'maple' ) );
		end_request();

		expect( found( 'maple' ) )->toBe( array() );
	} );

	it( 'may have a custom field with the longest name that WordPress allows', function () {
		$key = str_repeat( 'k', 255 );
		$id  = with_filter(
			'ikes_fast_site_search_meta_keys',
			fn () => array( $key ),
			function () use ( $key ) {
				hourly_check();
				$id = a_post( 'Bench' );
				update_post_meta( $id, $key, 'maple' );
				end_request();
				expect( index()->failures )->toBe( array() );

				return $id;
			}
		);

		expect( found( 'maple' ) )->toBe( array( $id ) );
	} );

	it( 'may have a field whose name is a number', function () {
		$id = with_filter( 'ikes_fast_site_search_fields', fn ( array $fields ) => $fields + array( 7 => 'maple', 12 => 'cherry' ), fn () => a_post( 'Bench' ) );

		expect( found( 'maple' ) )->toBe( array( $id ) )
			->and( found( 'cherry' ) )->toBe( array( $id ) );
	} );
} );
