<?php

namespace FastSiteSearch\Shared\Infrastructure;

/**
 * Coordinates WordPress object-cache groups and invalidation salts across contexts without leaking storage details.
 */
final readonly class Cache {

	/** Index primitives (metadata, dictionary, postings): bumped only when index tables change. */
	public const string GROUP = 'fast-site-search';

	/** Search result pages and filters: bumped when searchable posts are noted or indexed, never by orders/revisions. */
	public const string RESULTS_GROUP = 'fast-site-search-results';

	public static function bump_index(): void {
		if ( function_exists( 'wp_cache_set_last_changed' ) ) {
			wp_cache_set_last_changed( self::GROUP );
			wp_cache_set_last_changed( self::RESULTS_GROUP );
		}
	}

	public static function bump_results(): void {
		if ( function_exists( 'wp_cache_set_last_changed' ) ) {
			wp_cache_set_last_changed( self::RESULTS_GROUP );
		}
	}

	public static function index_version(): string {
		return function_exists( 'wp_cache_get_last_changed' ) ? (string) wp_cache_get_last_changed( self::GROUP ) : '';
	}

	public static function results_version(): string {
		return function_exists( 'wp_cache_get_last_changed' ) ? (string) wp_cache_get_last_changed( self::RESULTS_GROUP ) : '';
	}

	public static function using_external(): bool {
		return function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
	}
}
