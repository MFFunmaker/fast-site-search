<?php

namespace IkesFastSiteSearch\Indexing\Domain;

use IkesFastSiteSearch\Language\Domain\Typos;

/**
 * Finds words that are spelled alike without comparing a word with every other one.
 *
 * When some letters are taken out of two words that differ in only one or two places, both leave the same. So each word
 * is filed under everything that it leaves, and a misspelled word is looked up under all that it leaves. (Bocek, Hunt
 * and Stiller, Fast similarity search in large dictionaries, 2007.)
 */
final readonly class Deletions {

	/** Only the beginning is looked at, or a long word would be in too many places. */
	private const int LETTERS = 7;

	/**
	 * In how many places a word may be misspelled and still be found.
	 */
	public static function edits_for( string $term ): int {
		return Typos::indexed_for( $term );
	}

	/**
	 * @return list<string> What the term's beginning leaves when up to so many letters are taken out.
	 */
	public static function of( string $term, int $edits ): array {
		$prefix  = mb_substr( $term, 0, self::LETTERS );
		$all     = array( $prefix => true );
		$letters = mb_str_split( $prefix );
		$length  = count( $letters );

		if ( $edits >= 1 ) {
			for ( $i = 0; $i < $length; $i++ ) {
				$one         = implode( '', array_slice( $letters, 0, $i ) ) . implode( '', array_slice( $letters, $i + 1 ) );
				$all[ $one ] = true;

				if ( $edits >= 2 ) {
					for ( $j = $i + 1; $j < $length; $j++ ) {
						$two         = implode( '', array_slice( $letters, 0, $i ) ) . implode( '', array_slice( $letters, $i + 1, $j - $i - 1 ) ) . implode( '', array_slice( $letters, $j + 1 ) );
						$all[ $two ] = true;
					}
				}
			}
		}

		return array_map( strval( ... ), array_keys( $all ) );
	}
}
