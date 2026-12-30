<?php

namespace FastSiteSearch\Searching\Application;

use FastSiteSearch\Language\Domain\Analysis;
use FastSiteSearch\Searching\Domain\Breadth;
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

	/** More characters than any twenty-word search needs, bounding tokenization work on untrusted input. */
	private const int MOST_CHARACTERS = 500;

	public function __construct(
		private Analysis $analysis,
		private Dictionary $dictionary,
		private Occurrences $occurrences,
	) {}

	/**
	 * @param int|null $top_k      When given, only the top K posts need to be kept in memory.
	 * @param bool     $need_total When false alongside $top_k, non-competitive blocks may be skipped completely.
	 *
	 * @return Ranking|null Null when there is not one word in it.
	 */
	public function __invoke( string $search, Engine $engine, Eligibility $eligibility, Breadth $breadth = Breadth::BEST_FIRST, ?int $top_k = null, bool $need_total = true ): ?Ranking {
		$phrase = $this->phrase( $search );

		if ( ! $phrase->words ) {
			return null;
		}

		$posts       = $this->dictionary->posts();
		$interpreter = new Interpreter( $this->dictionary, $this->analysis->stemmer, new Spelling() );
		$relevance   = new Relevance( $this->occurrences, $engine, $eligibility, $posts );
		$ranking     = $relevance->rank( Requirement::of( $interpreter->read( $phrase, $engine->synonyms ), $engine ), $breadth, $top_k, $need_total );

		// The site may have the words, but not where they are looked for. Then perhaps others were meant.
		return $ranking->total() > 0
			? $ranking
			: $relevance->rank( Requirement::of( $interpreter->read( $phrase, $engine->synonyms, is_doubtful: true ), $engine ), $breadth, $top_k, $need_total );
	}

	/**
	 * Interprets a search once so callers that try several field weights can re-rank without querying the dictionary again.
	 */
	public function interpret( string $search, Engine $engine, bool $is_doubtful = false ): ?Requirement {
		$phrase = $this->phrase( $search );

		if ( ! $phrase->words ) {
			return null;
		}

		$interpreter = new Interpreter( $this->dictionary, $this->analysis->stemmer, new Spelling() );

		return Requirement::of( $interpreter->read( $phrase, $engine->synonyms, $is_doubtful ), $engine );
	}

	public function rank( Requirement $requirement, Engine $engine, Eligibility $eligibility, Breadth $breadth = Breadth::BEST_FIRST ): Ranking {
		return ( new Relevance( $this->occurrences, $engine, $eligibility, $this->dictionary->posts() ) )->rank( $requirement, $breadth );
	}

	private function phrase( string $search ): SearchPhrase {
		$bounded = strlen( $search ) > self::MOST_CHARACTERS ? mb_substr( $search, 0, self::MOST_CHARACTERS ) : $search;

		return SearchPhrase::of( $this->analysis->tokenizer->words( $bounded ), $this->analysis->stemmer );
	}
}
