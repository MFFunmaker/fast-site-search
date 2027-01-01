<?php

namespace IkesFastSiteSearch\Shared\Infrastructure;

/**
 * What an object cache may keep of searches, and when that is out of date.
 *
 * Nobody has to tell the cache that the index has changed: what was found in it is kept together with the revision that the
 * index itself has in the database. This is about all else that decides what a search finds.
 */
final readonly class Cache {

	public const string GROUP = 'ikes-fast-site-search';

	/** WordPress's mark for the last change of any post, as it was when all changes up to it were taken care of. */
	private const string FOLLOWED = 'followed';

	/** Notes that searches may find something else from now on. */
	public static function bump_results(): void {
		if ( function_exists( 'wp_cache_set_last_changed' ) ) {
			// Read first, so that a change that comes in between isn't taken for one that this has seen.
			$last_change = wp_cache_get_last_changed( 'posts' );
			wp_cache_set_last_changed( self::GROUP );
			wp_cache_set( self::FOLLOWED, $last_change, self::GROUP );
		}
	}

	/**
	 * Notes that no search finds anything else after a change, such as a new draft.
	 *
	 * @param mixed $time   WordPress's mark for this change.
	 * @param mixed $before The one for the change before it. If that one was not taken care of, neither is this one.
	 */
	public static function follow( mixed $time, mixed $before ): void {
		if ( wp_cache_get( self::FOLLOWED, self::GROUP ) === $before ) {
			wp_cache_set( self::FOLLOWED, $time, self::GROUP );
		}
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
			$values = wp_cache_get_multiple( array( self::FOLLOWED, 'last_changed' ), self::GROUP );

			if ( ( $values[ self::FOLLOWED ] ?? false ) !== $posts_changed ) {
				self::bump_results();

				return (string) wp_cache_get_last_changed( self::GROUP );
			}

			if ( isset( $values['last_changed'] ) && $values['last_changed'] !== false ) {
				return (string) $values['last_changed'];
			}

			return (string) wp_cache_get_last_changed( self::GROUP );
		}

		if ( wp_cache_get( self::FOLLOWED, self::GROUP ) !== $posts_changed ) {
			self::bump_results();
		}

		return (string) wp_cache_get_last_changed( self::GROUP );
	}

	/** Changes with every term that a post gets or loses, but also whenever WordPress saves any post, even a draft. */
	public static function terms_version(): string {
		return function_exists( 'wp_cache_get_last_changed' ) ? (string) wp_cache_get_last_changed( 'terms' ) : '';
	}

	/** Whether what is kept is still there for the next request, as with Redis or Memcached. */
	public static function using_external(): bool {
		return function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
	}
}
