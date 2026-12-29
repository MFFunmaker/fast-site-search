<?php

namespace FastSiteSearch\Searching\Domain;

/**
 * Finds the word that was meant by a misspelled one.
 *
 * Most misspellings are a single wrong, missing, extra or swapped letter (Damerau, 1964), so few edits are allowed and
 * a swap counts as one.
 */
final readonly class Spelling {

	private const int MOST_CORRECTIONS = 3;

	/**
	 * How many mistakes to expect in a word. None in a number, because "1917" is not a misspelled "1911", and none in a
	 * word so short that many others are near it.
	 */
	public function most_edits( string $term ): int {
		$length = mb_strlen( $term );

		return match ( true ) {
			$length < 4 || preg_match( '/\p{N}/u', $term ) => 0,
			$length < 8                                    => 1,
			default                                        => 2,
		};
	}

	/**
	 * @param list<KnownTerm> $candidates
	 *
	 * @return list<KnownTerm> Those that are this many edits away, the most used first.
	 */
	public function corrections( string $term, array $candidates, int $edits ): array {
		$found = array_filter( $candidates, fn ( KnownTerm $candidate ) => $this->distance( $term, $candidate->text ) === $edits );
		usort( $found, fn ( KnownTerm $a, KnownTerm $b ) => $b->posts <=> $a->posts );

		return array_slice( $found, 0, self::MOST_CORRECTIONS );
	}

	/**
	 * How many letters to add, remove, replace or swap to get from one word to the other (optimal string alignment).
	 */
	public function distance( string $from, string $to ): int {
		$a        = mb_str_split( $from );
		$b        = mb_str_split( $to );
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
