<?php

/**
 * The checkbox "Leave this out of the search", in every form that WordPress has for a post.
 */

use IkesFastSiteSearch\Searching\Infrastructure\PostsLeftOut;

const LEFT_OUT = 'ikes_fast_site_search_left_out';

beforeEach( function () {
	// In the theme and plugins of a site this happens before a request, and here the plugin starts anew in the middle of one.
	register_post_type( 'oak_note', array( 'public' => true, 'show_in_rest' => true, 'exclude_from_search' => true, 'label' => 'Notes' ) );
	empty_site();
	open_screen( 'edit-post' );
	wp_set_current_user( 1 );
} );

afterEach( function () {
	unregister_post_type( 'oak_note' );
	unset( $GLOBALS['current_screen'], $GLOBALS['wp_rest_server'], $GLOBALS['wp_scripts'], $GLOBALS['wp_list_table'], $GLOBALS['post'] );
	$_POST    = array();
	$_REQUEST = array();
	wp_set_current_user( 0 );
} );

/**
 * A screen of the admin, in a request of its own.
 */
function open_screen( string $name ): void {
	set_current_screen( $name );
	new_request();
}

/**
 * What somebody finds on the site itself, where nobody is in the admin.
 *
 * @param array<string, mixed> $more
 *
 * @return list<int>
 */
function found_by_visitor( string $search, array $more = array() ): array {
	unset( $GLOBALS['current_screen'] );
	wp_set_current_user( 0 );
	end_request();

	return found( $search, $more );
}

function an_author( string $name ): int {
	return wp_insert_user( array( 'user_login' => $name, 'user_pass' => 'x', 'user_email' => "$name@example.test", 'role' => 'author' ) );
}

function is_left_out( int $post_id ): bool {
	return metadata_exists( 'post', $post_id, PostsLeftOut::SINGLE );
}

/**
 * What the block editor asks for.
 *
 * @param array<string, mixed>|null $data
 */
function rest( string $method, string $path, ?array $data = null ): WP_REST_Response {
	$GLOBALS['wp_rest_server'] = null;
	$request                   = new WP_REST_Request( $method, "/wp/v2/$path" );

	if ( $data === null ) {
		$request->set_query_params( array( 'context' => 'edit' ) );
	} else {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $data ) );
	}

	$response = rest_do_request( $request );
	// WordPress leaves this one of its own for the rest of the request.
	remove_all_filters( 'post_password_required' );

	return $response;
}

function printed( Closure $work ): string {
	ob_start();
	$work();

	return (string) ob_get_clean();
}

/**
 * What a browser sends of the fields that the plugin has printed, and the number that WordPress has in quick edit. An unchecked
 * checkbox isn't among it.
 *
 * @return array<string, string>
 */
function fields_in( string $html ): array {
	$tags   = new WP_HTML_Tag_Processor( $html );
	$fields = array();

	while ( $tags->next_tag( 'input' ) ) {
		$name = (string) $tags->get_attribute( 'name' );

		if ( preg_match( '/^(ikes_fast_site_search|_inline_edit$)/', $name ) && ( $tags->get_attribute( 'type' ) !== 'checkbox' || $tags->get_attribute( 'checked' ) !== null ) ) {
			$fields[ $name ] = (string) $tags->get_attribute( 'value' );
		}
	}

	return $fields;
}

/**
 * The box with the button "Publish", as the classic editor prints it.
 */
function publish_box( int $post_id ): string {
	return printed( fn () => do_action( 'post_submitbox_misc_actions', get_post( $post_id ) ) );
}

/**
 * The forms for quick edit and bulk edit, which are below a list.
 */
function forms_below_list( string $type = 'post' ): string {
	$GLOBALS['wp_list_table'] = _get_list_table( 'WP_Posts_List_Table', array( 'screen' => "edit-$type" ) );
	$GLOBALS['post']          = get_posts( array( 'post_type' => $type ) )[0];

	return printed( fn () => $GLOBALS['wp_list_table']->inline_edit() );
}

/**
 * Sends a form with a post, as the classic editor does, and quick edit without the "_wpnonce".
 *
 * @param array<string, mixed> $fields
 */
function send( int $post_id, array $fields ): void {
	$_POST = array( 'post_ID' => (string) $post_id, 'post_type' => get_post_type( $post_id ), 'post_title' => get_post( $post_id )->post_title, '_wpnonce' => wp_create_nonce( "update-post_$post_id" ), ...$fields );
	edit_post( wp_slash( $_POST ) );
	$_POST = array();
	end_request();
}

it( 'is saved by the block editor for whoever may edit the post, and for nobody else', function ( string $who, int $status ) {
	$author = an_author( 'oak' );
	$other  = an_author( 'elm' );
	$id     = a_post( 'Oak bench', '', array( 'post_author' => $author ) );
	wp_set_current_user( array( 'the author' => $author, 'another author' => $other, 'an administrator' => 1, 'a visitor' => 0 )[ $who ] );

	expect( rest( 'POST', "posts/$id", array( LEFT_OUT => true ) )->get_status() )->toBe( $status )
		->and( is_left_out( $id ) )->toBe( $status === 200 )
		->and( found_by_visitor( 'oak' ) )->toBe( $status === 200 ? array() : array( $id ) );
} )->with( array(
	array( 'the author', 200 ),
	array( 'an administrator', 200 ),
	array( 'another author', 403 ),
	array( 'a visitor', 401 ),
) );

it( 'can be unticked again in the block editor, and stays as it is when it isn’t sent', function () {
	$id = a_post( 'Oak bench' );

	expect( rest( 'GET', "posts/$id" )->get_data()[ LEFT_OUT ] )->toBeFalse();

	expect( rest( 'POST', "posts/$id", array( LEFT_OUT => true ) )->get_data()[ LEFT_OUT ] )->toBeTrue()
		->and( rest( 'POST', "posts/$id", array( 'title' => 'Oak table' ) )->get_data()[ LEFT_OUT ] )->toBeTrue()
		->and( rest( 'POST', "posts/$id", array( LEFT_OUT => 'perhaps' ) )->get_status() )->toBe( 400 )
		->and( is_left_out( $id ) )->toBeTrue()
		->and( rest( 'POST', "posts/$id", array( LEFT_OUT => false ) )->get_data()[ LEFT_OUT ] )->toBeFalse()
		->and( found_by_visitor( 'oak' ) )->toBe( array( $id ) );
} );

it( 'is saved by apps to which another plugin gives this post in its own way', function ( Closure $post, mixed $sent, bool $expected ) {
	$id = a_post( 'Oak bench' );
	update_post_meta( $id, PostsLeftOut::SINGLE, '1' );
	$controller = new class() extends WP_REST_Controller {
		/** @return array<string, mixed> */
		public function get_item_schema(): array {
			return array( 'title' => 'post' );
		}

		public function save( mixed $post, WP_REST_Request $request ): mixed {
			return $this->update_additional_fields_for_object( $post, $request );
		}
	};
	$request = new WP_REST_Request( 'POST' );
	$request->set_url_params( array( 'id' => (string) $id ) );
	$request->set_body_params( array( LEFT_OUT => $sent ) );
	$GLOBALS['wp_rest_server'] = null;
	rest_get_server();
	$controller->save( $post( $id ), $request );

	expect( is_left_out( $id ) )->toBe( $expected );
} )->with( array(
	'as WordPress does'       => array( fn ( int $id ) => get_post( $id ), false, false ),
	'as WooCommerce does'     => array( fn ( int $id ) => new class( $id ) {
		public function __construct( private int $id ) {}

		public function get_id(): int {
			return $this->id;
		}
	}, false, false ),
	'as data'                 => array( fn ( int $id ) => array( 'id' => $id ), false, false ),
	'without checking a word' => array( fn ( int $id ) => get_post( $id ), 'false', false ),
	'and ticked'              => array( fn ( int $id ) => get_post( $id ), true, true ),
) );

it( 'can be ticked before a post is saved for the first time', function () {
	$id = rest( 'POST', 'pages', array( 'title' => 'Oak page', 'status' => 'publish', LEFT_OUT => true ) )->get_data()['id'];

	expect( is_left_out( $id ) )->toBeTrue()->and( found_by_visitor( 'oak' ) )->toBe( array() );
} );

it( 'tells visitors nothing in the REST API', function () {
	$id = a_post( 'Oak bench' );
	update_post_meta( $id, PostsLeftOut::SINGLE, '1' );
	wp_set_current_user( 0 );
	$GLOBALS['wp_rest_server'] = null;

	expect( wp_json_encode( rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/posts/$id" ) )->get_data() ) )->toContain( 'Oak bench' )->not->toContain( 'left_out' );
} );

it( 'is saved by the classic editor', function () {
	$id  = a_post( 'Oak bench' );
	$box = publish_box( $id );

	expect( $box )->toContain( 'Leave this out of the search' )->not->toContain( 'checked' );

	send( $id, array( LEFT_OUT => '1' ) + fields_in( $box ) );

	expect( is_left_out( $id ) )->toBeTrue()->and( publish_box( $id ) )->toContain( "checked='checked'" );

	// Somebody opens it again and saves without a change.
	send( $id, fields_in( publish_box( $id ) ) );

	expect( is_left_out( $id ) )->toBeTrue();

	$fields = fields_in( publish_box( $id ) );
	unset( $fields[ LEFT_OUT ] );
	send( $id, $fields );

	expect( is_left_out( $id ) )->toBeFalse();
} );

it( 'stays as it is when a form without the checkbox is saved, or one that somebody else has made up', function ( array $fields ) {
	$id    = a_post( 'Oak bench' );
	$other = a_post( 'Oak table' );
	update_post_meta( $id, PostsLeftOut::SINGLE, '1' );

	send( $id, $fields );
	send( $other, array( LEFT_OUT => '1' ) + $fields );

	expect( is_left_out( $id ) )->toBeTrue()->and( is_left_out( $other ) )->toBeFalse();
} )->with( array(
	'nothing of it'  => array( array() ),
	'no number'      => array( array( LEFT_OUT . '_site' => '1', '_wpnonce' => '' ) ),
	'a wrong number' => array( array( LEFT_OUT . '_site' => '1', '_wpnonce' => 'abcdef1234', '_inline_edit' => 'abcdef1234' ) ),
	'a broken one'   => array( array( LEFT_OUT . '_site' => '1', '_wpnonce' => array( 'abcdef1234' ), '_inline_edit' => array( 'abcdef1234' ) ) ),
	'a broken site'  => array( array( LEFT_OUT . '_site' => 'one' ) ),
) );

it( 'is saved by a classic editor that was open all night, because WordPress renews only its own number', function () {
	$id  = a_post( 'Oak bench' );
	$box = with_filter( 'nonce_life', fn () => HOUR_IN_SECONDS, fn () => publish_box( $id ) );

	send( $id, array( LEFT_OUT => '1' ) + fields_in( $box ) );

	expect( is_left_out( $id ) )->toBeTrue();
} );

it( 'is about the site of the form, and not about another one where a post has the same number', function () {
	$id    = a_post( 'Oak bench' );
	$other = wp_insert_site( array( 'domain' => 'example.test', 'path' => '/other/', 'title' => 'Other', 'user_id' => 1 ) );
	$there = function ( Closure $work ) use ( $other ): mixed {
		switch_to_blog( $other );

		try {
			return $work();
		} finally {
			restore_current_blog();
		}
	};

	try {
		$there( fn () => wp_insert_post( array( 'import_id' => $id, 'post_title' => 'Oak table', 'post_status' => 'publish' ) ) );
		$there( fn () => update_post_meta( $id, PostsLeftOut::SINGLE, '1' ) );

		// Another plugin copies the title to the other site.
		$copy = function ( int $saved ) use ( $id, $other, $there ): void {
			if ( $saved === $id && get_current_blog_id() !== $other ) {
				$there( fn () => wp_update_post( array( 'ID' => $id, 'post_title' => 'Oak bench' ) ) );
			}
		};
		$save = fn ( array $fields ) => with_filter( 'save_post', $copy, fn () => send( $id, $fields + fields_in( publish_box( $id ) ) ), 5 );

		$save( array() );
		expect( $there( fn () => get_post( $id )->post_title ) )->toBe( 'Oak bench' )
			->and( $there( fn () => is_left_out( $id ) ) )->toBeTrue();

		$there( fn () => delete_post_meta( $id, PostsLeftOut::SINGLE ) );
		$save( array( LEFT_OUT => '1' ) );
		expect( $there( fn () => is_left_out( $id ) ) )->toBeFalse()->and( is_left_out( $id ) )->toBeTrue();
	} finally {
		wp_delete_site( $other );
	}
} )->skip( fn () => ! is_multisite(), 'This needs a network.' );

it( 'is about the post in the form, and not about others that a plugin saves with it', function () {
	$id          = a_post( 'Oak bench' );
	$translation = a_post( 'Eichenbank' );
	$single      = a_post( 'Eichentisch' );
	update_post_meta( $single, PostsLeftOut::SINGLE, '1' );

	$save_others = function ( int $saved ) use ( $id, $translation, $single ): void {
		if ( $saved === $id ) {
			wp_update_post( array( 'ID' => $translation, 'post_content' => 'Eiche' ) );
			wp_update_post( array( 'ID' => $single, 'post_content' => 'Eiche' ) );
		}
	};

	with_filter( 'save_post', $save_others, fn () => send( $id, array( LEFT_OUT => '1' ) + fields_in( publish_box( $id ) ) ), 5 );

	expect( array_map( is_left_out( ... ), array( $id, $translation, $single ) ) )->toBe( array( true, false, true ) );
} );

it( 'is saved by no form for somebody who may not edit the post', function () {
	$id = a_post( 'Oak bench' );
	wp_set_current_user( an_author( 'elm' ) );

	// Something else lets everybody save it, such as a form on the site itself.
	$_POST = array( 'post_ID' => (string) $id, '_wpnonce' => wp_create_nonce( "update-post_$id" ), LEFT_OUT => '1' ) + fields_in( publish_box( $id ) );
	wp_update_post( array( 'ID' => $id, 'post_title' => 'Oak table' ) );

	expect( get_post( $id )->post_title )->toBe( 'Oak table' )->and( is_left_out( $id ) )->toBeFalse();
} );

it( 'is in quick edit, which knows how it is for every line', function ( string $type ) {
	$left_out = a_post( 'Oak bench', '', array( 'post_type' => $type ) );
	$other    = a_post( 'Oak table', '', array( 'post_type' => $type ) );
	update_post_meta( $left_out, PostsLeftOut::SINGLE, '1' );
	open_screen( "edit-$type" );

	$form   = forms_below_list( $type );
	$inline = fn ( int $id ) => printed( fn () => get_inline_data( get_post( $id ) ) );

	expect( substr_count( $form, 'type="checkbox" name="' . LEFT_OUT . '"' ) )->toBe( 1 )
		->and( $inline( $left_out ) )->toContain( '<div class="' . LEFT_OUT . '">1</div>' )
		->and( $inline( $other ) )->toContain( '<div class="' . LEFT_OUT . '">0</div>' );

	send( $other, array( '_wpnonce' => '', LEFT_OUT => '1' ) + fields_in( $form ) );
	send( $left_out, array( '_wpnonce' => '' ) + fields_in( $form ) );

	expect( is_left_out( $other ) )->toBeTrue()->and( is_left_out( $left_out ) )->toBeFalse();
} )->with( array( 'post', 'page' ) );

it( 'shows nobody the column that quick edit needs', function ( string $type ) {
	open_screen( "edit-$type" );
	$table  = _get_list_table( 'WP_Posts_List_Table', array( 'screen' => "edit-$type" ) );
	$screen = get_current_screen();

	expect( $table->get_columns() )->toHaveKey( LEFT_OUT, '' )
		->and( get_hidden_columns( $screen ) )->toContain( LEFT_OUT )
		// Nor can anybody turn it on.
		->and( printed( fn () => $screen->render_list_table_columns_preferences() ) )->toContain( 'value="date"' )->not->toContain( LEFT_OUT );
} )->with( array( 'post', 'page' ) );

it( 'can be set for many posts with bulk edit', function ( string $choice, array $expected ) {
	$left_out = a_post( 'Oak bench' );
	$other    = a_post( 'Oak table' );
	$third    = a_post( 'Oak chair' );
	update_post_meta( $left_out, PostsLeftOut::SINGLE, '1' );

	expect( forms_below_list() )->toContain( '<select name="' . LEFT_OUT . '"><option value="">' );

	bulk_edit_posts( array( 'post_type' => 'post', 'post' => array( $left_out, $other ), '_status' => '-1', LEFT_OUT => $choice ) );

	expect( array_map( is_left_out( ... ), array( $left_out, $other, $third ) ) )->toBe( $expected );
} )->with( array(
	'no change'       => array( '', array( true, false, false ) ),
	'leave out'       => array( '1', array( true, true, false ) ),
	'don’t leave out' => array( '0', array( false, false, false ) ),
) );

it( 'is set by bulk edit only for the posts that somebody may edit', function () {
	$author = an_author( 'oak' );
	$own    = a_post( 'Oak bench', '', array( 'post_author' => $author ) );
	$other  = a_post( 'Oak table', '', array( 'post_author' => 1 ) );
	wp_set_current_user( $author );

	bulk_edit_posts( array( 'post_type' => 'post', 'post' => array( $own, $other ), '_status' => '-1', LEFT_OUT => '1' ) );

	expect( is_left_out( $own ) )->toBeTrue()->and( is_left_out( $other ) )->toBeFalse();
} );

it( 'is named behind the title in the lists', function () {
	$id = a_post( 'Oak bench' );

	expect( _post_states( get_post( $id ), false ) )->not->toContain( 'Left out of the search' );

	update_post_meta( $id, PostsLeftOut::SINGLE, '1' );

	expect( _post_states( get_post( $id ), false ) )->toContain( 'Left out of the search' );
} );

it( 'goes on where another plugin forgets to return something', function ( string $type ) {
	$left_out = a_post( 'Oak bench', '', array( 'post_type' => $type ) );
	$other    = a_post( 'Oak table', '', array( 'post_type' => $type ) );
	update_post_meta( $left_out, PostsLeftOut::SINGLE, '1' );
	open_screen( "edit-$type" );
	$forgets = fn ( string $hook, Closure $work ) => with_filter( $hook, '__return_null', $work, 5 );

	expect( $forgets( 'display_post_states', fn () => _post_states( get_post( $left_out ), false ) ) )->toContain( 'Left out of the search' )
		->and( $forgets( 'display_post_states', fn () => _post_states( get_post( $other ), false ) ) )->toBe( '' )
		->and( $forgets( 'hidden_columns', fn () => get_hidden_columns( get_current_screen() ) ) )->toBe( array( LEFT_OUT ) )
		->and( $forgets( 'default_hidden_columns', fn () => get_hidden_columns( get_current_screen() ) ) )->toBe( array( LEFT_OUT ) )
		->and( $forgets( "manage_{$type}s_columns", fn () => _get_list_table( 'WP_Posts_List_Table', array( 'screen' => "edit-$type" ) )->get_columns() ) )->toBe( array( LEFT_OUT => '' ) );

	// Older ones show this box without saying for which post. Then it is the one that is edited.
	$GLOBALS['post'] = get_post( $left_out );
	expect( printed( fn () => do_action( 'post_submitbox_misc_actions' ) ) )->toContain( "checked='checked'" );
} )->with( array( 'post', 'page' ) );

it( 'isn’t offered for what nobody searches', function () {
	$id = a_post( 'Oak note', '', array( 'post_type' => 'oak_note' ) );
	update_post_meta( $id, PostsLeftOut::SINGLE, '1' );
	open_screen( 'edit-oak_note' );

	expect( publish_box( $id ) )->not->toContain( LEFT_OUT )
		->and( forms_below_list( 'oak_note' ) )->toContain( 'inline-edit' )->not->toContain( LEFT_OUT )
		->and( printed( fn () => get_inline_data( get_post( $id ) ) ) )->not->toContain( LEFT_OUT )
		->and( _post_states( get_post( $id ), false ) )->not->toContain( 'Left out of the search' )
		->and( rest( 'GET', "oak_note/$id" )->get_data() )->toHaveKey( 'title' )->not->toHaveKey( LEFT_OUT );
} );

it( 'brings its scripts only to the screens that need them', function ( string $screen, string $hook, array $expected ) {
	open_screen( $screen );
	$GLOBALS['wp_scripts'] = null;
	do_action( $hook );

	expect( array_values( array_filter( wp_scripts()->queue, fn ( string $handle ) => str_starts_with( $handle, 'ikes-fast-site-search' ) ) ) )->toBe( $expected );

	foreach ( $expected as $handle ) {
		expect( array_diff( wp_scripts()->registered[ $handle ]->deps, array_keys( wp_scripts()->registered ) ) )->toBe( array() );
	}
} )->with( array(
	'the editor of a post' => array( 'post', 'enqueue_block_editor_assets', array( 'ikes-fast-site-search-block-editor' ) ),
	'widgets'              => array( 'widgets', 'enqueue_block_editor_assets', array() ),
	'a list'               => array( 'edit-post', 'admin_print_scripts-edit.php', array( 'ikes-fast-site-search-quick-edit' ) ),
	'a list of notes'      => array( 'edit-oak_note', 'admin_print_scripts-edit.php', array() ),
) );

it( 'works for products', function () {
	$id = wc_get_product( wp_insert_post( array( 'post_type' => 'product', 'post_title' => 'Oak bench', 'post_status' => 'publish' ) ) )->get_id();
	expect( found_by_visitor( 'oak', array( 'post_type' => 'product' ) ) )->toBe( array( $id ) );

	wp_set_current_user( 1 );
	open_screen( 'edit-product' );

	expect( forms_below_list( 'product' ) )->toContain( 'type="checkbox" name="' . LEFT_OUT . '"' );

	send( $id, array( LEFT_OUT => '1' ) + fields_in( publish_box( $id ) ) );

	expect( is_left_out( $id ) )->toBeTrue()->and( found_by_visitor( 'oak', array( 'post_type' => 'product' ) ) )->toBe( array() );
} )->skip( fn () => ! function_exists( 'wc_get_product' ), 'This needs WooCommerce.' );

it( 'goes through WooCommerce’s own REST API and back', function () {
	$send = function ( string $method, string $route, array $data ): mixed {
		$GLOBALS['wp_rest_server'] = null;
		$request                   = new WP_REST_Request( $method, "/wc/v3/products$route" );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $data ) );
		$response = rest_do_request( $request );

		expect( $response->get_status() )->toBeLessThan( 300, (string) wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	};

	$product = $send( 'POST', '', array( 'name' => 'Oak bench', LEFT_OUT => true ) );
	expect( $product[ LEFT_OUT ] )->toBeTrue()->and( is_left_out( $product['id'] ) )->toBeTrue();

	// An app sends back all that it has got, with another price.
	$product = $send( 'PUT', "/$product[id]", array( 'regular_price' => '20' ) + $product );
	expect( $product[ LEFT_OUT ] )->toBeTrue()->and( is_left_out( $product['id'] ) )->toBeTrue();

	$send( 'PUT', "/$product[id]", array( LEFT_OUT => false ) + $product );
	expect( is_left_out( $product['id'] ) )->toBeFalse();

	$send( 'POST', '/batch', array( 'update' => array( array( 'id' => $product['id'], LEFT_OUT => true ) ) ) );
	expect( is_left_out( $product['id'] ) )->toBeTrue();
} )->skip( fn () => ! function_exists( 'wc_get_product' ), 'This needs WooCommerce.' );
