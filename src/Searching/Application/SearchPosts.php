<?php

namespace IkesFastSiteSearch\Searching\Application;

use IkesFastSiteSearch\Language\Domain\Analysis;
use IkesFastSiteSearch\Searching\Domain\Breadth;
use IkesFastSiteSearch\Searching\Domain\Dictionary;
use IkesFastSiteSearch\Searching\Domain\DictionaryWithout;
use IkesFastSiteSearch\Searching\Domain\Eligibility;
use IkesFastSiteSearch\Searching\Domain\Engine;
use IkesFastSiteSearch\Searching\Domain\Findings;
use IkesFastSiteSearch\Searching\Domain\Interpreter;
use IkesFastSiteSearch\Searching\Domain\Occurrences;
use IkesFastSiteSearch\Searching\Domain\Ranking;
use IkesFastSiteSearch\Searching\Domain\Relevance;
use IkesFastSiteSearch\Searching\Domain\Requirement;
use IkesFastSiteSearch\Searching\Domain\SearchPhrase;
use IkesFastSiteSearch\Searching\Domain\Spelling;

/**
 * Finds the posts for what a visitor typed.
 */
final readonly class SearchPosts {

	/** More characters than any twenty-word search needs, bounding tokenization work on untrusted input. */
	private const int MOST_CHARACTERS = 500;

	/** After so many tries nobody looks any more for similar words, which may all be in posts that can't be results. */
	private const int MOST_TRIES = 3;

	public function __construct(
		private Analysis $analysis,
		private Dictionary $dictionary,
		private Occurrences $occurrences,
	) {}

	/**
	 * @param int|null $most How many of the best posts are wanted, or null for all.
	 *
	 * @return Ranking|null Null when there is not one word in it.
	 */
	public function __invoke( string $search, Engine $engine, Eligibility $eligibility, Breadth $breadth = Breadth::BEST_FIRST, ?int $most = null ): ?Ranking {
		$phrase = $this->phrase( $search );

		if ( ! $phrase->words ) {
			return null;
		}

		$relevance = new Relevance( $this->occurrences, $engine, $eligibility, $this->dictionary->posts() );
		$left_out  = array();
		$ranking   = $this->best( $phrase, $engine, $relevance, $breadth, $most, false, $left_out );

		// The site may have the words, but not where they are looked for. Then perhaps others were meant.
		return $ranking->total() > 0 ? $ranking : $this->best( $phrase, $engine, $relevance, $breadth, $most, true, $left_out );
	}

	/**
	 * A word that is only in posts that can't be results is like one that the site doesn't have. Otherwise whoever adds it to
	 * another word sees from the other results whether a post that is kept from him has it.
	 *
	 * @param array<int|string, true> $left_out Hidden-only terms discovered so far, carried across passes.
	 */
	private function best( SearchPhrase $phrase, Engine $engine, Relevance $relevance, Breadth $breadth, ?int $most, bool $is_doubtful, array &$left_out ): Ranking {
		for ( $tries = 1; ; $tries++ ) {
			$interpreter = $this->interpreter( $left_out, $engine->corrects && $tries < self::MOST_TRIES );
			$requirement = Requirement::of( $interpreter->read( $phrase, $engine->synonyms, $is_doubtful ), $engine );
			$ranking     = $relevance->rank( $requirement, $breadth, $most );

			if ( ! $ranking->nowhere ) {
				return $ranking;
			}

			$left_out += array_fill_keys( $ranking->nowhere, true );
		}
	}

	/**
	 * Interprets a search once so callers that try several field weights can re-rank without querying the dictionary again.
	 */
	public function interpret( string $search, Engine $engine, bool $is_doubtful = false ): ?Requirement {
		$phrase = $this->phrase( $search );

		if ( ! $phrase->words ) {
			return null;
		}

		return Requirement::of( $this->interpreter( array(), $engine->corrects )->read( $phrase, $engine->synonyms, $is_doubtful ), $engine );
	}

	/**
	 * @param array<int|string, true> $left_out Terms that count as if no post had them.
	 */
	private function interpreter( array $left_out, bool $corrects ): Interpreter {
		$dictionary = $left_out || ! $corrects ? new DictionaryWithout( $this->dictionary, $left_out, $corrects ) : $this->dictionary;

		return new Interpreter( $dictionary, $this->analysis->stemmer, new Spelling() );
	}

	/**
	 * @param int|null $most How many of the best posts are wanted, or null for all.
	 */
	public function rank( Requirement $requirement, Engine $engine, Eligibility $eligibility, Breadth $breadth = Breadth::BEST_FIRST, ?int $most = null ): Ranking {
		return ( new Relevance( $this->occurrences, $engine, $eligibility, $this->dictionary->posts() ) )->rank( $requirement, $breadth, $most );
	}

	/**
	 * Where posts have the words that were looked for instead of misspelled ones.
	 *
	 * @param list<int> $post_ids Some of the posts in the ranking.
	 *
	 * @return array<int|string, array<int|string, array<string, array<int, true>>>> See Findings.
	 */
	public function corrections( Ranking $ranking, array $post_ids, Engine $engine ): array {
		$corrections = ( new Findings( $this->occurrences ) )->corrections( $ranking, $post_ids, $engine );
		$this->occurrences->release();

		return $corrections;
	}

	private function phrase( string $search ): SearchPhrase {
		$bounded = strlen( $search ) > self::MOST_CHARACTERS ? mb_substr( $search, 0, self::MOST_CHARACTERS ) : $search;

		return SearchPhrase::of( $this->analysis->tokenizer->words( $bounded ), $this->analysis->stemmer );
	}
}
