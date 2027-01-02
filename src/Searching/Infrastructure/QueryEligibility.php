<?php

namespace IkesFastSiteSearch\Searching\Infrastructure;

use IkesFastSiteSearch\Searching\Domain\Eligibility;
use IkesFastSiteSearch\Shared\Infrastructure\Cache;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

/**
 * Lets a search find the posts that a query of WordPress would, apart from the words: whatever it asks about types,
 * categories, dates or anything that another plugin adds. And none that the owner has left out.
 */
final class QueryEligibility implements Eligibility {

	private readonly KindCondition $kinds;

	/** @var list<array{bool, array<int, mixed>}> Lists of posts, as keys, each with whether those are left out. */
	private readonly array $lists;

	/** What the query asks beside types, statuses and lists of posts; null when that is all. */
	private readonly ?PostFilter $others;

	/** The conditions of the query without those on the words. */
	private readonly string $asked;

	/** The same without its lists of posts, where these could be taken out. */
	private readonly string $where;

	/** All that the query asks, but for its lists of posts. */
	private readonly PostFilter $everything;

	/** @var array<string, array<string, bool>> By type and status, because a search asks for the same ones very often. */
	private array $allowed = array();

	/** @var array<string, bool> Memoized uses_only_tables() answers by allowlist+order key. */
	private array $only_tables_cache = array();

	/**
	 * @param Database          $db
	 * @param string            $posts            The posts table.
	 * @param string            $join             Other tables of the query, as WP_Query has them.
	 * @param string            $where            Its conditions without those on the words, starting with "AND".
	 * @param list<string>      $cacheable_tables Tables whose changes are tracked by cache invalidation salts.
	 * @param PostsLeftOut|null $left_out         The posts that nobody finds, whatever the query asks.
	 */
	public function __construct(
		private readonly Database $db,
		private readonly string $posts,
		private readonly string $join,
		string $where,
		array $cacheable_tables = array(),
		private readonly ?PostsLeftOut $left_out = null,
	) {
		$this->asked = $where;
		$this->kinds = KindCondition::of( "1 = 1 $where", $posts );
		$lists       = array();
		$others      = array();

		foreach ( $this->kinds->others() as $condition ) {
			$list = $this->list_in( $condition );

			if ( $list ) {
				$lists[] = array( $list[0], array_flip( array_map( intval( ... ), explode( ',', $list[1] ) ) ) );
			} else {
				$others[] = $condition;
			}
		}

		$this->lists = $lists;
		$where       = $this->without_lists( $where );
		$this->where = $where;

		$version      = $cacheable_tables && Cache::using_external() && $this->uses_only_tables( $cacheable_tables ) ? $this->version() : null;
		$this->others = $others || trim( $join ) !== ''
			? PostFilter::of( $db, $posts, $join, $others ? $others : array( '1 = 1' ), $this->kinds->kinds_sql(), $version )
			: null;

		// WordPress keeps posts with a password from visitors by a condition that it writes together with those on the words,
		// so that one is missing.
		$this->everything = new PostFilter( $db, "$posts.ID", "$posts $join", "( 1 = 1 $where ) AND $posts.post_password = ''" );
	}

	/**
	 * A filter of a shop may have thousands of products in a list, and some hosts throw such a long statement away.
	 *
	 * @param string $where Conditions of the same query, or some of them, starting with "AND".
	 *
	 * @return string Without its lists of posts. What filter() and among() have let through is on them.
	 */
	public function without_lists( string $where ): string {
		// Without any on the whole, these may be alternatives, and a part of them wouldn't show that.
		if ( ! $this->lists ) {
			return $where;
		}

		$sql = "1 = 1 $where";

		// From the last one, so that the others stay where they are. The same list in a subquery belongs to that.
		foreach ( array_reverse( KindCondition::of( $sql, $this->posts )->others(), true ) as $at => $condition ) {
			if ( $this->list_in( $condition ) ) {
				$sql = substr_replace( $sql, '1 = 1', $at, strlen( $condition ) );
			}
		}

		return substr( $sql, strlen( '1 = 1 ' ) );
	}

	/**
	 * @return array{bool, string}|null Whether the posts are left out, and which ones, when the condition is nothing but a list.
	 */
	private function list_in( string $condition ): ?array {
		$is_list = preg_match( '~^([(\s]*+)' . preg_quote( "$this->posts.ID", '~' ) . '\s+(NOT\s+)?IN\s*\(([\d,\s]++)\)([)\s]*+)$~i', $condition, $found );

		return $is_list && substr_count( $found[1], '(' ) === substr_count( $found[4], ')' ) ? array( $found[2] !== '', $found[3] ) : null;
	}

	public function allows( string $type, string $status ): bool {
		// Perhaps is not no: filter() finds out.
		return $this->allowed[ $type ][ $status ] ??= $this->kinds->allows( $type, $status ) !== false;
	}

	/**
	 * Fast O(|AST|) sound check for whether the query can only ever match the given post types and statuses.
	 *
	 * @param array<string, true> $allowed_types    Lowercase type names as keys.
	 * @param array<string, true> $allowed_statuses Lowercase status names as keys.
	 */
	public function allows_only( array $allowed_types, array $allowed_statuses ): bool {
		return $this->kinds->allows_only( $allowed_types, $allowed_statuses );
	}

	public function filter( array $scores ): array {
		$scores = $this->on_lists( $scores );

		return $this->without_left_out( $this->others ? $this->others->keep( $scores ) : $scores );
	}

	/**
	 * @template T
	 *
	 * @param array<int, T> $posts By ID.
	 *
	 * @return array<int, T> Those that the query's own lists of posts allow.
	 */
	private function on_lists( array $posts ): array {
		foreach ( $this->lists as [ $is_left_out, $post_ids ] ) {
			$posts = $is_left_out ? array_diff_key( $posts, $post_ids ) : array_intersect_key( $posts, $post_ids );
		}

		return $posts;
	}

	/**
	 * @template T
	 *
	 * @param array<int, T> $posts By ID.
	 *
	 * @return array<int, T>
	 */
	private function without_left_out( array $posts ): array {
		return $this->left_out && $posts ? $this->left_out->without( $posts ) : $posts;
	}

	/**
	 * @param list<int> $post_ids
	 *
	 * @return list<int> Those that meet all conditions at this moment, whatever the index says, in the same order.
	 */
	public function among( array $post_ids ): array {
		$post_ids = array_keys( $this->on_lists( array_fill_keys( $post_ids, true ) ) );

		if ( ! $post_ids ) {
			return array();
		}

		// Chunk large ID sets (e.g. nopaging => true) into PK lookups so we never trigger a full wp_posts scan.
		if ( count( $post_ids ) > 1000 ) {
			$kept = array();

			foreach ( array_chunk( $post_ids, 1000 ) as $chunk ) {
				$kept += $this->everything->keep( array_fill_keys( $chunk, true ) );
			}

			return array_keys( $this->without_left_out( $kept ) );
		}

		return array_keys( $this->without_left_out( $this->everything->keep( array_fill_keys( $post_ids, true ) ) ) );
	}

	/**
	 * Whether final-page verification can fetch full post rows in the same query.
	 */
	public function can_prime_posts(): bool {
		return true;
	}

	/**
	 * Verifies a small set of candidate posts and returns their full wp_posts rows in the same order so the caller can
	 * prime WordPress's post cache without a second database round-trip. When joined tables are present, a semi-join
	 * subquery avoids duplicating post_content rows over the wire and remains valid under ONLY_FULL_GROUP_BY.
	 *
	 * @param list<int> $post_ids
	 *
	 * @return array<int, object> Verified rows keyed by post ID, in the requested order.
	 */
	public function among_with_rows( array $post_ids ): array {
		$post_ids = array_keys( $this->on_lists( array_fill_keys( $post_ids, true ) ) );

		if ( ! $post_ids ) {
			return array();
		}

		$by_id = array();

		foreach ( Database::portions( $post_ids ) as $portion ) {
			$ids = implode( ',', array_map( intval( ... ), $portion ) );
			$sql = trim( $this->join ) === ''
				? "SELECT {$this->posts}.* FROM {$this->posts} WHERE ( 1 = 1 {$this->where} ) AND {$this->posts}.post_password = '' AND {$this->posts}.ID IN ($ids)"
				: "SELECT fss_p.* FROM {$this->posts} fss_p WHERE fss_p.ID IN ( SELECT {$this->posts}.ID FROM {$this->posts} {$this->join} WHERE ( 1 = 1 {$this->where} ) AND {$this->posts}.post_password = '' AND {$this->posts}.ID IN ($ids) )";

			foreach ( $this->db->rows( $sql ) as $row ) {
				$by_id[ (int) $row['ID'] ] = (object) $row;
			}
		}

		$ordered = array();

		foreach ( $post_ids as $post_id ) {
			if ( isset( $by_id[ $post_id ] ) ) {
				$ordered[ $post_id ] = $by_id[ $post_id ];
			}
		}

		return $this->without_left_out( $ordered );
	}

	/**
	 * Whether every table referenced in JOIN clauses or FROM subqueries belongs to the given allowlist.
	 * Prevents caching queries that filter on postmeta, WooCommerce lookup tables, or other unmonitored plugin tables.
	 *
	 * @param list<string> $allowed Table names (case-insensitive).
	 * @param string       $order   The query's order in SQL, because that can have subqueries too.
	 */
	public function uses_only_tables( array $allowed, string $order = '' ): bool {
		$lower     = array_map( strtolower( ... ), $allowed );
		$cache_key = implode( ',', $lower ) . "\0" . $order;

		if ( isset( $this->only_tables_cache[ $cache_key ] ) ) {
			return $this->only_tables_cache[ $cache_key ];
		}

		$known      = array_fill_keys( $lower, true );
		$strip      = "~'(?:[^'\\\\]++|\\\\.|'')*+'|\"(?:[^\"\\\\]++|\\\\.|\"\")*+\"|/\*.*?\*/|--(?:[ \t\r]|$)[^\n]*|#[^\n]*~s";
		$clean_join = (string) preg_replace( $strip, ' ', $this->join );
		$cleaned    = (string) preg_replace( $strip, ' ', "$this->join $this->where $order" );

		// Reject comma-joins inside JOIN clauses (outside parenthesized ON/USING/function expressions).
		if ( trim( $clean_join ) !== '' ) {
			if ( ! preg_match( '/\b(?:STRAIGHT_)?JOIN\b/i', $clean_join ) ) {
				$this->only_tables_cache[ $cache_key ] = false;

				return false;
			}

			$depth = 0;

			for ( $i = 0, $end = strlen( $clean_join ); $i < $end; $i++ ) {
				$ch = $clean_join[ $i ];

				if ( $ch === '(' ) {
					++$depth;
				} elseif ( $ch === ')' ) {
					--$depth;
				} elseif ( $ch === ',' && $depth === 0 ) {
					$this->only_tables_cache[ $cache_key ] = false;

					return false;
				}
			}
		}

		// Reject comma-joins inside FROM subqueries such as FROM wp_posts, wp_postmeta.
		if ( preg_match( '/\bFROM\s+(?:`?[a-zA-Z0-9_]+`?\.)?`?[a-zA-Z0-9_]+`?(?:\s+(?:AS\s+)?`?[a-zA-Z0-9_]+`?)?\s*,/i', $cleaned ) === 1 ) {
			$this->only_tables_cache[ $cache_key ] = false;

			return false;
		}

		// Catch every table introduced by STRAIGHT_JOIN, JOIN, or FROM (including optional schema prefix).
		preg_match_all( '/\b(?:STRAIGHT_JOIN|JOIN|FROM)\s+(?:`?[a-zA-Z0-9_]+`?\.)?`?([a-zA-Z0-9_]+)`?/i', $cleaned, $matches );

		foreach ( $matches[1] as $table ) {
			if ( ! isset( $known[ strtolower( $table ) ] ) ) {
				$this->only_tables_cache[ $cache_key ] = false;

				return false;
			}
		}

		$this->only_tables_cache[ $cache_key ] = true;

		return true;
	}

	/**
	 * What changes whenever other posts may meet the conditions or come in another order, as long as both are about nothing but
	 * posts and terms.
	 *
	 * WordPress says that the terms have changed whenever anybody saves a post, even a draft, or comments on one. Most searches
	 * only go by what is in the row of each post, and find the same as before. The number of comments is in there too, but the
	 * index doesn't follow it.
	 *
	 * @param string $order The query's order in SQL, or an empty string when the best posts come first.
	 */
	public function version( string $order = '' ): string {
		$is_only_about_rows = $this->uses_only_tables( array(), $order ) && stripos( "$this->where $order", 'comment_count' ) === false;

		return Cache::results_version() . ':' . ( $is_only_about_rows ? '' : Cache::terms_version() );
	}

	/**
	 * All conditions, also the lists of posts, to tell one query from another.
	 */
	public function sql(): string {
		return "{$this->join} WHERE {$this->asked}" . $this->left_out?->signature();
	}
}
