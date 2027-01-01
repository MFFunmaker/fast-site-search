<?php

namespace IkesFastSiteSearch\Searching\Domain;

use IkesFastSiteSearch\Language\Domain\Typos;

/**
 * Finds the word that was meant by a misspelled one.
 *
 * Most misspellings are a single wrong, missing, extra or swapped letter (Damerau, 1964), so few edits are allowed and
 * a swap counts as one. Uses native-C string ops (strspn XOR, levenshtein) for ASCII candidates and Hyyro's (2003)
 * 64-bit bit-parallel Optimal String Alignment algorithm for multi-edit and UTF-8 candidates.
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
					if ( self::is_ascii_osa_one( $term, $text, $length, $other_len ) ) {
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
					$distance = $length === $other_len && self::is_ascii_osa_one( $term, $text, $length, $other_len ) ? 1 : 2;
				} elseif ( $length <= 62 && PHP_INT_SIZE >= 8 ) {
					$peq    ??= self::build_ascii_peq( $term, $length );
					$distance = self::hyyro_ascii( $peq, $length, $text, $other_len );
				} else {
					$letters ??= str_split( $term );
					$distance = self::edits_between( $letters, str_split( $text ) );
				}
			} else {
				$other_len = mb_strlen( $text );

				if ( abs( $other_len - $length ) > $limit ) {
					continue;
				}

				$letters ??= mb_str_split( $term );
				$other     = mb_str_split( $text );

				if ( $length <= 62 && PHP_INT_SIZE >= 8 ) {
					$peq    ??= self::build_peq( $letters, $length );
					$distance = self::hyyro_array( $peq, $length, $other );
				} else {
					$distance = self::edits_between( $letters, $other );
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
		if ( $from === $to ) {
			return 0;
		}

		if ( preg_match( '/[\x80-\xFF]/', $from . $to ) !== 1 ) {
			$m = strlen( $from );
			$n = strlen( $to );

			if ( $m === 0 ) {
				return $n;
			}

			if ( $n === 0 ) {
				return $m;
			}

			if ( $m <= 62 && PHP_INT_SIZE >= 8 ) {
				return self::hyyro_ascii( self::build_ascii_peq( $from, $m ), $m, $to, $n );
			}

			return self::edits_between( str_split( $from ), str_split( $to ) );
		}

		$a = mb_str_split( $from );
		$b = mb_str_split( $to );
		$m = count( $a );

		if ( $m === 0 ) {
			return count( $b );
		}

		if ( ! $b ) {
			return $m;
		}

		if ( $m <= 62 && PHP_INT_SIZE >= 8 ) {
			return self::hyyro_array( self::build_peq( $a, $m ), $m, $b );
		}

		return self::edits_between( $a, $b );
	}

	/**
	 * O(1) native-C check whether two distinct ASCII strings have Optimal String Alignment distance equal to 1
	 * (one substitution, insertion, deletion, or adjacent transposition).
	 */
	private static function is_ascii_osa_one( string $a, string $b, int $la, int $lb ): bool {
		$diff = $la - $lb;

		if ( $diff < -1 || $diff > 1 ) {
			return false;
		}

		$prefix = strspn( $a ^ $b, "\0" );

		if ( $diff === 0 ) {
			if ( $prefix === $la ) {
				return false;
			}

			// Single substitution.
			if ( $prefix + 1 === $la || substr( $a, $prefix + 1 ) === substr( $b, $prefix + 1 ) ) {
				return true;
			}

			// Single adjacent transposition.
			return $a[ $prefix ] === $b[ $prefix + 1 ]
				&& $a[ $prefix + 1 ] === $b[ $prefix ]
				&& ( $prefix + 2 === $la || substr( $a, $prefix + 2 ) === substr( $b, $prefix + 2 ) );
		}

		if ( $diff === 1 ) {
			return $prefix === $lb || substr( $a, $prefix + 1 ) === substr( $b, $prefix );
		}

		return $prefix === $la || substr( $a, $prefix ) === substr( $b, $prefix + 1 );
	}

	/**
	 * @return array<string, int> Bitmask of positions for each ASCII byte in the pattern.
	 */
	private static function build_ascii_peq( string $pattern, int $m ): array {
		$peq = array();

		for ( $i = 0; $i < $m; $i++ ) {
			$ch         = $pattern[ $i ];
			$peq[ $ch ] = ( $peq[ $ch ] ?? 0 ) | ( 1 << $i );
		}

		return $peq;
	}

	/**
	 * @param list<string> $letters
	 *
	 * @return array<string, int> Bitmask of positions for each UTF-8 character in the pattern.
	 */
	private static function build_peq( array $letters, int $m ): array {
		$peq = array();

		for ( $i = 0; $i < $m; $i++ ) {
			$ch         = $letters[ $i ];
			$peq[ $ch ] = ( $peq[ $ch ] ?? 0 ) | ( 1 << $i );
		}

		return $peq;
	}

	/**
	 * Hyyro (2003) 64-bit bit-parallel Optimal String Alignment distance for ASCII strings (1 <= m <= 62).
	 *
	 * @param array<string, int> $peq
	 */
	private static function hyyro_ascii( array $peq, int $m, string $text, int $n ): int {
		$mask    = ( 1 << $m ) - 1;
		$vp      = $mask;
		$vn      = 0;
		$d0      = 0;
		$eq_prev = 0;
		$score   = $m;
		$high    = 1 << ( $m - 1 );

		for ( $j = 0; $j < $n; $j++ ) {
			$eq      = $peq[ $text[ $j ] ] ?? 0;
			$d0_prev = $d0;
			$t       = ( ( ( ~$d0_prev ) & $eq ) << 1 ) & $eq_prev;
			$d0      = ( ( ( ( ( $eq & $vp ) + $vp ) ^ $vp ) | $eq | $vn ) | $t ) & $mask;
			$hp      = ( $vn | ( ~( $d0 | $vp ) ) ) & $mask;
			$hn      = $d0 & $vp;

			if ( $hp & $high ) {
				++$score;
			} elseif ( $hn & $high ) {
				--$score;
			}

			$hp      = ( ( $hp << 1 ) | 1 ) & $mask;
			$hn      = ( $hn << 1 ) & $mask;
			$vp      = ( $hn | ( ~( $d0 | $hp ) ) ) & $mask;
			$vn      = $hp & $d0;
			$eq_prev = $eq;
		}

		return $score;
	}

	/**
	 * Hyyro (2003) 64-bit bit-parallel Optimal String Alignment distance for multibyte character arrays (1 <= m <= 62).
	 *
	 * @param array<string, int> $peq
	 * @param list<string>       $other
	 */
	private static function hyyro_array( array $peq, int $m, array $other ): int {
		$mask    = ( 1 << $m ) - 1;
		$vp      = $mask;
		$vn      = 0;
		$d0      = 0;
		$eq_prev = 0;
		$score   = $m;
		$high    = 1 << ( $m - 1 );

		foreach ( $other as $ch ) {
			$eq      = $peq[ $ch ] ?? 0;
			$d0_prev = $d0;
			$t       = ( ( ( ~$d0_prev ) & $eq ) << 1 ) & $eq_prev;
			$d0      = ( ( ( ( ( $eq & $vp ) + $vp ) ^ $vp ) | $eq | $vn ) | $t ) & $mask;
			$hp      = ( $vn | ( ~( $d0 | $vp ) ) ) & $mask;
			$hn      = $d0 & $vp;

			if ( $hp & $high ) {
				++$score;
			} elseif ( $hn & $high ) {
				--$score;
			}

			$hp      = ( ( $hp << 1 ) | 1 ) & $mask;
			$hn      = ( $hn << 1 ) & $mask;
			$vp      = ( $hn | ( ~( $d0 | $hp ) ) ) & $mask;
			$vn      = $hp & $d0;
			$eq_prev = $eq;
		}

		return $score;
	}

	/**
	 * Fallback dynamic-programming Optimal String Alignment distance for words longer than 62 characters or 32-bit PHP.
	 *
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
