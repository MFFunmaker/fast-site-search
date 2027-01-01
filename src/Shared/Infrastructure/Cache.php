<?php

namespace IkesFastSiteSearch\Shared\Infrastructure;

/**
 * Coordinates WordPress object-cache groups and invalidation salts across contexts without leaking storage details.
 */
final readonly class Cache {

	/** Index primitives (metadata, dictionary, postings): bumped only when index tables change. */
	public const string GROUP = 'ikes-fast-site-search';

	/** Search result pages and filters: bumped when searchable posts are noted or indexed, never by orders/revisions. */
	public const string RESULTS_GROUP = 'ikes-fast-site-search-results';

	/** WordPress's mark for the last change of any post, as it was when all changes up to it were taken care of. */
	private const string FOLLOWED = 'followed';

	public static function bump_index(): void {
		if ( function_exists( 'wp_cache_set_last_changed' ) ) {
			wp_cache_set_last_changed( self::GROUP );
			self::bump_results();
		}
	}

	public static function bump_results(): void {
		if ( function_exists( 'wp_cache_set_last_changed' ) ) {
			// Read first, so that a change that comes in between isn't taken for one that this has seen.
			$last_change = wp_cache_get_last_changed( 'posts' );
			wp_cache_set_last_changed( self::RESULTS_GROUP );
			wp_cache_set( self::FOLLOWED, $last_change, self::RESULTS_GROUP );
		}
	}

	/**
	 * Notes that no search finds anything else after a change, such as a new draft.
	 *
	 * @param mixed $time   WordPress's mark for this change.
	 * @param mixed $before The one for the change before it. If that one was not taken care of, neither is this one.
	 */
	public static function follow( mixed $time, mixed $before ): void {
		if ( wp_cache_get( self::FOLLOWED, self::RESULTS_GROUP ) === $before ) {
			wp_cache_set( self::FOLLOWED, $time, self::RESULTS_GROUP );
		}
	}

	public static function index_version(): string {
		return function_exists( 'wp_cache_get_last_changed' ) ? (string) wp_cache_get_last_changed( self::GROUP ) : '';
	}

	/**
	 * Changes with everything that searches may find. After a change that this plugin has not seen, because it wasn't loaded,
	 * nobody knows what that was, and nothing that was kept is good any more.
	 */
	public static function results_version(): string {
		if ( ! function_exists( 'wp_cache_get_last_changed' ) ) {
			return '';
		}

		$posts_changed = wp_cache_get_last_changed( 'posts' );

		if ( function_exists( 'wp_cache_get_multiple' ) ) {
			$values = wp_cache_get_multiple( array( self::FOLLOWED, 'last_changed' ), self::RESULTS_GROUP );

			if ( ( $values[ self::FOLLOWED ] ?? false ) !== $posts_changed ) {
				self::bump_results();

				return (string) wp_cache_get_last_changed( self::RESULTS_GROUP );
			}

			if ( isset( $values['last_changed'] ) && $values['last_changed'] !== false ) {
				return (string) $values['last_changed'];
			}

			return (string) wp_cache_get_last_changed( self::RESULTS_GROUP );
		}

		if ( wp_cache_get( self::FOLLOWED, self::RESULTS_GROUP ) !== $posts_changed ) {
			self::bump_results();
		}

		return (string) wp_cache_get_last_changed( self::RESULTS_GROUP );
	}

	/** Changes with every term that a post gets or loses, but also whenever WordPress saves any post, even a draft. */
	public static function terms_version(): string {
		return function_exists( 'wp_cache_get_last_changed' ) ? (string) wp_cache_get_last_changed( 'terms' ) : '';
	}

	public static function using_external(): bool {
		return function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
	}

	/**
	 * Whether process-shared APCu is available for single-host L1 caching when no external object cache is active.
	 */
	public static function apcu_available(): bool {
		return ! self::using_external() && function_exists( 'apcu_enabled' ) && apcu_enabled();
	}
}
