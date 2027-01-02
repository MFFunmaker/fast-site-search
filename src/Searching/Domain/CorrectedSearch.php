<?php

namespace IkesFastSiteSearch\Searching\Domain;

use IkesFastSiteSearch\Language\Domain\Analysis;
use IkesFastSiteSearch\Language\Domain\Tokenizer;

/**
 * What somebody typed, and which of its words were meant to be others. All the rest stays as it was typed.
 */
final readonly class CorrectedSearch {

	/** Letters, digits, and characters that are not seen but stand inside of words. */
	private const string LETTERS = '[\p{L}\p{M}\p{N}\p{Cf}]++';

	private const string WORD = self::LETTERS . "(?:['’ʼ]" . self::LETTERS . ')*+';

	/**
	 * @param list<array{string, string|null}> $parts Of what was typed, each with the word that was meant instead, if any.
	 */
	private function __construct(
		public array $parts,
	) {}

	/**
	 * @param array<int|string, string> $meant By misspelled term: the one that was looked for instead.
	 *
	 * @return self|null Null when nobody can say where such a word stands. In a script without spaces two characters were
	 *     corrected and not a word.
	 */
	public static function of( string $typed, array $meant, Analysis $analysis ): ?self {
		$tokenizer = $analysis->tokenizer;
		$by_stem   = array();
		$parts     = array();

		// Of "cabnet cabnets" only one was looked up.
		foreach ( $meant as $term => $word ) {
			$by_stem[ $analysis->stemmer->stem( (string) $term ) ] = $word;
		}

		foreach ( self::pieces( self::split( mb_scrub( $typed ), self::WORD ), $tokenizer ) as [ $piece, $term ] ) {
			$parts[] = array( $piece, $term === null ? null : $meant[ $term ] ?? $by_stem[ $analysis->stemmer->stem( $term ) ] ?? null );
		}

		return array_filter( array_column( $parts, 1 ), is_string( ... ) ) ? new self( $parts ) : null;
	}

	/**
	 * How a text writes a term, in small letters. The index has its terms without accents: "etagere" for "étagère".
	 *
	 * @return string|null Null when it doesn't have it as a single word.
	 */
	public static function written( string $term, string $text, Tokenizer $tokenizer ): ?string {
		// Of a long text, only the words need a closer look that begin with the same letter, or with one that can have an accent.
		$first = preg_quote( mb_substr( $term, 0, 1 ), '/' );
		$words = preg_grep( "/^(?:$first|[^\\x00-\\x7F])|['’ʼ]/iu", array_unique( self::split( mb_scrub( $text ), self::WORD ) ) );

		foreach ( self::pieces( $words, $tokenizer ) as [ $piece, $its_term ] ) {
			if ( $its_term === $term ) {
				// PHP leaves the dot of a Turkish "İ" behind the "i".
				return str_replace( "i\u{307}", 'i', mb_strtolower( $piece ) );
			}
		}

		return null;
	}

	/**
	 * @return array<int|string, string> By word as it was typed: the one that was meant.
	 */
	public function words(): array {
		return array_filter( array_column( $this->parts, 1, 0 ), is_string( ... ) );
	}

	/**
	 * @param array<string> $words And what is between them.
	 *
	 * @return iterable<array{string, string|null}> The same in order, each with its term if it is a word with a single one.
	 */
	private static function pieces( array $words, Tokenizer $tokenizer ): iterable {
		foreach ( $words as $word ) {
			$term  = self::term( $word, $tokenizer );
			$parts = array_map( fn ( string $part ) => array( $part, self::term( $part, $tokenizer ) ), self::split( $word, self::LETTERS ) );

			// "cabnet's" and the French "l'armoire" have more in them than the word, but "don't" is one.
			yield from in_array( $term, array_column( $parts, 1 ), true ) ? $parts : array( array( $word, $term ) );
		}
	}

	/**
	 * @param string $word As a pattern.
	 *
	 * @return list<string> The words and what is between them.
	 */
	private static function split( string $text, string $word ): array {
		return preg_split( "/($word)/u", $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
	}

	private static function term( string $text, Tokenizer $tokenizer ): ?string {
		$words = $tokenizer->words( $text );

		return count( $words ) === 1 && count( $words[0]->terms ) === 1 ? $words[0]->terms[0] : null;
	}
}
