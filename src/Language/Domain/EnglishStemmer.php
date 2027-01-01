<?php

namespace IkesFastSiteSearch\Language\Domain;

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
	private const array AS_THEY_ARE = array(
		'andes'  => true,
		'atlas'  => true,
		'aws'    => true,
		'bias'   => true,
		'cosmos' => true,
		'gas'    => true,
		'howe'   => true,
		'ios'    => true,
		'lens'   => true,
		'news'   => true,
	);

	public function name(): string {
		return 'english-2';
	}

	public function stem( string $term ): string {
		$len = strlen( $term );

		if ( $len < 3 || strspn( $term, 'abcdefghijklmnopqrstuvwxyz' ) !== $len || isset( self::AS_THEY_ARE[ $term ] ) ) {
			return $term;
		}

		$word = $this->step_1( $term );
		$word = $this->step_2( $word );
		$word = $this->step_3( $word );
		$word = $this->step_4( $word );

		return $this->step_5( $word );
	}

	/**
	 * Plurals, -ed, -ing and a final y.
	 */
	private function step_1( string $word ): string {
		$last = $word[-1];

		if ( $last === 's' ) {
			if ( str_ends_with( $word, 'sses' ) || str_ends_with( $word, 'ies' ) ) {
				$word = substr( $word, 0, -2 );
			} elseif ( $word[-2] !== 's' ) {
				$word = substr( $word, 0, -1 );
			}
		}

		$last = $word[-1];

		if ( $last === 'd' && str_ends_with( $word, 'ed' ) ) {
			if ( str_ends_with( $word, 'eed' ) ) {
				$word = $this->measure( substr( $word, 0, -3 ) ) > 0 ? substr( $word, 0, -1 ) : $word;
			} else {
				$stem = substr( $word, 0, -2 );

				if ( $stem !== '' && $this->has_vowel( $stem ) ) {
					$word = $this->restore_ending( $stem );
				}
			}
		} elseif ( $last === 'g' && str_ends_with( $word, 'ing' ) ) {
			$stem = substr( $word, 0, -3 );

			if ( $stem !== '' && $this->has_vowel( $stem ) ) {
				$word = $this->restore_ending( $stem );
			}
		}

		if ( $word[-1] === 'y' && $this->has_vowel( substr( $word, 0, -1 ) ) ) {
			$word[-1] = 'i';
		}

		return $word;
	}

	/**
	 * After -ed or -ing: "hoping" is "hope", "hopping" is "hop".
	 */
	private function restore_ending( string $word ): string {
		$len = strlen( $word );

		if ( $len >= 2 ) {
			$tail = substr( $word, -2 );

			if ( $tail === 'at' || $tail === 'bl' || $tail === 'iz' ) {
				return $word . 'e';
			}

			$last = $word[-1];

			if ( $last === $word[-2] && $last !== 'l' && $last !== 's' && $last !== 'z' && $this->ends_in_double_consonant( $word ) ) {
				return substr( $word, 0, -1 );
			}
		}

		return $this->measure( $word ) === 1 && $this->ends_short( $word ) ? $word . 'e' : $word;
	}

	/**
	 * Step 2 using Martin Porter's penultimate-letter dispatch switch (O(1) branch instead of 20 linear checks).
	 */
	private function step_2( string $word ): string {
		$len = strlen( $word );

		if ( $len < 4 ) {
			return $word;
		}

		// Porter's own rule leaves "biology" and "biological" apart, because "bio" is too short for it.
		if ( $word[-1] === 'i' && str_ends_with( $word, 'logi' ) && $this->has_vowel( substr( $word, 0, -4 ) ) ) {
			return substr( $word, 0, -1 );
		}

		switch ( $word[-2] ) {
			case 'a':
				if ( str_ends_with( $word, 'ational' ) ) {
					return $this->replace_if_m0( $word, 7, 'ate' );
				}
				if ( str_ends_with( $word, 'tional' ) ) {
					return $this->replace_if_m0( $word, 6, 'tion' );
				}
				break;
			case 'c':
				if ( str_ends_with( $word, 'enci' ) ) {
					return $this->replace_if_m0( $word, 4, 'ence' );
				}
				if ( str_ends_with( $word, 'anci' ) ) {
					return $this->replace_if_m0( $word, 4, 'ance' );
				}
				break;
			case 'e':
				if ( str_ends_with( $word, 'izer' ) ) {
					return $this->replace_if_m0( $word, 4, 'ize' );
				}
				break;
			case 'l':
				if ( str_ends_with( $word, 'bli' ) ) {
					return $this->replace_if_m0( $word, 3, 'ble' );
				}
				if ( str_ends_with( $word, 'alli' ) ) {
					return $this->replace_if_m0( $word, 4, 'al' );
				}
				if ( str_ends_with( $word, 'entli' ) ) {
					return $this->replace_if_m0( $word, 5, 'ent' );
				}
				if ( str_ends_with( $word, 'eli' ) ) {
					return $this->replace_if_m0( $word, 3, 'e' );
				}
				if ( str_ends_with( $word, 'ousli' ) ) {
					return $this->replace_if_m0( $word, 5, 'ous' );
				}
				break;
			case 'o':
				if ( str_ends_with( $word, 'ization' ) ) {
					return $this->replace_if_m0( $word, 7, 'ize' );
				}
				if ( str_ends_with( $word, 'ation' ) ) {
					return $this->replace_if_m0( $word, 5, 'ate' );
				}
				if ( str_ends_with( $word, 'ator' ) ) {
					return $this->replace_if_m0( $word, 4, 'ate' );
				}
				break;
			case 's':
				if ( str_ends_with( $word, 'alism' ) ) {
					return $this->replace_if_m0( $word, 5, 'al' );
				}
				if ( str_ends_with( $word, 'iveness' ) ) {
					return $this->replace_if_m0( $word, 7, 'ive' );
				}
				if ( str_ends_with( $word, 'fulness' ) ) {
					return $this->replace_if_m0( $word, 7, 'ful' );
				}
				if ( str_ends_with( $word, 'ousness' ) ) {
					return $this->replace_if_m0( $word, 7, 'ous' );
				}
				break;
			case 't':
				if ( str_ends_with( $word, 'aliti' ) ) {
					return $this->replace_if_m0( $word, 5, 'al' );
				}
				if ( str_ends_with( $word, 'iviti' ) ) {
					return $this->replace_if_m0( $word, 5, 'ive' );
				}
				if ( str_ends_with( $word, 'biliti' ) ) {
					return $this->replace_if_m0( $word, 6, 'ble' );
				}
				break;
		}

		return $word;
	}

	/**
	 * Step 3 using final-letter dispatch.
	 */
	private function step_3( string $word ): string {
		if ( strlen( $word ) < 4 ) {
			return $word;
		}

		switch ( $word[-1] ) {
			case 'e':
				if ( str_ends_with( $word, 'icate' ) ) {
					return $this->replace_if_m0( $word, 5, 'ic' );
				}
				if ( str_ends_with( $word, 'ative' ) ) {
					return $this->replace_if_m0( $word, 5, '' );
				}
				if ( str_ends_with( $word, 'alize' ) ) {
					return $this->replace_if_m0( $word, 5, 'al' );
				}
				break;
			case 'i':
				if ( str_ends_with( $word, 'iciti' ) ) {
					return $this->replace_if_m0( $word, 5, 'ic' );
				}
				break;
			case 'l':
				if ( str_ends_with( $word, 'ical' ) ) {
					return $this->replace_if_m0( $word, 4, 'ic' );
				}
				if ( str_ends_with( $word, 'ful' ) ) {
					return $this->replace_if_m0( $word, 3, '' );
				}
				break;
			case 's':
				if ( str_ends_with( $word, 'ness' ) ) {
					return $this->replace_if_m0( $word, 4, '' );
				}
				break;
		}

		return $word;
	}

	/**
	 * Step 4 using Martin Porter's penultimate-letter dispatch switch.
	 */
	private function step_4( string $word ): string {
		if ( strlen( $word ) < 4 ) {
			return $word;
		}

		$cut = 0;

		switch ( $word[-2] ) {
			case 'a':
				if ( str_ends_with( $word, 'al' ) ) {
					$cut = 2;
				}
				break;
			case 'c':
				if ( str_ends_with( $word, 'ance' ) || str_ends_with( $word, 'ence' ) ) {
					$cut = 4;
				}
				break;
			case 'e':
				if ( str_ends_with( $word, 'er' ) ) {
					$cut = 2;
				}
				break;
			case 'i':
				if ( str_ends_with( $word, 'ic' ) ) {
					$cut = 2;
				}
				break;
			case 'l':
				if ( str_ends_with( $word, 'able' ) || str_ends_with( $word, 'ible' ) ) {
					$cut = 4;
				}
				break;
			case 'n':
				if ( str_ends_with( $word, 'ement' ) ) {
					$cut = 5;
				} elseif ( str_ends_with( $word, 'ment' ) ) {
					$cut = 4;
				} elseif ( str_ends_with( $word, 'ant' ) || str_ends_with( $word, 'ent' ) ) {
					$cut = 3;
				}
				break;
			case 'o':
				// -ion goes only after an s or a t, which stays.
				if ( str_ends_with( $word, 'sion' ) || str_ends_with( $word, 'tion' ) ) {
					$cut = 3;
				} elseif ( str_ends_with( $word, 'ou' ) ) {
					$cut = 2;
				}
				break;
			case 's':
				if ( str_ends_with( $word, 'ism' ) ) {
					$cut = 3;
				}
				break;
			case 't':
				if ( str_ends_with( $word, 'ate' ) || str_ends_with( $word, 'iti' ) ) {
					$cut = 3;
				}
				break;
			case 'u':
				if ( str_ends_with( $word, 'ous' ) ) {
					$cut = 3;
				}
				break;
			case 'v':
				if ( str_ends_with( $word, 'ive' ) ) {
					$cut = 3;
				}
				break;
			case 'z':
				if ( str_ends_with( $word, 'ize' ) ) {
					$cut = 3;
				}
				break;
		}

		if ( $cut === 0 ) {
			return $word;
		}

		$stem = substr( $word, 0, -$cut );

		return $this->measure( $stem ) > 1 ? $stem : $word;
	}

	/**
	 * A final -e and a double l.
	 */
	private function step_5( string $word ): string {
		if ( $word[-1] === 'e' ) {
			$stem = substr( $word, 0, -1 );
			$left = $this->measure( $stem );

			if ( $left > 1 || ( $left === 1 && ! $this->ends_short( $stem ) ) ) {
				$word = $stem;
			}
		}

		return str_ends_with( $word, 'll' ) && $this->measure( $word ) > 1 ? substr( $word, 0, -1 ) : $word;
	}

	private function replace_if_m0( string $word, int $cut, string $replacement ): string {
		$stem = substr( $word, 0, -$cut );

		return $this->measure( $stem ) > 0 ? $stem . $replacement : $word;
	}

	private function measure( string $word ): int {
		return substr_count( $this->shape( $word ), 'vc' );
	}

	private function has_vowel( string $word ): bool {
		if ( strpbrk( $word, 'aeiou' ) !== false ) {
			return true;
		}

		return str_contains( $word, 'y' ) && str_contains( $this->shape( $word ), 'v' );
	}

	private function ends_in_double_consonant( string $word ): bool {
		return strlen( $word ) > 1 && $word[-1] === $word[-2] && str_ends_with( $this->shape( $word ), 'cc' );
	}

	/**
	 * Whether the word ends in a consonant, a vowel and a consonant other than w, x and y, as "hop" does.
	 */
	private function ends_short( string $word ): bool {
		$last = $word !== '' ? $word[-1] : '';

		return $last !== 'w' && $last !== 'x' && $last !== 'y' && str_ends_with( $this->shape( $word ), 'cvc' );
	}

	/**
	 * The word with each vowel as v and each consonant as c. A y is a vowel after a consonant.
	 */
	private function shape( string $word ): string {
		$shape = strtr( $word, 'aeioubcdfghjklmnpqrstvwxz', 'vvvvvcccccccccccccccccccc' );

		if ( str_contains( $shape, 'y' ) ) {
			for ( $i = 0, $length = strlen( $shape ); $i < $length; $i++ ) {
				if ( $shape[ $i ] === 'y' ) {
					$shape[ $i ] = $i > 0 && $shape[ $i - 1 ] === 'c' ? 'v' : 'c';
				}
			}
		}

		return $shape;
	}
}
