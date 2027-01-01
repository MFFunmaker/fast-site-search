<?php

namespace IkesFastSiteSearch\Indexing\WordPress;

use Closure;
use IkesFastSiteSearch\Indexing\Infrastructure\ChangeNotes;
use IkesFastSiteSearch\Indexing\Infrastructure\PostPrinter;
use IkesFastSiteSearch\Shared\Infrastructure\Cache;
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

	/** @var array<int, true> Sites, as keys, where this request has changed a post that searches find. */
	private array $has_changed_found = array();

	private bool $is_ending = false;

	/** @var array<int, true> Posts whose comment count is being updated right now. */
	private array $counting_comments = array();

	/** @var array<string, ?string> Names of terms before they are changed, by taxonomy and ID. */
	private array $term_names = array();

	/**
	 * @param Closure(): ChangeNotes $notes                     For the current site.
	 * @param Closure(): bool|null   $has_membership_protection Whether membership protection is active on this site.
	 */
	public function __construct(
		private readonly Closure $notes,
		private readonly Worker $worker,
		private readonly ?Closure $has_membership_protection = null,
	) {}

	/** @var array<int, array<int, true>> By site: the posts whose text somebody may have changed. */
	private array $saved = array();

	public function boot(): void {
		$this->on( 'save_post', $this->post_changed( ... ) );
		// Also when a post gets another type or author, which is not a save. An import may turn this one off.
		$this->on( 'clean_post_cache', $this->cache_cleaned( ... ) );
		$this->on( 'deleted_post', $this->post_changed( ... ) );
		$this->on( 'wp_cache_set_last_changed', $this->change_marked( ... ) );

		// A comment changes only the number of comments, and a busy post would be indexed again for each one. The end comes after
		// all others, because WooCommerce then saves the new rating of a product.
		$this->on( 'pre_wp_update_comment_count_now', $this->counting_comments_start( ... ) );
		$this->on( 'wp_update_comment_count', $this->counting_comments_end( ... ), PHP_INT_MAX );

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
		$this->on( 'delete_user', $this->author_gone( ... ) );
		$this->on( 'wpmu_delete_user', $this->author_gone( ... ) );

		/**
		 * Do this action when something that WordPress knows nothing of changes what your plugin adds to the index.
		 *
		 * @param int|list<int> $post_ids The posts that have to be read again.
		 */
		$this->on( 'ikes_fast_site_search_reindex', fn ( int|array $post_ids ) => $this->note( array_map( intval( ... ), (array) $post_ids ) ) );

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
					// If noting a change failed after change_marked() followed WordPress's last_changed, invalidate cached search pages anyway.
					Cache::bump_results();
					wp_trigger_error( __CLASS__, $error->getMessage(), E_USER_WARNING );
				}

				// Two of these are filters, which must not change anything.
				return $args[0] ?? null;
			},
			$priority,
			4
		);
	}

	private function counting_comments_start( mixed $count, mixed $old, int $post_id ): void {
		$this->counting_comments[ $post_id ] = true;
	}

	private function counting_comments_end( int $post_id ): void {
		unset( $this->counting_comments[ $post_id ] );
	}

	private function post_changed( int $post_id ): void {
		$this->saved[ get_current_blog_id() ][ $post_id ] = true;
		$this->note( array( $post_id ) );
	}

	private function cache_cleaned( int $post_id ): void {
		if ( ! isset( $this->counting_comments[ $post_id ] ) ) {
			$this->note( array( $post_id ) );
		}
	}

	/**
	 * WordPress marks each change of a post. The first one of a post that searches find has already been noted, but it may change
	 * again. Then the mark says more than the notes, until they are written anew at the end.
	 */
	private function change_marked( string $group, mixed $time, mixed $before ): void {
		if ( $group === 'posts' && ! isset( $this->has_changed_found[ get_current_blog_id() ] ) ) {
			Cache::follow( $time, $before );
		}
	}

	/**
	 * @param int|list<int> $term_taxonomy_ids
	 */
	private function terms_changed( int $post_id, int|array $term_taxonomy_ids, string $taxonomy ): void {
		if ( ( $this->notes )()->has_taxonomy( $taxonomy ) || ( $this->has_membership_protection !== null && ( $this->has_membership_protection )() ) ) {
			$this->note( array( $post_id ) );
		}
	}

	private function term_changing( int $term_id, string $taxonomy ): void {
		$name                                     = get_term_field( 'name', $term_id, $taxonomy, 'raw' );
		$this->term_names[ "$taxonomy:$term_id" ] = is_string( $name ) ? $name : null;
	}

	/**
	 * The posts of a category have its name in the index.
	 */
	private function term_changed( int $term_id, int $term_taxonomy_id, string $taxonomy ): void {
		$key    = "$taxonomy:$term_id";
		$before = $this->term_names[ $key ] ?? null;
		unset( $this->term_names[ $key ] );

		if ( $before !== get_term_field( 'name', $term_id, $taxonomy, 'raw' ) ) {
			$notes = ( $this->notes )();

			if ( $notes->has_taxonomy( $taxonomy ) ) {
				$notes->with_term( $term_taxonomy_id );
				$this->worker->continue_later();
			}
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
		if ( ! $post_id ) {
			$notes = ( $this->notes )();

			if ( $notes->has_meta( $key ) ) {
				$this->note( $notes->posts_with_meta( $key ) );
			}
		}
	}

	/**
	 * After a custom field got another name, WordPress tells only the new one.
	 */
	private function meta_renamed( mixed $check, int $meta_id, mixed $value, mixed $new_key ): void {
		$meta = is_string( $new_key ) ? get_metadata_by_mid( 'post', $meta_id ) : false;

		if ( $meta && $meta->meta_key !== $new_key && ( $this->notes )()->has_meta( $meta->meta_key ) ) {
			$this->note( array( (int) $meta->post_id ) );
		}
	}

	private function author_changed( int $user_id, WP_User $before ): void {
		$user = get_userdata( $user_id );

		if ( $user && $user->display_name !== $before->display_name ) {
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

			try {
				$this->note_author( $user_id );
			} finally {
				restore_current_blog();
			}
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
		// A shortcode that changes its own post, such as one that counts, would have it printed again and again.
		if ( ! $post_ids || PostPrinter::is_printing() ) {
			return;
		}

		$changed = &$this->changed[ get_current_blog_id() ];
		$new     = $this->is_ending ? $post_ids : array_values( array_filter( $post_ids, fn ( int $post_id ) => ! isset( $changed[ $post_id ] ) ) );
		$changed = array_fill_keys( $new, true ) + ( $changed ?? array() );

		if ( $new && ( $this->notes )()->posts( $new ) ) {
			$this->has_changed_found[ get_current_blog_id() ] = true;
		}

		if ( $this->is_ending ) {
			$this->worker->continue_later();
		}
	}

	private function finish(): void {
		$this->is_ending         = true;
		$this->counting_comments = array();
		$changed                 = $this->changed;
		$saved_map               = $this->saved;
		$this->changed           = array();
		$this->saved             = array();
		$this->has_changed_found = array();
		$here                    = array();
		$noted_next_here         = false;

		foreach ( $changed as $site_id => $post_ids ) {
			$is_elsewhere = $site_id !== get_current_blog_id();

			if ( $is_elsewhere ) {
				switch_to_blog( $site_id );
			}

			try {
				$noted_next = false;
				$matched    = ( $this->notes )()->posts( array_keys( $post_ids ), null, $noted_next );
				Cache::forget_posts( $matched );

				if ( $is_elsewhere ) {
					if ( $matched || $noted_next ) {
						$this->worker->continue_later();
					}
				} else {
					$here            = $matched;
					$noted_next_here = $noted_next;
				}
			} finally {
				if ( $is_elsewhere ) {
					restore_current_blog();
				}
			}
		}

		if ( ! $here ) {
			if ( $noted_next_here ) {
				$this->worker->continue_later();
			}

			return;
		}

		if ( $this->has_membership_protection !== null && ( $this->has_membership_protection )() ) {
			// Many membership plugins save their rule for a post in a request of its own, after the post. And in the admin some say
			// that nothing is protected. So until the background work the index has only what everybody sees.
			$saved = array_values( array_intersect( $here, array_keys( $saved_map[ get_current_blog_id() ] ?? array() ) ) );
			$here  = array_values( array_diff( $here, $saved ) );

			if ( $saved ) {
				$this->end_response();
				$this->worker->index( $saved, only_open: true );
			}

			if ( $here ) {
				if ( is_admin() || wp_is_serving_rest_request() ) {
					$this->worker->continue_later();
				} elseif ( $this->end_response() || count( $here ) <= self::QUICK ) {
					$this->worker->index( $here );
				} else {
					$this->worker->continue_later();
				}
			}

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
