<?php

namespace FastSiteSearch\Searching\Domain;

/**
 * Which words of a search a post is asked to have.
 *
 * "the" is in most posts and says nothing about them, so a post may do without it if the search has better words.
 */
final readonly class Requirement {

	/** A common word in more posts than this takes longer to look up than its small part in the ranking is worth. */
	private const int MOST_POSTS_FOR_EXTRA = 5000;

	/**
	 * @param list<Clause> $needed
	 * @param list<Clause> $extras Not needed, but they raise the score of the posts that have them.
	 */
	private function __construct(
		public array $needed,
		public array $extras,
	) {}

	/**
	 * @param list<Clause> $clauses
	 * @param int          $posts   How many posts are indexed.
	 */
	public static function of( array $clauses, int $posts ): self {
		$needed = array();
		$common = array();

		foreach ( $clauses as $clause ) {
			if ( $clause->posts() * 2 < $posts ) {
				$needed[] = $clause;
			} else {
				$common[] = $clause;
			}
		}

		if ( ! $needed ) {
			return new self( $common, array() );
		}

		return new self( $needed, array_values( array_filter( $common, fn ( Clause $clause ) => $clause->posts() <= self::MOST_POSTS_FOR_EXTRA ) ) );
	}
}
