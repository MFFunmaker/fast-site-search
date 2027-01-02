<?php

namespace IkesFastSiteSearch\Administration\WordPress;

use Closure;
use IkesFastSiteSearch\Searching\Application\Contracts\LeftOut;
use WP_Post;
use WP_REST_Request;

/**
 * "Leave this out of the search", wherever a post is edited: in the block editor, in the classic editor, which products have too,
 * and in the quick edit and bulk edit of the lists. Whoever may edit a post may decide this.
 *
 * Other plugins use the same hooks of WordPress, and some forget to return the list, or to say which post it is about. That must
 * not end the page here.
 */
final readonly class LeaveOutCheckbox {

	/** What it is called in forms, in the REST API and as a column. */
	private const string NAME = 'ikes_fast_site_search_left_out';

	/**
	 * The site that a form is from. It also tells a form with the checkbox from one without it, because both say nothing when it
	 * isn't checked.
	 */
	private const string SITE = self::NAME . '_site';

	/**
	 * @param string                  $file     The plugin's main file.
	 * @param Closure(): LeftOut      $left_out Of the current site.
	 * @param Closure(): list<string> $types    The post types that can be searched there.
	 */
	public function __construct(
		private string $file,
		private Closure $left_out,
		private Closure $types,
	) {}

	public function boot(): void {
		add_action( 'enqueue_block_editor_assets', $this->add_to_block_editor( ... ) );

		add_action( 'post_submitbox_misc_actions', $this->show_in_classic_editor( ... ) );
		add_action( 'save_post', $this->save( ... ) );

		// WordPress only lets others add to quick edit where a list has a column of theirs. This one is never seen.
		add_filter( 'manage_posts_columns', $this->with_column( ... ), 10, 2 );
		add_filter( 'manage_pages_columns', $this->with_column( ... ) );
		add_filter( 'hidden_columns', fn ( mixed $hidden ) => array( ...(array) $hidden, self::NAME ) );
		add_action( 'quick_edit_custom_box', $this->show_in_quick_edit( ... ) );
		add_action( 'bulk_edit_custom_box', $this->show_in_bulk_edit( ... ) );
		add_action( 'add_inline_data', $this->tell_quick_edit( ... ) );
		add_action( 'admin_print_scripts-edit.php', $this->add_to_quick_edit( ... ) );
		add_action( 'bulk_edit_posts', $this->save_many( ... ), 10, 2 );

		add_filter( 'display_post_states', $this->with_state( ... ), 10, 2 );
	}

	/**
	 * The block editor saves through the REST API, which asks itself who may edit the post.
	 */
	public function register(): void {
		register_rest_field(
			( $this->types )(),
			self::NAME,
			array(
				'get_callback'    => fn ( array $post ) => ( $this->left_out )()->has( (int) $post['id'] ),
				// WooCommerce has routes of its own for products. They hand over its own object, and don't always check what was sent.
				'update_callback' => function ( mixed $is_left_out, mixed $post, string $name, WP_REST_Request $request ): void {
					$id = $post->ID ?? ( is_callable( array( $post, 'get_id' ) ) ? $post->get_id() : $request['id'] );
					( $this->left_out )()->set( (int) $id, rest_sanitize_boolean( $is_left_out ) );
				},
				'schema'          => array(
					'description' => __( 'Whether visitors don’t find this in the search.', 'ikes-fast-site-search' ),
					'type'        => 'boolean',
					'context'     => array( 'edit' ),
				),
			)
		);
	}

	private function add_to_block_editor(): void {
		if ( in_array( get_current_screen()->base ?? '', array( 'post', 'site-editor' ), true ) ) {
			// Before WordPress 6.6 its place in the sidebar belonged to another script.
			$this->add_script( 'block-editor', array( 'wp-plugins', 'wp-element', 'wp-components', 'wp-data', 'wp-i18n', is_wp_version_compatible( '6.6' ) ? 'wp-editor' : 'wp-edit-post' ) );
		}
	}

	private function add_to_quick_edit(): void {
		if ( $this->is_searched( get_current_screen()->post_type ?? '' ) ) {
			$this->add_script( 'quick-edit', array( 'inline-edit-post' ) );
		}
	}

	/**
	 * @param list<string> $needs Handles of other scripts.
	 */
	private function add_script( string $name, array $needs ): void {
		$handle = "ikes-fast-site-search-$name";
		$path   = "assets/editing/$name.js";

		wp_enqueue_script( $handle, plugins_url( $path, $this->file ), $needs, (string) filemtime( plugin_dir_path( $this->file ) . $path ), array( 'in_footer' => true ) );
		wp_set_script_translations( $handle, 'ikes-fast-site-search' );
	}

	private function is_searched( string $type ): bool {
		return in_array( $type, ( $this->types )(), true );
	}

	/**
	 * @param mixed $post What a hook says. Without anything it is about the post of the page.
	 *
	 * @return WP_Post|null Null when nobody searches for posts of this type.
	 */
	private function searched( mixed $post ): ?WP_Post {
		$post = get_post( $post );

		return $post && $this->is_searched( $post->post_type ) ? $post : null;
	}

	private static function label(): string {
		return __( 'Leave this out of the search', 'ikes-fast-site-search' );
	}

	private static function show_site(): void {
		printf( '<input type="hidden" name="%s" value="%d">', esc_attr( self::SITE ), get_current_blog_id() );
	}

	private function show_in_classic_editor( mixed $post ): void {
		$post = $this->searched( $post );

		if ( $post ) {
			self::show_site();
			printf(
				'<div class="misc-pub-section"><label><input type="checkbox" name="%s" value="1"%s> %s</label></div>',
				esc_attr( self::NAME ),
				checked( ( $this->left_out )()->has( $post->ID ), true, false ),
				esc_html( self::label() )
			);
		}
	}

	/**
	 * @param mixed $columns Their titles by name.
	 */
	private function with_column( mixed $columns, string $type = 'page' ): mixed {
		// Without a title, it isn't among the columns that people can turn on and off either.
		return $this->is_searched( $type ) ? (array) $columns + array( self::NAME => '' ) : $columns;
	}

	private function show_in_quick_edit( string $column ): void {
		if ( $column === self::NAME ) {
			echo '<fieldset class="inline-edit-col-right"><div class="inline-edit-col"><div class="inline-edit-group wp-clearfix">';
			self::show_site();
			printf( '<label class="alignleft"><input type="checkbox" name="%s" value="1"><span class="checkbox-title">%s</span></label>', esc_attr( self::NAME ), esc_html( self::label() ) );
			echo '</div></div></fieldset>';
		}
	}

	private function show_in_bulk_edit( string $column ): void {
		if ( $column === self::NAME ) {
			printf(
				'<fieldset class="inline-edit-col-right"><div class="inline-edit-col"><div class="inline-edit-group wp-clearfix"><label class="alignleft"><span class="title">%s</span><select name="%s"><option value="">%s</option><option value="1">%s</option><option value="0">%s</option></select></label></div></div></fieldset>',
				esc_html__( 'Search', 'ikes-fast-site-search' ),
				esc_attr( self::NAME ),
				esc_html__( '— No Change —', 'ikes-fast-site-search' ),
				esc_html__( 'Leave out', 'ikes-fast-site-search' ),
				esc_html__( 'Don’t leave out', 'ikes-fast-site-search' )
			);
		}
	}

	/**
	 * Quick edit is the same form for every line, and quick-edit.js fills it with this.
	 */
	private function tell_quick_edit( mixed $post ): void {
		$post = $this->searched( $post );

		if ( $post ) {
			printf( '<div class="%s">%d</div>', esc_attr( self::NAME ), ( $this->left_out )()->has( $post->ID ) ? 1 : 0 );
		}
	}

	/**
	 * From the classic editor and from quick edit. Other plugins save more posts in the same request, such as its translations, also
	 * on other sites of a network, where a post can have the same number. The form says nothing about those.
	 */
	private function save( mixed $post_id ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- This only tells whether there is a form to check.
		if ( ! is_numeric( $post_id ) || absint( $_POST['post_ID'] ?? 0 ) !== (int) $post_id || absint( $_POST[ self::SITE ] ?? 0 ) !== get_current_blog_id() ) {
			return;
		}
		// phpcs:enable

		// The nonces are WordPress's own, because in an editor that stays open it renews only those.
		$is_sent_by_user = wp_verify_nonce( sanitize_key( $_POST['_wpnonce'] ?? '' ), "update-post_$post_id" )
			|| wp_verify_nonce( sanitize_key( $_POST['_inline_edit'] ?? '' ), 'inlineeditnonce' );

		if ( $is_sent_by_user && current_user_can( 'edit_post', (int) $post_id ) ) {
			( $this->left_out )()->set( (int) $post_id, ! empty( $_POST[ self::NAME ] ) );
		}
	}

	/**
	 * @param list<int>            $post_ids Those that WordPress has changed, because the user may edit them.
	 * @param array<string, mixed> $form     What was chosen for all of them.
	 */
	private function save_many( array $post_ids, array $form ): void {
		$choice = $form[ self::NAME ] ?? '';

		if ( $choice === '0' || $choice === '1' ) {
			array_map( fn ( int $id ) => ( $this->left_out )()->set( $id, $choice === '1' ), $post_ids );
		}
	}

	/**
	 * @param mixed $states What a list says behind the title, such as "Draft".
	 */
	private function with_state( mixed $states, mixed $post = null ): mixed {
		$post = $this->searched( $post );

		return $post && ( $this->left_out )()->has( $post->ID )
			? (array) $states + array( self::NAME => __( 'Left out of the search', 'ikes-fast-site-search' ) )
			: $states;
	}
}
