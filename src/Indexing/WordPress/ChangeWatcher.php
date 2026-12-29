<?php

namespace FastSiteSearch\Indexing\WordPress;

use Closure;
use FastSiteSearch\Indexing\Domain\Changes;
use FastSiteSearch\Indexing\Infrastructure\SearchablePosts;
use WP_Post;
use WP_User;

/**
 * Notes which posts a request changes and indexes them at its end, after the response has gone out.
 */
final class ChangeWatcher {

	/** @var array<int, array<int, true>> Post IDs, as keys, by site. */
	private array $changed = array();

	/**
	 * @param Closure(): Changes         $changes
	 * @param Closure(): SearchablePosts $searchable
	 */
	public function __construct(
		private readonly Closure $changes,
		private readonly Closure $searchable,
		private readonly Worker $worker,
	) {}

	public function boot(): void {
		add_action( 'save_post', $this->post_changed( ... ) );
		// Also when a post gets another type or author, which is not a save. An import may turn this one off.
		add_action( 'clean_post_cache', $this->post_changed( ... ) );
		add_action( 'deleted_post', $this->post_deleted( ... ), 10, 2 );

		// Every way to give a post a term or take one away ends in one of these, deleting the term included.
		add_action( 'added_term_relationship', $this->terms_changed( ... ), 10, 3 );
		add_action( 'deleted_term_relationships', $this->terms_changed( ... ), 10, 3 );
		add_action( 'edited_term', $this->term_renamed( ... ), 10, 3 );

		add_action( 'added_post_meta', $this->meta_changed( ... ), 10, 3 );
		add_action( 'updated_post_meta', $this->meta_changed( ... ), 10, 3 );
		add_action( 'deleted_post_meta', $this->meta_changed( ... ), 10, 3 );
		add_action( 'delete_post_meta', $this->meta_going_everywhere( ... ), 10, 3 );

		add_action( 'profile_update', $this->author_changed( ... ), 10, 2 );
		add_action( 'shutdown', $this->index( ... ), 1000 );
	}

	private function post_changed( int $post_id ): void {
		if ( in_array( get_post_type( $post_id ), ( $this->searchable )()->types(), true ) ) {
			$this->note( $post_id );
		}
	}

	private function post_deleted( int $post_id, WP_Post $post ): void {
		if ( in_array( $post->post_type, ( $this->searchable )()->types(), true ) ) {
			$this->note( $post_id );
		}
	}

	/**
	 * @param int|list<int> $term_taxonomy_ids
	 */
	private function terms_changed( int $post_id, int|array $term_taxonomy_ids, string $taxonomy ): void {
		if ( in_array( $taxonomy, ( $this->searchable )()->taxonomies(), true ) ) {
			$this->post_changed( $post_id );
		}
	}

	/**
	 * The posts of a category have its name in the index.
	 */
	private function term_renamed( int $term_id, int $term_taxonomy_id, string $taxonomy ): void {
		if ( in_array( $taxonomy, ( $this->searchable )()->taxonomies(), true ) ) {
			array_map( $this->post_changed( ... ), array_map( intval( ... ), get_objects_in_term( $term_id, $taxonomy ) ) );
		}
	}

	/**
	 * @param int|list<int> $meta_id
	 */
	private function meta_changed( int|array $meta_id, int $post_id, string $key ): void {
		if ( $post_id && in_array( $key, ( $this->searchable )()->meta_keys(), true ) ) {
			$this->post_changed( $post_id );
		}
	}

	/**
	 * A custom field is about to be deleted from all posts at once. WordPress names no post then, so they are looked up
	 * while they still have it.
	 *
	 * @param list<int> $meta_ids
	 */
	private function meta_going_everywhere( array $meta_ids, int $post_id, string $key ): void {
		if ( ! $post_id && in_array( $key, ( $this->searchable )()->meta_keys(), true ) ) {
			array_map( $this->note( ... ), ( $this->searchable )()->with_meta( $key ) );
		}
	}

	private function author_changed( int $user_id, WP_User $before ): void {
		if ( get_userdata( $user_id )->display_name !== $before->display_name ) {
			array_map( $this->note( ... ), ( $this->searchable )()->by_author( $user_id ) );
		}
	}

	private function note( int $post_id ): void {
		$this->changed[ get_current_blog_id() ][ $post_id ] = true;
	}

	private function index(): void {
		if ( ! $this->changed ) {
			return;
		}

		$changed       = $this->changed;
		$this->changed = array();

		foreach ( $changed as $site_id => $post_ids ) {
			$elsewhere = $site_id !== get_current_blog_id();

			if ( $elsewhere ) {
				switch_to_blog( $site_id );
			}

			// A site without its tables gets them, and all its posts indexed, on its next request.
			$installed = Installer::is_installed();

			if ( $installed ) {
				( $this->changes )()->add( array_keys( $post_ids ) );
			}

			if ( $elsewhere ) {
				if ( $installed ) {
					$this->worker->continue_later();
				}

				restore_current_blog();
			}
		}

		if ( isset( $changed[ get_current_blog_id() ] ) && Installer::is_installed() ) {
			// Where PHP can't let the visitor go first, one batch is quick enough not to be noticed.
			$this->worker->work( $this->end_response() ? 5 : 0 );
		}
	}

	private function end_response(): bool {
		foreach ( array( 'fastcgi_finish_request', 'litespeed_finish_request' ) as $finish ) {
			if ( function_exists( $finish ) ) {
				return (bool) $finish();
			}
		}

		return false;
	}
}
