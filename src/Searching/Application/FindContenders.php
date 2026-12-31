<?php

namespace IkesFastSiteSearch\Searching\Application;

use IkesFastSiteSearch\Searching\Domain\Breadth;
use IkesFastSiteSearch\Searching\Domain\Eligibility;
use IkesFastSiteSearch\Searching\Domain\Engine;
use IkesFastSiteSearch\Searching\Domain\Ranking;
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
		$requirement = $this->search_posts->interpret( $search, $engine );

		if ( ! $requirement ) {
			return new Contenders( array(), true );
		}

		$latest     = hrtime( true ) + self::MOST_NANOSECONDS;
		$unsearched = array_values( array_filter( $fields, fn ( string $field ) => $engine->weight( $field ) === 0.0 ) );
		$everywhere = $unsearched ? $engine->with_weights( array_fill_keys( $unsearched, 1.0 ) ) : $engine;
		$all        = $ranking->total() > self::MOST ? null : $this->search_posts->rank( $requirement, $everywhere, $eligibility, Breadth::WIDEST, self::MOST );

		if ( $all && $all->total() <= self::MOST ) {
			// When the current weights found nothing, the ranking came from doubtful typo fallback while raising a weight
			// will switch back to exact clauses. Then the server must answer instead of the browser ranking stale clauses.
			$is_same_clauses = $ranking->total() > 0 || $all->total() === 0;

			return new Contenders( $all->posts(), $is_same_clauses );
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
}
