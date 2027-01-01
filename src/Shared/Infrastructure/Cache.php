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

	/** Seconds after a change in which a copy of the database may not have it yet. */
	private const int SETTLES = 10;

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
		if ( $before !== false && wp_cache_get( self::FOLLOWED, self::GROUP ) === $before ) {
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

	/**
	 * Takes posts out of an object cache once more, at the end of the request that has changed them. WordPress does that when it
	 * saves one. But somebody who has read it right before puts the old text into the cache right after, and there it stays.
	 *
	 * @param list<int> $post_ids
	 */
	public static function forget_posts( array $post_ids ): void {
		if ( $post_ids && self::using_external() ) {
			wp_cache_delete_multiple( $post_ids, 'posts' );
		}
	}

	/** Changes with every term that a post gets or loses, but also whenever WordPress saves any post, even a draft. */
	public static function terms_version(): string {
		return function_exists( 'wp_cache_get_last_changed' ) ? (string) wp_cache_get_last_changed( 'terms' ) : '';
	}

	/**
	 * Whether what was just read may be kept under this version.
	 *
	 * Where WordPress reads from copies of the database, one may be a moment behind, and then something old would be kept as if it
	 * was new.
	 *
	 * @param string $version With WordPress's marks for the last changes in it, as results_version() and terms_version() give them.
	 */
	public static function may_keep( string $version ): bool {
		// HyperDB and LudicrousDB. See Database::for_writing().
		if ( ! method_exists( $GLOBALS['wpdb'], 'send_reads_to_masters' ) ) {
			return true;
		}

		preg_match_all( '/0\.\d+ (\d+)/', $version, $marks );

		return ! $marks[1] || time() - max( array_map( intval( ... ), $marks[1] ) ) > self::SETTLES;
	}

	/** Whether what is kept is still there for the next request, as with Redis or Memcached. */
	public static function using_external(): bool {
		return function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
	}
}
