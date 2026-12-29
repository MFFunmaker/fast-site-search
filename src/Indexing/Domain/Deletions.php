<?php

namespace FastSiteSearch\Indexing\Domain;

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
	 * In how many places a word may be misspelled and still be found. A search looks for a word with two mistakes only
	 * when it has at least eight letters, so the word that was meant has at least six.
	 */
	public static function edits_for( string $term ): int {
		$length = mb_strlen( $term );

		return match ( true ) {
			// A number is never corrected: "1917" is not a misspelled "1911".
			$length < 3 || preg_match( '/\p{N}/u', $term ) === 1 => 0,
			$length < 6                                          => 1,
			default                                              => 2,
		};
	}

	/**
	 * @return list<string> What the term's beginning leaves when up to so many letters are taken out.
	 */
	public static function of( string $term, int $edits ): array {
		$all  = array( mb_substr( $term, 0, self::LETTERS ) => true );
		$last = $all;

		for ( ; $edits > 0; $edits-- ) {
			$shorter = array();

			foreach ( array_keys( $last ) as $text ) {
				$letters = mb_str_split( (string) $text );

				foreach ( array_keys( $letters ) as $i ) {
					$left = $letters;
					unset( $left[ $i ] );
					$shorter[ implode( '', $left ) ] = true;
				}
			}

			$all += $shorter;
			$last = $shorter;
		}

		return array_map( strval( ... ), array_keys( $all ) );
	}
}
