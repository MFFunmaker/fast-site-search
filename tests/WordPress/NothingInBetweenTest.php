<?php

/**
 * What a search may give away between the moment somebody saves a post and the work in the background, and where only a part
 * of a post is kept from visitors.
 */

beforeEach( fn () => empty_site() );

it( 'looks at nothing but the title of a post for members that waits to be read, also in quotes', function () {
	with_filter(
		'ikes_fast_site_search_members_only',
		// Like a rule for one category.
		fn ( array $members_only, array $post_ids ) => array_filter( $post_ids, fn ( int $id ) => get_the_title( $id ) === 'Handbook' ),
		function () {
			set_current_screen( 'post' );

			try {
				$handbook = a_post( 'Handbook', 'The code is zanzibar.' );
			} finally {
				unset( $GLOBALS['current_screen'] );
			}

			expect( wp_next_scheduled( 'ikes_fast_site_search_work' ) )->not->toBeFalse()
				->and( found( '"code is zanzibar"' ) )->toBe( array() )
				->and( found( 'handbook -zanzibar' ) )->toBe( array( $handbook ) );

			background_work();
			expect( found( '"code is zanzibar"' ) )->toBe( array() )->and( found( 'zanzibar' ) )->toBe( array() );
		}
	);
} );

it( 'has nothing of the text of a saved post until the background work, because its rule may come later', function () {
	$protected = array();

	with_filter(
		'ikes_fast_site_search_members_only',
		function ( array $members_only, array $post_ids ) use ( &$protected ) {
			return array_intersect( $post_ids, $protected );
		},
		function () use ( &$protected ) {
			$handbook = a_post( 'Handbook', 'The code is zanzibar.' );
			$news     = a_post( 'News', 'The fair is open.' );
			expect( found( 'zanzibar' ) )->toBe( array() )->and( found( 'handbook' ) )->toBe( array( $handbook ) );

			$protected = array( $handbook );
			background_work();
			expect( found( 'zanzibar' ) )->toBe( array() )->and( found( 'fair' ) )->toBe( array( $news ) );
		}
	);
} );

it( 'keeps out at once what a shortcode or block may keep from visitors', function ( string $content ) {
	add_shortcode( 'members_note', fn ( array $settings ) => is_user_logged_in() ? $settings['text'] : '' );
	register_block_type( 'acf/members-box', array( 'render_callback' => fn () => is_user_logged_in() ? 'The code is zanzibar.' : '' ) );
	register_block_type( 'acf/contact-form', array( 'render_callback' => fn () => is_user_logged_in() ? 'The code is zanzibar.' : '' ) );

	try {
		$id = a_post( 'Handbook', "<p>For everybody.</p>$content" );
		expect( found( 'zanzibar' ) )->toBe( array() )->and( found( 'handbook' ) )->toBe( array( $id ) );

		run_events();
		expect( found( 'zanzibar' ) )->toBe( array() )->and( found( 'everybody' ) )->toBe( array( $id ) );
	} finally {
		remove_shortcode( 'members_note' );
		unregister_block_type( 'acf/members-box' );
		unregister_block_type( 'acf/contact-form' );
	}
} )->with( array(
	'a shortcode without an end'      => array( '[members_note text="The code is zanzibar."]' ),
	'a block of ACF'                  => array( '<!-- wp:acf/members-box {"name":"acf/members-box","data":{"text":"The code is zanzibar."}} /-->' ),
	'one that is not printed'         => array( '<!-- wp:acf/contact-form {"name":"acf/contact-form","data":{"text":"The code is zanzibar."}} /-->' ),
	'one of a plugin that is now off' => array( '<!-- wp:acf/gone {"name":"acf/gone","data":{"text":"The code is zanzibar."}} /-->' ),
) );

it( 'keeps out what a shortcode hides by sending visitors elsewhere', function () {
	add_shortcode(
		'members_note',
		function ( array $settings ): string {
			if ( ! is_user_logged_in() ) {
				wp_safe_redirect( wp_login_url() );
			}

			return $settings['text'];
		}
	);

	try {
		a_post( 'Handbook', 'For everybody. [members_note text="The code is zanzibar."]' );
		expect( found( 'zanzibar' ) )->toBe( array() )
			->and( implode( warnings_of( background_work( ... ), E_USER_NOTICE ) ) )->toContain( "wp_redirect doesn't work" )
			->and( found( 'zanzibar' ) )->toBe( array() );
	} finally {
		remove_shortcode( 'members_note' );
	}
} );

it( 'finds no post with a password by its text for somebody who is logged in', function () {
	a_post( 'Handbook', 'The code is zanzibar.', array( 'post_password' => 'x' ) );
	wp_set_current_user( wp_insert_user( array( 'user_login' => 'reader', 'user_pass' => 'x', 'role' => 'subscriber' ) ) );

	expect( found( '"code is zanzibar"' ) )->toBe( array() )->and( found( 'zanzibar' ) )->toBe( array() )
		// Code that asks for these posts gets them, as without the plugin.
		->and( found( '"code is zanzibar"', array( 'has_password' => true ) ) )->toHaveCount( 1 );
} );

it( 'has nothing of the text of a post for which another plugin asks for a password', function () {
	with_filter(
		'post_password_required',
		fn ( bool $is_required, WP_Post $post ) => $is_required || ( $post->post_title === 'Handbook' && ! is_user_logged_in() ),
		function () {
			$handbook = a_post( 'Handbook', 'The code is zanzibar.' );
			expect( found( 'zanzibar' ) )->toBe( array() )->and( found( 'handbook' ) )->toBe( array( $handbook ) );
		}
	);
} );
