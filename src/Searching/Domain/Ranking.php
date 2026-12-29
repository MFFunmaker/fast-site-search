<?php

namespace FastSiteSearch\Searching\Domain;

/**
 * The posts that a search finds, with their scores.
 */
final readonly class Ranking {

	/**
	 * @param array<int, float> $scores By post, in any order.
	 */
	public function __construct(
		private array $scores,
	) {}

	public function total(): int {
		return count( $this->scores );
	}

	/**
	 * @return list<int> All posts, in no order.
	 */
	public function posts(): array {
		return array_keys( $this->scores );
	}

	/**
	 * The best posts first. Of posts with the same score the newer one, which has the higher ID, comes first.
	 *
	 * @param int      $skipped How many to leave out from the start.
	 * @param int|null $count   How many to give, or null for all others.
	 *
	 * @return list<int>
	 */
	public function best( int $skipped, ?int $count ): array {
		$wanted = $count === null ? $this->total() : $skipped + $count;
		$sorted = $wanted * 4 < $this->total() ? $this->top( $wanted ) : self::sorted( $this->scores );

		return array_slice( array_keys( $sorted ), $skipped, $count );
	}

	/**
	 * Sorting a hundred thousand posts to show ten takes longer than everything else.
	 *
	 * @return array<int, float>
	 */
	private function top( int $count ): array {
		$top   = array();
		$least = -INF;

		foreach ( $this->scores as $post_id => $score ) {
			if ( $score >= $least ) {
				$top[ $post_id ] = $score;

				if ( count( $top ) >= 4 * $count + 100 ) {
					$top   = array_slice( self::sorted( $top ), 0, $count, true );
					$least = (float) end( $top );
				}
			}
		}

		return array_slice( self::sorted( $top ), 0, $count, true );
	}

	/**
	 * @param array<int, float> $scores
	 *
	 * @return array<int, float>
	 */
	private static function sorted( array $scores ): array {
		// Sorting keeps the order of those that are equal.
		krsort( $scores );
		arsort( $scores );

		return $scores;
	}
}
