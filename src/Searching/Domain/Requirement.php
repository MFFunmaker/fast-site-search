<?php

namespace IkesFastSiteSearch\Searching\Domain;

/**
 * Which words of a search a post is asked to have.
 *
 * "the" is in most posts and says nothing about them, so a post may do without it if the search has better words.
 */
final readonly class Requirement {

	/** A word in more posts than this takes longer to look up than its small part in the ranking is worth. */
	private const int MOST_POSTS_FOR_EXTRA = 100_000;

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
	 */
	public static function of( array $clauses, Engine $engine ): self {
		$needed = array();
		$extras = array();

		foreach ( $clauses as $clause ) {
			if ( $engine->is_optional( $clause->word ) ) {
				$extras[] = $clause;
			} else {
				$needed[] = $clause;
			}
		}

		if ( ! $needed ) {
			return new self( $extras, array() );
		}

		return new self( $needed, array_values( array_filter( $extras, fn ( Clause $clause ) => $clause->most_posts() <= self::MOST_POSTS_FOR_EXTRA ) ) );
	}
}
