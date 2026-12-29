<?php

namespace FastSiteSearch\Searching\Domain;

use FastSiteSearch\Language\Domain\Word;

/**
 * What a visitor typed, as the words to look for.
 */
final readonly class SearchPhrase {

	/** More words only make a search slower: ten already describe one post. */
	private const int MOST_WORDS = 10;

	/** One letter begins too many words to mean any of them. */
	private const int SHORTEST_BEGINNING = 2;

	/**
	 * @param list<TypedWord> $words
	 */
	private function __construct(
		public array $words,
	) {}

	/**
	 * @param list<Word> $words
	 */
	public static function of( array $words ): self {
		$typed = array();

		foreach ( $words as $word ) {
			foreach ( $word->terms as $term ) {
				$typed[ $term ] ??= array( $term, $word->joined );
			}
		}

		$typed = array_slice( array_values( $typed ), 0, self::MOST_WORDS );
		$last  = count( $typed ) - 1;

		return new self(
			array_map(
				// Results may show while someone types, so the last word can be the beginning of a longer one.
				fn ( array $word, int $i ) => new TypedWord( $word[0], $word[1], $i === $last && mb_strlen( $word[0] ) >= self::SHORTEST_BEGINNING ),
				$typed,
				array_keys( $typed ),
			)
		);
	}
}
