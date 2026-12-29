<?php

namespace FastSiteSearch\Searching\WordPress;

use FastSiteSearch\Indexing\Application\Contracts\IndexReader;
use FastSiteSearch\Language\Domain\Analysis;
use FastSiteSearch\Searching\Application\SearchPosts;
use FastSiteSearch\Searching\Domain\Engine;
use FastSiteSearch\Searching\Domain\Ranking;
use FastSiteSearch\Searching\Infrastructure\PostOrder;
use FastSiteSearch\Searching\Infrastructure\QueryEligibility;
use WP_Query;

/**
 * Searches the current site's index as a query of WordPress asks for it.
 */
final readonly class SiteSearch {

	private const string CACHE_GROUP = 'fast-site-search';

	public function __construct(
		private IndexReader $index,
		private SearchPosts $search_posts,
		private Analysis $analysis,
		private SiteEngine $engine,
	) {}

	/**
	 * Whether the index has all posts that the query asks for.
	 *
	 * A query that names a type or a status which is not in the index gets it from WordPress. One that names none means
	 * everything that a visitor can search, and what that is the site has decided for the index. To those who may read
	 * them WordPress would also show private posts and posts with a password, but the index has only what everybody may
	 * read.
	 */
	public function covers( WP_Query $query, QueryEligibility $eligibility ): bool {
		if ( $query->get( 'has_password', null ) !== null || $query->get( 'post_password', null ) !== null ) {
			return false;
		}

		$types    = $this->index->post_types();
		$statuses = $this->index->post_statuses();
		$wanted   = array_filter( (array) $query->get( 'post_type' ) );

		if ( ! $wanted || in_array( 'any', $wanted, true ) ) {
			array_push( $types, ...array_values( get_post_types( array( 'exclude_from_search' => false ) ) ) );
		}

		if ( ! $query->get( 'post_status' ) ) {
			array_push( $statuses, ...array_values( get_post_stati( array( 'private' => true ) ) ) );
		}

		foreach ( get_post_types() as $type ) {
			foreach ( get_post_stati() as $status ) {
				if ( ( ! in_array( $type, $types, true ) || ! in_array( $status, $statuses, true ) ) && $eligibility->allows( $type, $status ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * All posts that a search finds, for WordPress to do with them what the index can't.
	 *
	 * @return Ranking|null Null when the search has no words.
	 */
	public function all( WP_Query $query, WordPressSearch $search, QueryEligibility $eligibility ): ?Ranking {
		return ( $this->search_posts )( (string) $query->get( 's' ), $this->engine( $query, $search ), $eligibility, is_best_first: false );
	}

	/**
	 * @param int|null       $count How many posts are on the page; null for all.
	 * @param PostOrder|null $order Null for the best first.
	 *
	 * @return array{list<int>, int}|null The posts of the page and how many there are on all pages, or null when WordPress
	 *     has to answer.
	 */
	public function page( WP_Query $query, WordPressSearch $search, QueryEligibility $eligibility, int $skipped, ?int $count, ?PostOrder $order = null ): ?array {
		$engine = $this->engine( $query, $search );
		$key    = $order?->is_random() ? null : $this->cache_key( $query, array( $query->get( 's' ), $engine, $eligibility->sql(), $skipped, $count, $order?->sql() ) );
		$cached = $key === null ? false : wp_cache_get( $key, self::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$ranking = ( $this->search_posts )( (string) $query->get( 's' ), $engine, $eligibility, is_best_first: $order === null );

		if ( ! $ranking ) {
			return null;
		}

		$total = $ranking->total();
		$page  = array();

		// A post may have been deleted or hidden a moment ago, and the index not know it yet. Then the next ones move up.
		do {
			$next = $order ? $order->slice( $ranking->posts(), $skipped, $count ) : $ranking->best( $skipped, $count );

			if ( $next === null ) {
				return null;
			}

			$now      = $next ? $eligibility->among( $next ) : array();
			$missing  = count( $next ) - count( $now );
			$total   -= $missing;
			$skipped += count( $next );
			$page     = array_slice( array( ...$page, ...$now ), 0, $count );
			$is_short = $missing > 0 && $count !== null && count( $page ) < $count;
		} while ( $is_short );

		$found = array( $page, $total );

		if ( $key !== null ) {
			wp_cache_set( $key, $found, self::CACHE_GROUP, HOUR_IN_SECONDS );
		}

		return $found;
	}

	private function engine( WP_Query $query, WordPressSearch $search ): Engine {
		$engine = $this->engine->for( $query, $this->analysis );
		$fields = $search->fields();

		return $fields === null ? $engine : $engine->only( $fields );
	}

	/**
	 * @param array<mixed> $request All that the answer depends on, apart from the posts themselves.
	 *
	 * @return string|null Null without a cache that outlives the request.
	 */
	private function cache_key( WP_Query $query, array $request ): ?string {
		if ( ! wp_using_ext_object_cache() || ! $query->get( 'cache_results' ) ) {
			return null;
		}

		// WordPress writes "%" in another way in every request.
		$request = $GLOBALS['wpdb']->remove_placeholder_escape( serialize( $request ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Only to make the key. It is never unserialized.

		return md5( $request ) . ':' . implode( ':', array_map( wp_cache_get_last_changed( ... ), array( self::CACHE_GROUP, 'posts', 'terms' ) ) );
	}
}
