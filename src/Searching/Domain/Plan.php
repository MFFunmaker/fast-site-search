<?php

namespace FastSiteSearch\Searching\Domain;

/**
 * What to look for: which clauses, and whether a post must meet all of them or any.
 */
final readonly class Plan {

	/**
	 * @param list<Clause> $clauses   None when the site has nothing like the words that were typed.
	 * @param list<Clause> $extras    Common words. A post needs none of them, but they raise its score.
	 * @param bool         $needs_all Whether a post must meet all clauses, or only one.
	 * @param int          $posts     How many posts are indexed.
	 */
	public function __construct(
		public array $clauses,
		public array $extras,
		public bool $needs_all,
		public int $posts,
	) {}

	/**
	 * How much meeting the clause says about a post: a rare word says more than a common one. This is BM25's inverse
	 * document frequency.
	 */
	public function rarity( Clause $clause ): float {
		$with = min( $clause->posts(), $this->posts );

		return log( 1 + ( $this->posts - $with + 0.5 ) / ( $with + 0.5 ) );
	}
}
