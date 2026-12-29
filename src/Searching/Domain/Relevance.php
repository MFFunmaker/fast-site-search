<?php

namespace FastSiteSearch\Searching\Domain;

/**
 * Scores posts by BM25F: Robertson, Zaragoza and Taylor, Simple BM25 extension to multiple weighted fields, CIKM 2004.
 *
 * A word's occurrences in all fields are first added up, each times its field's weight and corrected for the field's
 * length. Only then do more of them count for less and less, so a word in both title and content is not counted twice at
 * full value.
 */
final class Relevance {

	/** How soon more occurrences of a word stop mattering. The usual value. */
	private const float SATURATION = 1.2;

	/** With so many posts that have every word, nobody misses those that have only some. */
	private const int ENOUGH = 30;

	/**
	 * The most common words of a search, as long as they have together less than this part of its rarity, bring in no posts
	 * of their own. Those would never be among the first, and there are very many.
	 */
	private const float LEAST_SHARE = 0.1;

	/** @var array<int, float> What each code of an occurrence is worth. */
	private array $values = array();

	/**
	 * @param int $posts How many posts there are.
	 */
	public function __construct(
		private readonly Occurrences $occurrences,
		private readonly Engine $engine,
		private readonly Eligibility $eligibility,
		private readonly int $posts,
	) {}

	/**
	 * @param bool $is_best_first Whether the best posts will be shown first. In any other order, a post with only some of
	 *     the words could come before those with all of them.
	 */
	public function rank( Requirement $requirement, bool $is_best_first = true ): Ranking {
		$needed = $requirement->needed;

		if ( ! $needed ) {
			return new Ranking( array() );
		}

		$this->occurrences->load( array_merge( ...array_map( fn ( Clause $clause ) => $clause->terms(), array( ...$needed, ...$requirement->extras ) ) ) );
		usort( $needed, fn ( Clause $a, Clause $b ) => $a->most_posts() <=> $b->most_posts() );

		$enough = $is_best_first ? self::ENOUGH : 1;
		$scores = $this->with_every( $needed, $enough );

		if ( count( $needed ) > 1 && count( $scores ) < $enough ) {
			$scores = $this->with_any( $needed );
		}

		foreach ( $requirement->extras as $clause ) {
			foreach ( $this->score( $clause, $scores ) as $post_id => $score ) {
				$scores[ $post_id ] += $score;
			}
		}

		return new Ranking( $scores );
	}

	/**
	 * @param non-empty-list<Clause> $clauses The rarest first.
	 *
	 * @return array<int, float> The posts that meet all of them. Fewer than are enough may not meet all.
	 */
	private function with_every( array $clauses, int $enough ): array {
		$scores = $this->score( array_shift( $clauses ) );

		foreach ( $clauses as $clause ) {
			if ( count( $scores ) < $enough ) {
				return $scores;
			}

			$both = array();

			foreach ( $this->score( $clause, $scores ) as $post_id => $score ) {
				$both[ $post_id ] = $scores[ $post_id ] + $score;
			}

			$scores = $both;
		}

		return $this->eligibility->filter( $scores );
	}

	/**
	 * @param non-empty-list<Clause> $clauses The rarest first.
	 *
	 * @return array<int, float> The posts that meet at least one of them.
	 */
	private function with_any( array $clauses ): array {
		$scores = array();
		$left   = array_sum( array_map( fn ( Clause $clause ) => $clause->rarity( $this->posts ), $clauses ) );
		$least  = self::LEAST_SHARE * $left;

		foreach ( $clauses as $clause ) {
			foreach ( $this->score( $clause, $left < $least ? $scores : null ) as $post_id => $score ) {
				$scores[ $post_id ] = ( $scores[ $post_id ] ?? 0 ) + $score;
			}

			$left -= $clause->rarity( $this->posts );
		}

		return $this->eligibility->filter( $scores );
	}

	/**
	 * What each post gets for one clause. This goes through every occurrence of its terms, so it is written to be fast.
	 *
	 * @param array<int, mixed>|null $only The posts that matter, as keys, if not all do.
	 *
	 * @return array<int, float> By post.
	 */
	private function score( Clause $clause, ?array $only = null ): array {
		$scores = array();
		$rarity = $clause->rarity( $this->posts );
		$values = &$this->values;

		foreach ( $clause->readings as $reading ) {
			$weights = $reading->weights();
			$is_even = count( array_unique( $weights ) ) === 1;
			$sums    = array();
			$nearest = array();

			foreach ( $weights as $term => $weight ) {
				foreach ( $this->occurrences->of( (string) $term ) as $list ) {
					for ( $i = 1, $end = count( $list ); $i < $end; $i += 2 ) {
						$post_id = $list[ $i ];

						if ( $only !== null && ! isset( $only[ $post_id ] ) ) {
							continue;
						}

						$value = $values[ $list[ $i + 1 ] ] ??= $this->value( $list[ $i + 1 ] );

						if ( $value > 0 ) {
							$sums[ $post_id ] = ( $sums[ $post_id ] ?? 0 ) + $value;

							if ( ! $is_even && $weight > ( $nearest[ $post_id ] ?? 0 ) ) {
								$nearest[ $post_id ] = $weight;
							}
						}
					}
				}
			}

			$most = $rarity * reset( $weights );

			foreach ( $sums as $post_id => $sum ) {
				$score = ( $is_even ? $most : $rarity * $nearest[ $post_id ] ) * $sum / ( self::SATURATION + $sum );

				if ( $score > ( $scores[ $post_id ] ?? 0 ) ) {
					$scores[ $post_id ] = $score;
				}
			}
		}

		return $scores;
	}

	private function value( int $code ): float {
		$occurrence = $this->occurrences->meaning( $code );

		return $this->eligibility->allows( $occurrence->type, $occurrence->status ) ? $this->engine->value( $occurrence ) : 0.0;
	}
}
