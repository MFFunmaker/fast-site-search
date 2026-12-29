<?php

namespace FastSiteSearch\Searching\Domain;

use FastSiteSearch\Language\Domain\Stemmer;
use FastSiteSearch\Language\Domain\Tokenizer;

/**
 * What else to look for when a word is typed. This holds for all forms of the word: a synonym of "gun" is one of "guns"
 * too.
 */
final readonly class Synonyms {

	/**
	 * @param array<int|string, list<string>> $synonyms By stem.
	 */
	private function __construct(
		private array $synonyms = array(),
	) {}

	/**
	 * @param array<int|string, array<string>> $written By word, as people write them. Those of several words are left out.
	 */
	public static function of( array $written, Tokenizer $tokenizer, Stemmer $stemmer ): self {
		$synonyms = array();

		foreach ( $written as $word => $others ) {
			$term = self::term( (string) $word, $tokenizer );

			foreach ( $term === null ? array() : $others as $other ) {
				$synonym = self::term( $other, $tokenizer );

				if ( $synonym !== null ) {
					$synonyms[ $stemmer->stem( $term ) ][] = $synonym;
				}
			}
		}

		return new self( $synonyms );
	}

	public static function none(): self {
		return new self();
	}

	/**
	 * @return list<string>
	 */
	public function for_stem( string $stem ): array {
		return $this->synonyms[ $stem ] ?? array();
	}

	/**
	 * @return string|null The one term that stands for all of it, such as "wifi" for "Wi-Fi".
	 */
	private static function term( string $written, Tokenizer $tokenizer ): ?string {
		$words = $tokenizer->words( $written );

		return count( $words ) === 1 ? $words[0]->whole ?? $words[0]->terms[0] : null;
	}
}
