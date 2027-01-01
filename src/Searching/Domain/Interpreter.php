<?php

namespace IkesFastSiteSearch\Searching\Domain;

use IkesFastSiteSearch\Language\Domain\Stemmer;

/**
 * Finds out which of the site's terms may be meant by the words of a search.
 */
final readonly class Interpreter {

	/** One letter begins too many words to mean any of them. */
	private const int SHORTEST_BEGINNING = 2;

	public function __construct(
		private Dictionary $dictionary,
		private Stemmer $stemmer,
		private Spelling $spelling,
	) {}

	/**
	 * @param bool $is_doubtful Whether words that the site has may be misspelled as well.
	 *
	 * @return list<Clause> None for a word that the site has nothing like, so it doesn't keep the others from being found.
	 */
	public function read( SearchPhrase $phrase, Synonyms $synonyms, bool $is_doubtful = false ): array {
		$stem_cache = array();
		$forms      = $this->forms( $phrase, $synonyms, $stem_cache );
		$clauses    = array();

		foreach ( $phrase->words as $typed ) {
			array_push( $clauses, ...$this->clauses( $typed, $synonyms, $forms, $is_doubtful, $stem_cache ) );
		}

		return $clauses;
	}

	/**
	 * @param array<int|string, list<KnownTerm>> $forms      By stem.
	 * @param array<string, string>              $stem_cache Memoized stem per term.
	 *
	 * @return list<Clause>
	 */
	private function clauses( TypedWord $typed, Synonyms $synonyms, array $forms, bool $is_doubtful, array &$stem_cache ): array {
		$word = $typed->word;

		if ( $word->is_start ) {
			return self::clause( $word->terms[0], array( $this->starting_with( $word->terms[0] ) ) );
		}

		$whole = $word->whole === null ? Reading::empty() : $this->reading( $word->whole, $typed->may_be_unfinished, $synonyms, $forms, $stem_cache );

		// The parts of a number mean something else, so they are only looked for when the site doesn't have the whole.
		if ( $word->is_number && ! $whole->is_empty() ) {
			return self::clause( $word->whole, array( $whole ) );
		}

		$clauses = array();
		$last    = count( $word->terms ) - 1;

		foreach ( $word->terms as $i => $term ) {
			$reading = $this->reading( $term, $typed->may_be_unfinished && $i === $last, $synonyms, $forms, $stem_cache );

			if ( $is_doubtful || ( $reading->is_empty() && $whole->is_empty() ) ) {
				$reading = $this->with_corrections( $term, $reading );
			}

			array_push( $clauses, ...self::clause( $term, array( $reading, $whole ), 1 / ( $last + 1 ) ) );
		}

		return $clauses;
	}

	/**
	 * @param array<int|string, list<KnownTerm>> $forms      By stem.
	 * @param array<string, string>              $stem_cache Memoized stem per term.
	 */
	private function reading( string $term, bool $may_be_unfinished, Synonyms $synonyms, array $forms, array &$stem_cache ): Reading {
		$reading = Reading::empty();
		$stem    = $stem_cache[ $term ] ??= $this->stemmer->stem( $term );
		$exact   = array();
		$others  = array();

		foreach ( $forms[ $stem ] ?? array() as $known ) {
			if ( $known->text === $term ) {
				$exact[] = $known;
			} else {
				$others[] = $known;
			}
		}

		if ( $exact ) {
			$reading = $reading->with_all( $exact, Closeness::SAME );
		}

		if ( $others ) {
			$reading = $reading->with_all( $others, Closeness::OTHER_FORM );
		}

		foreach ( $synonyms->for_stem( $stem ) as $synonym ) {
			$syn_stem = $stem_cache[ $synonym ] ??= $this->stemmer->stem( $synonym );
			$reading  = $reading->with_all( $forms[ $syn_stem ] ?? array(), Closeness::SYNONYM );
		}

		if ( $may_be_unfinished && mb_strlen( $term ) >= self::SHORTEST_BEGINNING ) {
			$reading = $reading->with_all( $this->dictionary->starting_with( $term ), Closeness::BEGINNING );
		}

		return $reading;
	}

	private function starting_with( string $character ): Reading {
		return Reading::empty()->with_all( $this->dictionary->starting_with( $character ), Closeness::SAME );
	}

	/**
	 * The word that was meant stands for its other forms too, as it would if it had been typed right.
	 * Uses two-phase 1-edit-first lookup when 2 edits are allowed: 80%+ of typos are 1 edit, and 1-edit matches always
	 * beat 2-edit matches, avoiding the 21-bucket 2-edit lookup whenever a 1-edit correction exists.
	 */
	private function with_corrections( string $term, Reading $reading ): Reading {
		$edits = $this->spelling->most_edits( $term );

		if ( ! $edits ) {
			return $reading;
		}

		$corrections = array();

		if ( $edits >= 2 ) {
			$one_edit = $this->spelling->corrections_within( $term, $this->dictionary->near( $term, 1 ), 1 );

			if ( $one_edit ) {
				$corrections = $one_edit;
			}
		}

		if ( ! $corrections ) {
			$corrections = $this->spelling->corrections( $term, $this->dictionary->near( $term, $edits ) );
		}

		$stems = array_values( array_unique( array_map( fn ( KnownTerm $known ) => $this->stemmer->stem( $known->text ), $corrections ) ) );

		if ( $stems ) {
			$this->dictionary->prefetch( $stems, array() );
		}

		$forms = $stems ? $this->dictionary->with_stems( $stems ) : array();

		return $reading->with_all( array( ...$corrections, ...$forms ), Closeness::MISSPELLED );
	}

	/**
	 * All forms of the typed words and their synonyms, prefetching any unfinished prefix beginnings in the same round-trip.
	 *
	 * @param array<string, string> $stem_cache Memoized stem per term.
	 *
	 * @return array<int|string, list<KnownTerm>> By stem.
	 */
	private function forms( SearchPhrase $phrase, Synonyms $synonyms, array &$stem_cache ): array {
		$stems      = array();
		$beginnings = array();
		$forms      = array();

		foreach ( $phrase->words as $typed ) {
			$word = $typed->word;

			if ( $word->is_start ) {
				$beginnings[] = $word->terms[0];
				continue;
			}

			foreach ( array_filter( array( ...$word->terms, $word->whole ), is_string( ... ) ) as $term ) {
				$stem    = $stem_cache[ $term ] ??= $this->stemmer->stem( $term );
				$stems[] = $stem;

				foreach ( $synonyms->for_stem( $stem ) as $synonym ) {
					$stems[] = $stem_cache[ $synonym ] ??= $this->stemmer->stem( $synonym );
				}
			}

			if ( $typed->may_be_unfinished ) {
				if ( $word->whole !== null && mb_strlen( $word->whole ) >= self::SHORTEST_BEGINNING ) {
					$beginnings[] = $word->whole;
				}

				if ( ! $word->is_number ) {
					$last = $word->terms[ count( $word->terms ) - 1 ];

					if ( mb_strlen( $last ) >= self::SHORTEST_BEGINNING ) {
						$beginnings[] = $last;
					}
				}
			}
		}

		$stems      = array_values( array_unique( $stems ) );
		$beginnings = array_values( array_unique( $beginnings ) );

		if ( $stems || $beginnings ) {
			$this->dictionary->prefetch( $stems, $beginnings );
		}

		foreach ( $this->dictionary->with_stems( $stems ) as $known ) {
			$forms[ $known->stem ][] = $known;
		}

		return $forms;
	}

	/**
	 * @param list<Reading> $readings
	 *
	 * @return list<Clause> One, or none when all readings are empty.
	 */
	private static function clause( string $word, array $readings, float $share = 1 ): array {
		$readings = array_values( array_filter( $readings, fn ( Reading $reading ) => ! $reading->is_empty() ) );

		return $readings ? array( new Clause( $word, $readings, $share ) ) : array();
	}
}
