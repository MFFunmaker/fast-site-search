<?php

namespace FastSiteSearch\Language\Domain;

/**
 * Every three characters in a row of a term. Two terms that share many of them are spelled alike.
 */
final readonly class Trigrams {

	/**
	 * The term's start counts twice and its end once, so "colt" gives __c, _co, col, olt and lt_. Terms hold no
	 * underscores of their own.
	 *
	 * @return list<string>
	 */
	public static function of( string $term ): array {
		$letters  = mb_str_split( "__{$term}_" );
		$trigrams = array();

		for ( $i = 0, $last = count( $letters ) - 2; $i < $last; $i++ ) {
			$trigrams[] = $letters[ $i ] . $letters[ $i + 1 ] . $letters[ $i + 2 ];
		}

		return array_values( array_unique( $trigrams ) );
	}
}
