<?php

namespace FastSiteSearch\Searching\Domain;

use FastSiteSearch\Language\Domain\Stemmer;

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
		$forms   = $this->forms( $phrase, $synonyms );
		$clauses = array();

		foreach ( $phrase->words as $typed ) {
			array_push( $clauses, ...$this->clauses( $typed, $synonyms, $forms, $is_doubtful ) );
		}

		return $clauses;
	}

	/**
	 * @param array<int|string, list<KnownTerm>> $forms By stem.
	 *
	 * @return list<Clause>
	 */
	private function clauses( TypedWord $typed, Synonyms $synonyms, array $forms, bool $is_doubtful ): array {
		$word = $typed->word;

		if ( $word->is_start ) {
			return self::clause( $word->terms[0], array( $this->starting_with( $word->terms[0] ) ) );
		}

		$whole = $word->whole === null ? new Reading() : $this->reading( $word->whole, $typed->may_be_unfinished, $synonyms, $forms );

		// The parts of a number mean something else, so they are only looked for when the site doesn't have the whole.
		if ( $word->is_number && ! $whole->is_empty() ) {
			return self::clause( $word->whole, array( $whole ) );
		}

		$clauses = array();
		$last    = count( $word->terms ) - 1;

		foreach ( $word->terms as $i => $term ) {
			$reading = $this->reading( $term, $typed->may_be_unfinished && $i === $last, $synonyms, $forms );

			if ( $is_doubtful || ( $reading->is_empty() && $whole->is_empty() ) ) {
				$this->add_corrections( $term, $reading );
			}

			array_push( $clauses, ...self::clause( $term, array( $reading, $whole ), 1 / ( $last + 1 ) ) );
		}

		return $clauses;
	}

	/**
	 * @param array<int|string, list<KnownTerm>> $forms By stem.
	 */
	private function reading( string $term, bool $may_be_unfinished, Synonyms $synonyms, array $forms ): Reading {
		$reading = new Reading();
		$stem    = $this->stemmer->stem( $term );

		foreach ( $forms[ $stem ] ?? array() as $known ) {
			$reading->add( $known, $known->text === $term ? Closeness::SAME : Closeness::OTHER_FORM );
		}

		foreach ( $synonyms->for_stem( $stem ) as $synonym ) {
			foreach ( $forms[ $this->stemmer->stem( $synonym ) ] ?? array() as $known ) {
				$reading->add( $known, Closeness::SYNONYM );
			}
		}

		if ( $may_be_unfinished && mb_strlen( $term ) >= self::SHORTEST_BEGINNING ) {
			foreach ( $this->dictionary->starting_with( $term ) as $known ) {
				$reading->add( $known, Closeness::BEGINNING );
			}
		}

		return $reading;
	}

	private function starting_with( string $character ): Reading {
		$reading = new Reading();

		foreach ( $this->dictionary->starting_with( $character ) as $known ) {
			$reading->add( $known, Closeness::SAME );
		}

		return $reading;
	}

	private function add_corrections( string $term, Reading $reading ): void {
		$edits = $this->spelling->most_edits( $term );

		foreach ( $edits ? $this->spelling->corrections( $term, $this->dictionary->near( $term, $edits ) ) : array() as $known ) {
			$reading->add( $known, Closeness::MISSPELLED );
		}
	}

	/**
	 * All forms of the typed words and their synonyms, with one look at the dictionary.
	 *
	 * @return array<int|string, list<KnownTerm>> By stem.
	 */
	private function forms( SearchPhrase $phrase, Synonyms $synonyms ): array {
		$stems = array();
		$forms = array();

		foreach ( $phrase->words as $typed ) {
			foreach ( array_filter( array( ...$typed->word->terms, $typed->word->whole ), is_string( ... ) ) as $term ) {
				$stem = $this->stemmer->stem( $term );
				array_push( $stems, $stem, ...array_map( $this->stemmer->stem( ... ), $synonyms->for_stem( $stem ) ) );
			}
		}

		foreach ( $this->dictionary->with_stems( array_values( array_unique( $stems ) ) ) as $known ) {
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
