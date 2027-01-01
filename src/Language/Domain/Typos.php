<?php

namespace IkesFastSiteSearch\Language\Domain;

/**
 * How many spelling mistakes are expected in a word of a given length. Indexing and searching share this rule so that
 * every misspelled word a search tries to correct can be reached through the words kept for typo lookup.
 */
final readonly class Typos {

	/** Shortest typed word corrected for one or two mistakes. */
	private const int FOR_ONE = 4;
	private const int FOR_TWO = 8;

	/**
	 * How many mistakes to look for in a typed word. None in a number, because "1917" is not a misspelled "1911", and
	 * none in a word so short that many others are near it.
	 */
	public static function allowed_for( string $typed ): int {
		$length = mb_strlen( $typed );

		return match ( true ) {
			$length < self::FOR_ONE || self::has_digit( $typed ) => 0,
			$length < self::FOR_TWO                              => 1,
			default                                              => 2,
		};
	}

	/**
	 * Maximum edit budget under which an indexed term can be reached by a misspelled word (0 when excluded from typo lookup).
	 */
	public static function indexed_for( string $term ): int {
		$length = mb_strlen( $term );

		return match ( true ) {
			$length < self::FOR_ONE - 1 || self::has_digit( $term ) => 0,
			$length < self::FOR_TWO - 2                             => 1,
			default                                                 => 2,
		};
	}

	private static function has_digit( string $word ): bool {
		return preg_match( '/\p{N}/u', $word ) === 1;
	}
}
