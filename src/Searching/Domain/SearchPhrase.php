<?php

namespace IkesFastSiteSearch\Searching\Domain;

use IkesFastSiteSearch\Language\Domain\Stemmer;
use IkesFastSiteSearch\Language\Domain\Word;

/**
 * What a visitor typed, as the words to look for.
 */
final readonly class SearchPhrase {

	/** Longer searches find nothing better, only slower. */
	private const int MOST_WORDS = 20;

	/**
	 * @param list<TypedWord> $words
	 */
	private function __construct(
		public array $words,
	) {}

	/**
	 * @param list<Word> $words In the order in which they were typed.
	 */
	public static function of( array $words, Stemmer $stemmer ): self {
		$typed = array();

		// "gun" and "guns" ask for the same thing, and it should not count twice.
		foreach ( $words as $i => $word ) {
			$stem = implode( ' ', array_map( $stemmer->stem( ... ), $word->terms ) );

			// Results may show while someone is typing, so the last word can be the beginning of a longer one.
			if ( $i === array_key_last( $words ) ) {
				$typed[ $stem ] = new TypedWord( $word, true );
			} else {
				$typed[ $stem ] ??= new TypedWord( $word, false );
			}
		}

		$kept  = array();
		$terms = 0;

		foreach ( $typed as $item ) {
			$needed = count( $item->word->terms );

			// Cap both word count and expanded hyphenated terms so compound words cannot multiply dictionary/typo work.
			if ( $kept && ( count( $kept ) >= self::MOST_WORDS || $terms + $needed > self::MOST_WORDS ) ) {
				break;
			}

			$kept[] = $item;
			$terms += $needed;
		}

		return new self( $kept );
	}
}
