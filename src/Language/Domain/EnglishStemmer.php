<?php

namespace FastSiteSearch\Language\Domain;

/**
 * The Porter stemmer, with the small changes its author made later.
 *
 * M. F. Porter, An algorithm for suffix stripping, Program 14(3), 1980. https://tartarus.org/martin/PorterStemmer/
 *
 * The steps have the paper's numbers. A word's "measure" is how often a vowel is followed by a consonant in it, roughly
 * its number of syllables: a suffix is removed only when enough of the word is left.
 *
 * Porter's later algorithm, "English" or Porter 2, was tried as well. Over four collections of judged searches it ranked
 * no better, so the smaller one stayed.
 */
final readonly class EnglishStemmer implements Stemmer {

	/** They look like plurals and are not: "news" is not more than one "new". */
	private const array AS_THEY_ARE = array( 'andes', 'atlas', 'aws', 'bias', 'cosmos', 'gas', 'howe', 'ios', 'lens', 'news' );

	/** Longer suffixes come before the ones they end in. */
	private const array STEP_2 = array(
		'ational' => 'ate',
		'tional'  => 'tion',
		'enci'    => 'ence',
		'anci'    => 'ance',
		'izer'    => 'ize',
		'bli'     => 'ble',
		'alli'    => 'al',
		'entli'   => 'ent',
		'eli'     => 'e',
		'ousli'   => 'ous',
		'ization' => 'ize',
		'ation'   => 'ate',
		'ator'    => 'ate',
		'alism'   => 'al',
		'iveness' => 'ive',
		'fulness' => 'ful',
		'ousness' => 'ous',
		'aliti'   => 'al',
		'iviti'   => 'ive',
		'biliti'  => 'ble',
	);

	private const array STEP_3 = array(
		'icate' => 'ic',
		'ative' => '',
		'alize' => 'al',
		'iciti' => 'ic',
		'ical'  => 'ic',
		'ful'   => '',
		'ness'  => '',
	);

	private const array STEP_4 = array(
		'al',
		'ance',
		'ence',
		'er',
		'ic',
		'able',
		'ible',
		'ant',
		'ement',
		'ment',
		'ent',
		'sion',
		'tion',
		'ou',
		'ism',
		'ate',
		'iti',
		'ous',
		'ive',
		'ize',
	);

	public function name(): string {
		return 'english-2';
	}

	public function stem( string $term ): string {
		if ( strlen( $term ) < 3 || preg_match( '/[^a-z]/', $term ) || in_array( $term, self::AS_THEY_ARE, true ) ) {
			return $term;
		}

		$word = $this->step_1( $term );
		// Porter's own rule leaves "biology" and "biological" apart, because "bio" is too short for it.
		$word = str_ends_with( $word, 'logi' ) && $this->has_vowel( substr( $word, 0, -4 ) ) ? substr( $word, 0, -1 ) : $this->replace_suffix( $word, self::STEP_2 );
		$word = $this->replace_suffix( $word, self::STEP_3 );
		$word = $this->step_4( $word );

		return $this->step_5( $word );
	}

	/**
	 * Plurals, -ed, -ing and a final y.
	 */
	private function step_1( string $word ): string {
		if ( str_ends_with( $word, 'sses' ) || str_ends_with( $word, 'ies' ) ) {
			$word = substr( $word, 0, -2 );
		} elseif ( str_ends_with( $word, 's' ) && ! str_ends_with( $word, 'ss' ) ) {
			$word = substr( $word, 0, -1 );
		}

		if ( str_ends_with( $word, 'eed' ) ) {
			$word = $this->measure( substr( $word, 0, -3 ) ) > 0 ? substr( $word, 0, -1 ) : $word;
		} elseif ( preg_match( '/^(.+)(?:ed|ing)$/', $word, $match ) && $this->has_vowel( $match[1] ) ) {
			$word = $this->restore_ending( $match[1] );
		}

		if ( str_ends_with( $word, 'y' ) && $this->has_vowel( substr( $word, 0, -1 ) ) ) {
			$word = substr( $word, 0, -1 ) . 'i';
		}

		return $word;
	}

	/**
	 * After -ed or -ing: "hoping" is "hope", "hopping" is "hop".
	 */
	private function restore_ending( string $word ): string {
		if ( preg_match( '/(?:at|bl|iz)$/', $word ) ) {
			return $word . 'e';
		}

		if ( $this->ends_in_double_consonant( $word ) && ! preg_match( '/[lsz]$/', $word ) ) {
			return substr( $word, 0, -1 );
		}

		return $this->measure( $word ) === 1 && $this->ends_short( $word ) ? $word . 'e' : $word;
	}

	/**
	 * @param array<string, string> $suffixes
	 */
	private function replace_suffix( string $word, array $suffixes ): string {
		foreach ( $suffixes as $suffix => $replacement ) {
			if ( str_ends_with( $word, $suffix ) ) {
				$stem = substr( $word, 0, -strlen( $suffix ) );

				return $this->measure( $stem ) > 0 ? $stem . $replacement : $word;
			}
		}

		return $word;
	}

	private function step_4( string $word ): string {
		foreach ( self::STEP_4 as $suffix ) {
			if ( str_ends_with( $word, $suffix ) ) {
				// -ion goes only after an s or a t, which stays.
				$stem = substr( $word, 0, -strlen( str_ends_with( $suffix, 'ion' ) ? 'ion' : $suffix ) );

				return $this->measure( $stem ) > 1 ? $stem : $word;
			}
		}

		return $word;
	}

	/**
	 * A final -e and a double l.
	 */
	private function step_5( string $word ): string {
		$measure = $this->measure( $word );

		if ( str_ends_with( $word, 'e' ) ) {
			$stem = substr( $word, 0, -1 );
			$left = $this->measure( $stem );

			if ( $left > 1 || ( $left === 1 && ! $this->ends_short( $stem ) ) ) {
				$word = $stem;
			}
		}

		return $measure > 1 && str_ends_with( $word, 'll' ) ? substr( $word, 0, -1 ) : $word;
	}

	private function measure( string $word ): int {
		return substr_count( $this->shape( $word ), 'vc' );
	}

	private function has_vowel( string $word ): bool {
		return str_contains( $this->shape( $word ), 'v' );
	}

	private function ends_in_double_consonant( string $word ): bool {
		return strlen( $word ) > 1 && $word[-1] === $word[-2] && str_ends_with( $this->shape( $word ), 'c' );
	}

	/**
	 * Whether the word ends in a consonant, a vowel and a consonant other than w, x and y, as "hop" does.
	 */
	private function ends_short( string $word ): bool {
		return str_ends_with( $this->shape( $word ), 'cvc' ) && ! preg_match( '/[wxy]$/', $word );
	}

	/**
	 * The word with each vowel as v and each consonant as c. A y is a vowel after a consonant.
	 */
	private function shape( string $word ): string {
		$shape = strtr( $word, 'aeioubcdfghjklmnpqrstvwxz', 'vvvvvcccccccccccccccccccc' );

		for ( $i = 0, $length = strlen( $shape ); $i < $length; $i++ ) {
			if ( $shape[ $i ] === 'y' ) {
				$shape[ $i ] = $i > 0 && $shape[ $i - 1 ] === 'c' ? 'v' : 'c';
			}
		}

		return $shape;
	}
}
