<?php

namespace FastSiteSearch\Searching\Infrastructure;

use FastSiteSearch\Searching\Domain\Eligibility;
use FastSiteSearch\Shared\Infrastructure\Database;

/**
 * Lets a search find the posts that a query of WordPress would, apart from the words: whatever it asks about types,
 * categories, dates or anything that another plugin adds.
 */
final class QueryEligibility implements Eligibility {

	private readonly KindCondition $kinds;

	/** @var list<array{bool, array<int, mixed>}> Lists of posts, as keys, each with whether those are left out. */
	private readonly array $lists;

	/** What the query asks beside types, statuses and lists of posts; null when that is all. */
	private readonly ?PostFilter $others;

	/** All that the query asks. */
	private readonly PostFilter $everything;

	/**
	 * @param Database $db
	 * @param string   $posts The posts table.
	 * @param string   $join  Other tables of the query, as WP_Query has them.
	 * @param string   $where Its conditions without those on the words, starting with "AND".
	 */
	public function __construct(
		Database $db,
		string $posts,
		private readonly string $join,
		private readonly string $where,
	) {
		$this->kinds = KindCondition::of( "1 = 1 $where", $posts );
		$lists       = array();
		$others      = array();

		foreach ( $this->kinds->others() as $condition ) {
			if ( preg_match( '~^' . preg_quote( "$posts.ID", '~' ) . ' (NOT )?IN \(([\d,\s]++)\)$~', $condition, $found ) ) {
				$lists[] = array( $found[1] !== '', array_flip( array_map( intval( ... ), explode( ',', $found[2] ) ) ) );
			} else {
				$others[] = $condition;
			}
		}

		$this->lists  = $lists;
		$this->others = $others || trim( $join ) !== '' ? PostFilter::of( $db, $posts, $join, $others ? $others : array( '1 = 1' ) ) : null;

		// WordPress keeps posts with a password from visitors by a condition that it writes together with those on the words,
		// so that one is missing.
		$this->everything = new PostFilter( $db, "$posts.ID", "$posts $join", "( 1 = 1 $where ) AND $posts.post_password = ''" );
	}

	public function allows( string $type, string $status ): bool {
		// Perhaps is not no: filter() finds out.
		return $this->kinds->allows( $type, $status ) !== false;
	}

	public function filter( array $scores ): array {
		foreach ( $this->lists as [ $is_left_out, $post_ids ] ) {
			$scores = $is_left_out ? array_diff_key( $scores, $post_ids ) : array_intersect_key( $scores, $post_ids );
		}

		return $this->others ? $this->others->keep( $scores ) : $scores;
	}

	/**
	 * @param list<int> $post_ids
	 *
	 * @return list<int> Those that meet all conditions at this moment, whatever the index says, in the same order.
	 */
	public function among( array $post_ids ): array {
		return array_keys( $this->everything->keep( array_fill_keys( $post_ids, true ) ) );
	}

	/**
	 * The conditions, to tell one query from another.
	 */
	public function sql(): string {
		return "{$this->join} WHERE {$this->where}";
	}
}
