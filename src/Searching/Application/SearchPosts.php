<?php

namespace FastSiteSearch\Searching\Application;

use FastSiteSearch\Language\Domain\Analysis;
use FastSiteSearch\Searching\Domain\Dictionary;
use FastSiteSearch\Searching\Domain\Eligibility;
use FastSiteSearch\Searching\Domain\Engine;
use FastSiteSearch\Searching\Domain\Interpreter;
use FastSiteSearch\Searching\Domain\Occurrences;
use FastSiteSearch\Searching\Domain\Ranking;
use FastSiteSearch\Searching\Domain\Relevance;
use FastSiteSearch\Searching\Domain\Requirement;
use FastSiteSearch\Searching\Domain\SearchPhrase;
use FastSiteSearch\Searching\Domain\Spelling;

/**
 * Finds the posts for what a visitor typed.
 */
final readonly class SearchPosts {

	public function __construct(
		private Analysis $analysis,
		private Dictionary $dictionary,
		private Occurrences $occurrences,
	) {}

	/**
	 * @param bool $is_best_first Whether the best posts will be shown first, or for example the newest.
	 *
	 * @return Ranking|null Null when there is not one word in it.
	 */
	public function __invoke( string $search, Engine $engine, Eligibility $eligibility, bool $is_best_first = true ): ?Ranking {
		$phrase = SearchPhrase::of( $this->analysis->tokenizer->words( $search ), $this->analysis->stemmer );

		if ( ! $phrase->words ) {
			return null;
		}

		$posts       = $this->dictionary->posts();
		$interpreter = new Interpreter( $this->dictionary, $this->analysis->stemmer, new Spelling() );
		$relevance   = new Relevance( $this->occurrences, $engine, $eligibility, $posts );
		$ranking     = $relevance->rank( Requirement::of( $interpreter->read( $phrase, $engine->synonyms ), $engine ), $is_best_first );

		// The site may have the words, but not where they are looked for. Then perhaps others were meant.
		return $ranking->total() > 0
			? $ranking
			: $relevance->rank( Requirement::of( $interpreter->read( $phrase, $engine->synonyms, is_doubtful: true ), $engine ), $is_best_first );
	}
}
