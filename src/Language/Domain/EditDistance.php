<?php

namespace IkesFastSiteSearch\Language\Domain;

/**
 * Optimal String Alignment (OSA) edit distance shared by indexing typo lookup and search correction ranking.
 *
 * Uses native-C string operations (XOR strspn, levenshtein) for ASCII strings and Hyyro's (2003) 64-bit bit-parallel
 * OSA algorithm for multi-edit and UTF-8 strings, falling back to DP above 62 characters or on 32-bit PHP.
 */
final readonly class EditDistance {

	/**
	 * How many letters to add, remove, replace or swap to get from one word to the other (optimal string alignment).
	 */
	public static function between( string $from, string $to ): int {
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
	 * Filters candidate words to those within the given OSA edit budget in O(N*L) time.
	 *
	 * @param list<string> $candidates
	 *
	 * @return list<string>
	 */
	public static function within( string $word, array $candidates, int $edits ): array {
		if ( $edits < 1 || ! $candidates ) {
			return array();
		}

		$is_plain = preg_match( '/[\x80-\xFF]/', $word ) !== 1;
		$letters  = $is_plain ? null : mb_str_split( $word );
		$length   = $is_plain ? strlen( $word ) : count( $letters );

		if ( $length === 0 ) {
			return array_values( array_filter( $candidates, static fn ( string $candidate ) => mb_strlen( $candidate ) <= $edits ) );
		}

		$peq  = null;
		$kept = array();

		foreach ( $candidates as $candidate ) {
			if ( $is_plain && preg_match( '/[\x80-\xFF]/', $candidate ) !== 1 ) {
				$other_len = strlen( $candidate );

				if ( abs( $other_len - $length ) > $edits ) {
					continue;
				}

				if ( $edits === 1 ) {
					if ( $candidate === $word || self::is_ascii_osa_one( $word, $candidate, $length, $other_len ) ) {
						$kept[] = $candidate;
					}

					continue;
				}

				$lev = levenshtein( $word, $candidate );

				if ( $lev <= $edits ) {
					$kept[] = $candidate;
					continue;
				}

				if ( $lev > 2 * $edits ) {
					continue;
				}

				if ( $length <= 62 && PHP_INT_SIZE >= 8 ) {
					$peq ??= self::build_ascii_peq( $word, $length );

					if ( self::hyyro_ascii( $peq, $length, $candidate, $other_len ) <= $edits ) {
						$kept[] = $candidate;
					}
				} else {
					$letters ??= str_split( $word );

					if ( self::edits_between( $letters, str_split( $candidate ) ) <= $edits ) {
						$kept[] = $candidate;
					}
				}
			} else {
				$other_len = mb_strlen( $candidate );

				if ( abs( $other_len - $length ) > $edits ) {
					continue;
				}

				$letters ??= mb_str_split( $word );
				$other     = mb_str_split( $candidate );

				if ( $length <= 62 && PHP_INT_SIZE >= 8 ) {
					$peq ??= self::build_peq( $letters, $length );

					if ( self::hyyro_array( $peq, $length, $other ) <= $edits ) {
						$kept[] = $candidate;
					}
				} elseif ( self::edits_between( $letters, $other ) <= $edits ) {
					$kept[] = $candidate;
				}
			}
		}

		return $kept;
	}

	/**
	 * O(1) native-C check whether two distinct ASCII strings have Optimal String Alignment distance equal to 1
	 * (one substitution, insertion, deletion, or adjacent transposition).
	 */
	public static function is_ascii_osa_one( string $a, string $b, int $la, int $lb ): bool {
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
	public static function build_ascii_peq( string $pattern, int $m ): array {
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
	public static function build_peq( array $letters, int $m ): array {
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
	public static function hyyro_ascii( array $peq, int $m, string $text, int $n ): int {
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
	public static function hyyro_array( array $peq, int $m, array $other ): int {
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
	public static function edits_between( array $a, array $b ): int {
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
