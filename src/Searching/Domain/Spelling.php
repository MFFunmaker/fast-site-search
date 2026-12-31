<?php

namespace IkesFastSiteSearch\Searching\Domain;

use IkesFastSiteSearch\Language\Domain\Typos;

/**
 * Finds the word that was meant by a misspelled one.
 *
 * Most misspellings are a single wrong, missing, extra or swapped letter (Damerau, 1964), so few edits are allowed and
 * a swap counts as one.
 */
final readonly class Spelling {

	private const int MOST_CORRECTIONS = 3;

	/**
	 * How many mistakes to expect in a word.
	 */
	public function most_edits( string $term ): int {
		return Typos::allowed_for( $term );
	}

	/**
	 * One mistake is far more likely than two, so a word that is further away counts only when no other is nearer.
	 *
	 * @param list<KnownTerm> $candidates
	 *
	 * @return list<KnownTerm> The nearest ones, the most used first.
	 */
	public function corrections( string $term, array $candidates ): array {
		$most = $this->most_edits( $term );

		if ( ! $most || ! $candidates ) {
			return array();
		}

		$letters  = mb_str_split( $term );
		$length   = count( $letters );
		$is_plain = strlen( $term ) === $length;
		$limit    = $most;
		$nearest  = array();

		foreach ( $candidates as $candidate ) {
			$other = mb_str_split( $candidate->text );

			if ( abs( count( $other ) - $length ) > $limit ) {
				continue;
			}

			// Most candidates have little in common with the word. When both have only plain letters, PHP itself can tell that,
			// and much faster. To it a swap is two edits.
			if ( $is_plain && strlen( $candidate->text ) === count( $other ) && levenshtein( $term, $candidate->text ) > 2 * $limit ) {
				continue;
			}

			$distance = self::edits_between( $letters, $other );

			if ( $distance > 0 && $distance <= $limit ) {
				$nearest[ $distance ][] = $candidate;
				$limit                  = $distance;
			}
		}

		if ( ! $nearest ) {
			return array();
		}

		$found = $nearest[ $limit ];
		usort( $found, fn ( KnownTerm $a, KnownTerm $b ) => array( $b->posts, $a->text ) <=> array( $a->posts, $b->text ) );

		return array_slice( $found, 0, self::MOST_CORRECTIONS );
	}

	/**
	 * How many letters to add, remove, replace or swap to get from one word to the other (optimal string alignment).
	 */
	public function distance( string $from, string $to ): int {
		return self::edits_between( mb_str_split( $from ), mb_str_split( $to ) );
	}

	/**
	 * @param list<string> $a
	 * @param list<string> $b
	 */
	private static function edits_between( array $a, array $b ): int {
		$previous = array();
		$current  = range( 0, count( $b ) );

		foreach ( $a as $i => $letter ) {
			$before   = $previous;
			$previous = $current;
			$current  = array( $i + 1 );

			foreach ( $b as $j => $other ) {
				$edits = min( $previous[ $j + 1 ] + 1, $current[ $j ] + 1, $previous[ $j ] + ( $letter === $other ? 0 : 1 ) );

				if ( $i > 0 && $j > 0 && $letter === $b[ $j - 1 ] && $a[ $i - 1 ] === $other ) {
					$edits = min( $edits, $before[ $j - 1 ] + 1 );
				}

				$current[] = $edits;
			}
		}

		return $current[ count( $b ) ];
	}
}
