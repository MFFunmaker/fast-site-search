<?php

namespace IkesFastSiteSearch\Searching\Domain;

use IkesFastSiteSearch\Language\Domain\EditDistance;
use IkesFastSiteSearch\Language\Domain\Typos;

/**
 * Finds the word that was meant by a misspelled one.
 *
 * Most misspellings are a single wrong, missing, extra or swapped letter (Damerau, 1964), so few edits are allowed and
 * a swap counts as one. Delegates Optimal String Alignment distance computation to Language\Domain\EditDistance.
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
		return $this->corrections_within( $term, $candidates, $this->most_edits( $term ) );
	}

	/**
	 * Finds the nearest corrections within an explicit edit budget (enabling two-phase 1-edit-first lookup).
	 *
	 * @param list<KnownTerm> $candidates
	 *
	 * @return list<KnownTerm> The nearest ones, the most used first.
	 */
	public function corrections_within( string $term, array $candidates, int $max_edits ): array {
		if ( $max_edits <= 0 || ! $candidates ) {
			return array();
		}

		$is_plain = preg_match( '/[\x80-\xFF]/', $term ) !== 1;
		$letters  = $is_plain ? null : mb_str_split( $term );
		$length   = $is_plain ? strlen( $term ) : count( $letters );
		$peq      = null;
		$limit    = $max_edits;
		$nearest  = array();

		foreach ( $candidates as $candidate ) {
			$text = $candidate->text;

			if ( $text === $term ) {
				continue;
			}

			if ( $is_plain && preg_match( '/[\x80-\xFF]/', $text ) !== 1 ) {
				$other_len = strlen( $text );

				if ( abs( $other_len - $length ) > $limit ) {
					continue;
				}

				if ( $limit === 1 ) {
					if ( EditDistance::is_ascii_osa_one( $term, $text, $length, $other_len ) ) {
						$nearest[1][] = $candidate;
					}

					continue;
				}

				$lev = levenshtein( $term, $text );

				if ( $lev === 0 || $lev > 2 * $limit ) {
					continue;
				}

				if ( $lev === 1 ) {
					$distance = 1;
				} elseif ( $lev === 2 ) {
					$distance = $length === $other_len && EditDistance::is_ascii_osa_one( $term, $text, $length, $other_len ) ? 1 : 2;
				} elseif ( $length <= 62 && PHP_INT_SIZE >= 8 ) {
					$peq    ??= EditDistance::build_ascii_peq( $term, $length );
					$distance = EditDistance::hyyro_ascii( $peq, $length, $text, $other_len );
				} else {
					$letters ??= str_split( $term );
					$distance = EditDistance::edits_between( $letters, str_split( $text ) );
				}
			} else {
				$other_len = mb_strlen( $text );

				if ( abs( $other_len - $length ) > $limit ) {
					continue;
				}

				$letters ??= mb_str_split( $term );
				$other     = mb_str_split( $text );

				if ( $length > 0 && $length <= 62 && PHP_INT_SIZE >= 8 ) {
					$peq    ??= EditDistance::build_peq( $letters, $length );
					$distance = EditDistance::hyyro_array( $peq, $length, $other );
				} else {
					$distance = EditDistance::edits_between( $letters, $other );
				}
			}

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
		return EditDistance::between( $from, $to );
	}
}
