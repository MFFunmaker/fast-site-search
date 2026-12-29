<?php

namespace FastSiteSearch\Indexing\WordPress;

use Closure;
use FastSiteSearch\Indexing\Infrastructure\ChangeNotes;
use Throwable;
use WP_User;

/**
 * Notes which posts a request changes, and has them indexed when the response has gone out.
 *
 * A change is noted at once, so that it isn't lost if the request dies, and again at the end of the request, because
 * another process may have indexed the post while it was only half changed.
 */
final class ChangeWatcher {

	/** With so few posts nobody notices the time that it takes, even when PHP can't let the visitor go first. */
	private const int QUICK = 5;

	/** @var array<int, array<int, true>> Post IDs, as keys, by site. */
	private array $changed = array();

	private bool $is_ending = false;

	private bool $is_counting_comments = false;

	/** The name of a term before it is changed. */
	private ?string $term_name = null;

	/**
	 * @param Closure(): ChangeNotes $notes For the current site.
	 */
	public function __construct(
		private readonly Closure $notes,
		private readonly Worker $worker,
	) {}

	public function boot(): void {
		$this->on( 'save_post', $this->post_changed( ... ) );
		// Also when a post gets another type or author, which is not a save. An import may turn this one off.
		$this->on( 'clean_post_cache', $this->post_changed( ... ) );
		$this->on( 'deleted_post', $this->post_changed( ... ) );

		// A comment changes only the number of comments, and a busy post would be indexed again for each one.
		$this->on( 'pre_wp_update_comment_count_now', fn () => $this->set_counting_comments( true ) );
		$this->on( 'wp_update_comment_count', fn () => $this->set_counting_comments( false ) );

		// Every way to give a post a term or take one away ends in one of these, deleting the term included.
		$this->on( 'added_term_relationship', $this->terms_changed( ... ) );
		$this->on( 'deleted_term_relationships', $this->terms_changed( ... ) );
		$this->on( 'edit_terms', $this->term_changing( ... ) );
		$this->on( 'edited_term', $this->term_changed( ... ) );

		$this->on( 'added_post_meta', $this->meta_changed( ... ) );
		$this->on( 'updated_post_meta', $this->meta_changed( ... ) );
		$this->on( 'deleted_post_meta', $this->meta_changed( ... ) );
		$this->on( 'delete_post_meta', $this->meta_going( ... ) );
		$this->on( 'update_post_metadata_by_mid', $this->meta_renamed( ... ) );

		$this->on( 'profile_update', $this->author_changed( ... ) );
		$this->on( 'deleted_user', $this->author_gone( ... ) );

		/**
		 * Do this action when something that WordPress knows nothing of changes what your plugin adds to the index.
		 *
		 * @param int|list<int> $post_ids The posts that have to be read again.
		 */
		$this->on( 'fast_site_search_reindex', fn ( int|array $post_ids ) => $this->note( array_map( intval( ... ), (array) $post_ids ) ) );

		$this->on( 'shutdown', $this->finish( ... ), 1000 );
	}

	/**
	 * Whatever goes wrong here, the visitor's request goes on. The daily check finds changes that were not noted.
	 */
	private function on( string $hook, Closure $handler, int $priority = 10 ): void {
		add_filter(
			$hook,
			static function ( mixed ...$args ) use ( $handler ): mixed {
				try {
					$handler( ...$args );
				} catch ( Throwable $error ) {
					wp_trigger_error( __CLASS__, $error->getMessage(), E_USER_WARNING );
				}

				// Two of these are filters, which must not change anything.
				return $args[0] ?? null;
			},
			$priority,
			4
		);
	}

	private function set_counting_comments( bool $is_counting ): void {
		$this->is_counting_comments = $is_counting;
	}

	private function post_changed( int $post_id ): void {
		if ( ! $this->is_counting_comments ) {
			$this->note( array( $post_id ) );
		}
	}

	/**
	 * @param int|list<int> $term_taxonomy_ids
	 */
	private function terms_changed( int $post_id, int|array $term_taxonomy_ids, string $taxonomy ): void {
		if ( ( $this->notes )()->has_taxonomy( $taxonomy ) ) {
			$this->note( array( $post_id ) );
		}
	}

	private function term_changing( int $term_id, string $taxonomy ): void {
		$name            = get_term_field( 'name', $term_id, $taxonomy, 'raw' );
		$this->term_name = is_string( $name ) ? $name : null;
	}

	/**
	 * The posts of a category have its name in the index.
	 */
	private function term_changed( int $term_id, int $term_taxonomy_id, string $taxonomy ): void {
		if ( $this->term_name !== get_term_field( 'name', $term_id, $taxonomy, 'raw' ) && ( $this->notes )()->has_taxonomy( $taxonomy ) ) {
			( $this->notes )()->with_term( $term_taxonomy_id );
			$this->worker->continue_later();
		}
	}

	/**
	 * @param int|list<int> $meta_id
	 */
	private function meta_changed( int|array $meta_id, ?int $post_id, string $key ): void {
		if ( $post_id && ( $this->notes )()->has_meta( $key ) ) {
			$this->note( array( $post_id ) );
		}
	}

	/**
	 * When a custom field is deleted from all posts at once, WordPress names no post. So they are looked up while they
	 * still have it.
	 *
	 * @param list<int> $meta_ids
	 */
	private function meta_going( array $meta_ids, ?int $post_id, string $key ): void {
		if ( ! $post_id && ( $this->notes )()->has_meta( $key ) ) {
			$this->note( ( $this->notes )()->posts_with_meta( $key ) );
		}
	}

	/**
	 * After a custom field got another name, WordPress tells only the new one.
	 */
	private function meta_renamed( mixed $check, int $meta_id, mixed $value, string|false $new_key ): void {
		$meta = $new_key === false ? false : get_metadata_by_mid( 'post', $meta_id );

		if ( $meta && $meta->meta_key !== $new_key && ( $this->notes )()->has_meta( $meta->meta_key ) ) {
			$this->note( array( (int) $meta->post_id ) );
		}
	}

	private function author_changed( int $user_id, WP_User $before ): void {
		if ( get_userdata( $user_id )->display_name !== $before->display_name ) {
			$this->author_gone( $user_id );
		}
	}

	private function author_gone( int $user_id ): void {
		if ( ! is_multisite() ) {
			$this->note_author( $user_id );
			return;
		}

		foreach ( array_keys( get_blogs_of_user( $user_id ) ) as $site_id ) {
			switch_to_blog( $site_id );
			$this->note_author( $user_id );
			restore_current_blog();
		}
	}

	private function note_author( int $user_id ): void {
		( $this->notes )()->by_author( $user_id );
		$this->worker->continue_later();
	}

	/**
	 * @param list<int> $post_ids
	 */
	private function note( array $post_ids ): void {
		$changed = &$this->changed[ get_current_blog_id() ];
		$new     = $this->is_ending ? $post_ids : array_values( array_filter( $post_ids, fn ( int $post_id ) => ! isset( $changed[ $post_id ] ) ) );
		$changed = array_fill_keys( $new, true ) + ( $changed ?? array() );

		if ( $new ) {
			( $this->notes )()->posts( $new );
		}

		if ( $this->is_ending ) {
			$this->worker->continue_later();
		}
	}

	private function finish(): void {
		$this->is_ending = true;
		$changed         = $this->changed;
		$this->changed   = array();

		foreach ( $changed as $site_id => $post_ids ) {
			$is_elsewhere = $site_id !== get_current_blog_id();

			if ( $is_elsewhere ) {
				switch_to_blog( $site_id );
			}

			( $this->notes )()->posts( array_keys( $post_ids ) );

			if ( $is_elsewhere ) {
				$this->worker->continue_later();
				restore_current_blog();
			}
		}

		$here = array_keys( $changed[ get_current_blog_id() ] ?? array() );

		if ( ! $here ) {
			return;
		}

		if ( $this->end_response() || count( $here ) <= self::QUICK ) {
			$this->worker->index( $here );
		} else {
			$this->worker->continue_later();
		}
	}

	/**
	 * @return bool Whether the visitor has the whole response now.
	 */
	private function end_response(): bool {
		foreach ( array( 'fastcgi_finish_request', 'litespeed_finish_request' ) as $finish ) {
			if ( function_exists( $finish ) ) {
				return (bool) $finish();
			}
		}

		return false;
	}
}
