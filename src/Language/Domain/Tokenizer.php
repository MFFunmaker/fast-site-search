<?php

namespace FastSiteSearch\Language\Domain;

/**
 * Splits text into terms: lowercase, without accents and punctuation. Posts and searches go through the same rules, or
 * they could never match.
 */
final readonly class Tokenizer {

	/** Longer strings are encoded data, not words. */
	public const int LONGEST = 64;

	/** "a-b-c-d-e" is a list or an address, not a word with several spellings. */
	private const int MOST_JOINED = 4;

	/** Scripts written without spaces between words. */
	private const string UNSPACED = '\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}';

	public function __construct(
		private AccentFolder $accents,
	) {}

	/**
	 * @return list<string> Every term to index, in order, repeats included.
	 */
	public function terms( string $text ): array {
		$terms = array();

		foreach ( $this->words( $text ) as $word ) {
			foreach ( $word->terms as $term ) {
				$terms[] = $term;
			}

			if ( $word->joined !== null ) {
				$terms[] = $word->joined;
			}
		}

		return $terms;
	}

	/**
	 * @return list<Word>
	 */
	public function words( string $text ): array {
		$text = mb_strtolower( $this->accents->fold( mb_scrub( $text ) ) );
		// "Browning's" is "browning", and "don't" is "dont".
		$text  = preg_replace( array( "/['’ʼ]s\b/u", "/(?<=\p{L})['’ʼ](?=\p{L})/u" ), '', $text );
		$words = array();

		preg_match_all( '~[\p{L}\p{N}\p{M}]+(?:[-_./][\p{L}\p{N}\p{M}]+)*~u', $text, $matches );

		foreach ( $matches[0] as $written ) {
			$parts = preg_split( '~[-_./]~', $written );
			$terms = array();

			foreach ( $parts as $part ) {
				array_push( $terms, ...$this->split_unspaced( $part ) );
			}

			$terms = array_values( array_filter( $terms, $this->is_word_length( ... ) ) );

			if ( $terms ) {
				$words[] = new Word( $terms, $this->joined( $written, $parts ) );
			}
		}

		return $words;
	}

	/**
	 * @param list<string> $parts
	 */
	private function joined( string $written, array $parts ): ?string {
		if ( count( $parts ) < 2 || count( $parts ) > self::MOST_JOINED ) {
			return null;
		}

		// "3.5" and "12/70" are one thing, but "end.Next" and "and/or" are two words.
		if ( preg_match( '~[./]~', $written ) && ! preg_match( '/\d/', $written ) ) {
			return null;
		}

		$joined = implode( '', $parts );

		return $this->is_word_length( $joined ) ? $joined : null;
	}

	/**
	 * Without spaces nothing shows where a word ends, so such text becomes every two characters in a row.
	 *
	 * @return list<string>
	 */
	private function split_unspaced( string $part ): array {
		if ( ! preg_match( '/[' . self::UNSPACED . ']/u', $part ) ) {
			return array( $part );
		}

		preg_match_all( '/[' . self::UNSPACED . ']+|[^' . self::UNSPACED . ']+/u', $part, $runs );
		$terms = array();

		foreach ( $runs[0] as $run ) {
			$letters = mb_str_split( $run );

			if ( count( $letters ) < 3 || ! preg_match( '/^[' . self::UNSPACED . ']/u', $run ) ) {
				$terms[] = $run;
				continue;
			}

			for ( $i = 0, $last = count( $letters ) - 1; $i < $last; $i++ ) {
				$terms[] = $letters[ $i ] . $letters[ $i + 1 ];
			}
		}

		return $terms;
	}

	private function is_word_length( string $term ): bool {
		return strlen( $term ) <= self::LONGEST || mb_strlen( $term ) <= self::LONGEST;
	}
}
