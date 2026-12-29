<?php

namespace FastSiteSearch\Searching\Application;

use FastSiteSearch\Language\Domain\Stemmer;
use FastSiteSearch\Language\Domain\Tokenizer;
use FastSiteSearch\Searching\Domain\Clause;
use FastSiteSearch\Searching\Domain\Closeness;
use FastSiteSearch\Searching\Domain\Dictionary;
use FastSiteSearch\Searching\Domain\Engine;
use FastSiteSearch\Searching\Domain\KnownTerm;
use FastSiteSearch\Searching\Domain\Plan;
use FastSiteSearch\Searching\Domain\Requirement;
use FastSiteSearch\Searching\Domain\SearchPhrase;
use FastSiteSearch\Searching\Domain\Spelling;
use FastSiteSearch\Searching\Domain\TypedWord;

/**
 * Turns what a visitor typed into what to look for on this site.
 */
final readonly class PlanSearch {

	public function __construct(
		private Tokenizer $tokenizer,
		private Stemmer $stemmer,
		private Dictionary $dictionary,
		private Spelling $spelling,
	) {}

	/**
	 * @param list<string> $post_types The types that are searched; any type when empty.
	 */
	public function __invoke( string $search, Engine $engine, array $post_types = array() ): Plan {
		$phrase  = SearchPhrase::of( $this->tokenizer->words( $search ) );
		$forms   = $this->known_forms( $phrase, $engine );
		$clauses = array_map( fn ( TypedWord $word ) => $this->clause( $word, $forms, $engine ), $phrase->words );
		$known   = array_values( array_filter( $clauses, fn ( Clause $clause ) => ! $clause->is_empty() ) );
		$posts   = $this->dictionary->posts();
		$words   = Requirement::of( $known, $posts );

		// Posts with all words come first. When a word is nowhere, or no post has them all, any word will do.
		$needs_all = count( $known ) === count( $clauses )
			&& ( count( $words->needed ) < 2 || $this->dictionary->has_post_with( $words->needed, $engine, $post_types ) );

		return new Plan( $words->needed, $words->extras, $needs_all, $posts );
	}

	/**
	 * All forms of the typed words, their joined words and their synonyms, in one look at the dictionary.
	 *
	 * @return array<int|string, list<KnownTerm>> By stem.
	 */
	private function known_forms( SearchPhrase $phrase, Engine $engine ): array {
		$stems = array();

		foreach ( $phrase->words as $word ) {
			foreach ( array( $word->text, $word->joined, ...$engine->synonyms[ $word->text ] ?? array() ) as $wanted ) {
				if ( $wanted !== null ) {
					$stems[ $this->stemmer->stem( $wanted ) ] = true;
				}
			}
		}

		$forms = array();

		foreach ( $stems ? $this->dictionary->with_stems( array_map( strval( ... ), array_keys( $stems ) ) ) : array() as $known ) {
			$forms[ $known->stem ][] = $known;
		}

		return $forms;
	}

	/**
	 * @param array<int|string, list<KnownTerm>> $forms
	 */
	private function clause( TypedWord $word, array $forms, Engine $engine ): Clause {
		$clause = new Clause();

		foreach ( $forms[ $this->stemmer->stem( $word->text ) ] ?? array() as $known ) {
			$clause->add( $known, $known->text === $word->text ? Closeness::SAME : Closeness::OTHER_FORM );
		}

		foreach ( $word->joined === null ? array() : $forms[ $this->stemmer->stem( $word->joined ) ] ?? array() as $known ) {
			$clause->add( $known, Closeness::SAME );
		}

		foreach ( $engine->synonyms[ $word->text ] ?? array() as $synonym ) {
			foreach ( $forms[ $this->stemmer->stem( $synonym ) ] ?? array() as $known ) {
				$clause->add( $known, Closeness::SYNONYM );
			}
		}

		if ( $word->may_be_unfinished ) {
			foreach ( $this->dictionary->starting_with( $word->text ) as $known ) {
				$clause->add( $known, Closeness::BEGINNING );
			}
		}

		if ( $clause->is_empty() ) {
			foreach ( $this->corrections( $word->text ) as $known ) {
				$clause->add( $known, Closeness::MISSPELLED );
			}
		}

		return $clause;
	}

	/**
	 * One mistake is far more likely than two, and quicker to look for.
	 *
	 * @return list<KnownTerm>
	 */
	private function corrections( string $term ): array {
		$most = $this->spelling->most_edits( $term );

		for ( $edits = 1; $edits <= $most; $edits++ ) {
			$found = $this->spelling->corrections( $term, $this->dictionary->resembling( $term, $edits ), $edits );

			if ( $found ) {
				return $found;
			}
		}

		return array();
	}
}
