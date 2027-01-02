<?php

namespace IkesFastSiteSearch\Searching\Application;

use IkesFastSiteSearch\Searching\Domain\Breadth;
use IkesFastSiteSearch\Searching\Domain\Clause;
use IkesFastSiteSearch\Searching\Domain\Eligibility;
use IkesFastSiteSearch\Searching\Domain\Engine;
use IkesFastSiteSearch\Searching\Domain\Ranking;
use IkesFastSiteSearch\Searching\Domain\Requirement;
use IkesFastSiteSearch\Searching\Domain\Tuning;

/**
 * Finds the posts that could get to the top of a search if one of the fields was worth more or less. Whoever has these and
 * what speaks for them can show at once what a change does.
 */
final readonly class FindContenders {

	/** So many posts are few enough to take all of them. */
	private const int MOST = 300;

	/**
	 * How many of the best posts are taken as things are, and for each other weight. As many as a search wants to have with
	 * every word, or whoever has only these would miss some and let in those with only some of the words.
	 */
	public const int BEST        = 60;
	private const int BEST_OTHER = 30;

	/** A preview without them only shows changes a little later, so they may not take long. */
	private const int MOST_NANOSECONDS = 300_000_000;

	public function __construct(
		private SearchPosts $search_posts,
	) {}

	/**
	 * @param Ranking      $ranking Of the same search with the same engine.
	 * @param list<string> $fields  Those whose weight may change.
	 */
	public function __invoke( string $search, Ranking $ranking, Engine $engine, Eligibility $eligibility, array $fields ): Contenders {
		$typed = $this->search_posts->interpret( $search, $engine );

		if ( ! $typed ) {
			return new Contenders( array(), true );
		}

		// What was looked for in the end. Those are other words when no result could have the ones that were typed.
		$requirement = Requirement::of( $ranking->clauses, $engine );
		$latest      = hrtime( true ) + self::MOST_NANOSECONDS;
		$unsearched  = array_values( array_filter( $fields, fn ( string $field ) => $engine->weight( $field ) === 0.0 ) );
		$everywhere  = $unsearched ? $engine->with_weights( array_fill_keys( $unsearched, 1.0 ) ) : $engine;
		$all         = $ranking->total() > self::MOST ? null : $this->search_posts->rank( $requirement, $everywhere, $eligibility, Breadth::WIDEST, self::MOST );

		if ( $all && $all->total() <= self::MOST ) {
			// With another weight, a search may find the words as they were typed, and then it looks for these. So whoever has
			// only the posts with others can't tell what it finds then.
			return new Contenders( $all->posts(), self::terms( $ranking->clauses ) === self::terms( array( ...$typed->needed, ...$typed->extras ) ) );
		}

		$posts = $ranking->best( 0, self::BEST );

		foreach ( $fields as $field ) {
			foreach ( array( Tuning::MOST, 0 ) as $weight ) {
				if ( hrtime( true ) > $latest ) {
					break 2;
				}

				if ( (float) $weight !== $engine->weight( $field ) ) {
					array_push( $posts, ...$this->search_posts->rank( $requirement, $engine->with( $field, $weight ), $eligibility, most: self::BEST_OTHER )->best( 0, self::BEST_OTHER ) );
				}
			}
		}

		// A post that is only found with another weight is no result as things are, but it may become one.
		return new Contenders( array_values( array_unique( $posts ) ), false );
	}

	/**
	 * @param list<Clause> $clauses
	 *
	 * @return list<string> In the same order for the same clauses.
	 */
	private static function terms( array $clauses ): array {
		$terms = array_unique( array_merge( ...array_map( fn ( Clause $clause ) => $clause->terms(), $clauses ) ) );
		sort( $terms, SORT_STRING );

		return $terms;
	}
}
