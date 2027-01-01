<?php

namespace IkesFastSiteSearch\Searching\Domain;

/**
 * Scores posts by BM25F: Robertson, Zaragoza and Taylor, Simple BM25 extension to multiple weighted fields, CIKM 2004.
 *
 * A word's occurrences in all fields are first added up, each times its field's weight and corrected for the field's
 * length. Only then do more of them count for less and less, so a word in both title and content is not counted twice at
 * full value.
 */
final class Relevance {

	/** How soon more occurrences of a word stop mattering. The usual value. */
	public const float SATURATION = 1.2;

	/**
	 * The most common words of a search, as long as they have together less than this part of its rarity, bring in no posts
	 * of their own. Those would never be among the first, and there are very many.
	 */
	private const float LEAST_SHARE = 0.1;

	/** Where the words occur more often than this, one part of the posts is ranked after the other, to need less memory. */
	private const int MOST_AT_ONCE = 120_000;

	/** To see whether any post with a word can be a result, its occurrences are looked at in parts of about this size. */
	private const int A_FEW = 500;

	/** So many posts with a word are tried before that. */
	private const int SAMPLE = 50;

	/** @var array<int, true> Which clauses of the last search some post meets that can be a result, as far as that was seen on the way. */
	private array $met = array();

	/** @var array<int, array<int, float>> Some posts that meet a clause, and perhaps can be results. */
	private array $samples = array();

	/** @var array<int, array<int, float>> What each code of an occurrence is worth: for plain words at 1, and for others at 0. */
	private array $values = array( array(), array() );

	/** The engine as it values plain words. */
	private readonly Engine $plain;

	/**
	 * @param int $posts How many posts there are.
	 */
	public function __construct(
		private readonly Occurrences $occurrences,
		private readonly Engine $engine,
		private readonly Eligibility $eligibility,
		private readonly int $posts,
	) {
		$this->plain = $engine->for_plain_words();
	}

	/**
	 * @param int|null $most How many of the best posts are wanted, or null for all.
	 */
	public function rank( Requirement $requirement, Breadth $breadth = Breadth::BEST_FIRST, ?int $most = null ): Ranking {
		$this->met     = array();
		$this->samples = array();
		$needed        = $requirement->needed;

		if ( ! $needed ) {
			return new Ranking( array() );
		}

		usort( $needed, fn ( Clause $a, Clause $b ) => $a->most_posts() <=> $b->most_posts() );

		$clauses  = array( ...$needed, ...$requirement->extras );
		$rarities = array_map( fn ( Clause $clause ) => $clause->rarity( $this->posts ), $clauses );
		$leading  = $this->leading( array_slice( $rarities, 0, count( $needed ) ) );
		$enough   = $breadth->enough();
		$scores   = array();
		$total    = 0;

		// Clauses that find no posts of their own only matter for the order of the best.
		$others = $breadth === Breadth::OTHER_ORDER ? array() : $clauses;

		if ( count( $needed ) > 1 && $breadth !== Breadth::WIDEST ) {
			[ $scores, $total ] = $this->best( $this->with_every( $needed, $rarities, $enough ), array_slice( $others, count( $needed ), null, true ), $rarities, $enough, $most );
		}

		$has_all = $total > 0;

		if ( count( $needed ) === 1 || $total < $enough ) {
			[ $scores, $total ] = $this->best( $this->with_any( array_slice( $needed, 0, $leading ), $rarities ), array_slice( $others, $leading, null, true ), $rarities, 0, $most );
		}

		// Mostly some post has all words, so each of them is somewhere.
		$nowhere = ! $has_all && ( count( $needed ) > 1 || $total === 0 )
			? self::terms( $this->met_by_none( array_diff_key( $needed, $this->met ) ) )
			: array();

		$this->met     = array();
		$this->samples = array();
		$this->occurrences->release();

		return new Ranking( $scores, $clauses, count( $needed ), $leading, $rarities, $total, $nowhere );
	}

	/**
	 * @param array<int, Clause> $clauses
	 *
	 * @return array<int, Clause> Those that only posts meet that can't be results.
	 */
	private function met_by_none( array $clauses ): array {
		// Nearly always one of the first posts with a word can be a result.
		$samples = array_intersect_key( $this->samples, $clauses );
		$fitting = $samples ? $this->eligibility->filter( array_replace( ...$samples ) ) : array();

		return array_filter(
			$clauses,
			fn ( Clause $clause, int $i ) => ! array_intersect_key( $samples[ $i ] ?? array(), $fitting ) && ! $this->is_somewhere( $clause ),
			ARRAY_FILTER_USE_BOTH
		);
	}

	private function is_somewhere( Clause $clause ): bool {
		foreach ( $this->occurrences->parts( $clause->terms(), self::A_FEW ) as $part ) {
			$this->occurrences->load( $clause->terms(), null, ...$part );

			if ( $this->eligibility->filter( $this->score( $clause, 1.0, $part ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * How many of the clauses bring in posts that meet no other one.
	 *
	 * @param non-empty-list<float> $rarities The rarest first.
	 */
	private function leading( array $rarities ): int {
		$left  = array_sum( $rarities );
		$least = self::LEAST_SHARE * $left;

		foreach ( $rarities as $i => $rarity ) {
			if ( $left < $least ) {
				return $i;
			}

			$left -= $rarity;
		}

		return count( $rarities );
	}

	/**
	 * The posts that meet every clause.
	 *
	 * @param non-empty-list<Clause> $clauses  The rarest first.
	 * @param list<float>            $rarities
	 * @param int                    $enough   Fewer posts than this are of no use.
	 *
	 * @return iterable<array{int, int}, array<int, float>> The scores by post, for each part of the posts.
	 */
	private function with_every( array $clauses, array $rarities, int $enough ): iterable {
		$parts = $this->occurrences->parts( $clauses[0]->terms(), self::MOST_AT_ONCE );
		$least = count( $parts ) === 1 ? $enough : 1;

		foreach ( $parts as $part ) {
			$scores = $this->score( $clauses[0], $rarities[0], $part );

			foreach ( array_slice( $clauses, 1, null, true ) as $i => $clause ) {
				if ( count( $scores ) < $least ) {
					break;
				}

				$both = $this->score( $clause, $rarities[ $i ], $part, $scores );

				foreach ( $both as $post_id => $score ) {
					$both[ $post_id ] = $scores[ $post_id ] + $score;
				}

				$scores = $both;
			}

			yield $part => count( $scores ) >= $least ? $scores : array();
		}
	}

	/**
	 * The posts that meet at least one of the clauses.
	 *
	 * @param non-empty-list<Clause> $clauses
	 * @param list<float>            $rarities
	 *
	 * @return iterable<array{int, int}, array<int, float>> The scores by post, for each part of the posts.
	 */
	private function with_any( array $clauses, array $rarities ): iterable {
		$terms = self::terms( $clauses );

		foreach ( $this->occurrences->parts( $terms, self::MOST_AT_ONCE ) as $part ) {
			$this->occurrences->load( $terms, null, ...$part );
			$scores = $this->score( $clauses[0], $rarities[0], $part );

			if ( $scores ) {
				$this->samples[0] ??= array_slice( $scores, 0, self::SAMPLE, true );
			}

			for ( $i = 1, $end = count( $clauses ); $i < $end; $i++ ) {
				$more = $this->score( $clauses[ $i ], $rarities[ $i ], $part );

				if ( $more ) {
					$this->samples[ $i ] ??= array_slice( $more, 0, self::SAMPLE, true );
				}

				foreach ( $more as $post_id => $score ) {
					$scores[ $post_id ] = ( $scores[ $post_id ] ?? 0.0 ) + $score;
				}
			}

			yield $part => $scores;
		}
	}

	/**
	 * Counts the posts of all parts that can be results, and keeps the best.
	 *
	 * @param iterable<array{int, int}, array<int, float>> $parts    The scores by post, for each part of the posts.
	 * @param array<int, Clause>                           $others   Clauses that only add to the scores of these posts.
	 * @param list<float>                                  $rarities
	 * @param int                                          $enough   Fewer posts than this are of no use.
	 * @param int|null                                     $most     How many are wanted, or null for all.
	 *
	 * @return array{array<int, float>, int} The scores by post, and how many posts there are.
	 */
	private function best( iterable $parts, array $others, array $rarities, int $enough, ?int $most ): array {
		$best  = array();
		$total = 0;

		foreach ( $parts as $part => $scores ) {
			$scores = $this->eligibility->filter( $scores );
			$total += count( $scores );

			if ( $total < $enough && $part[1] === PHP_INT_MAX ) {
				break;
			}

			if ( $others && $scores ) {
				$promising = $most === null ? $scores : self::promising( $scores, $best, $most, array_sum( array_intersect_key( $rarities, $others ) ) );
				$scores    = $this->with_others( $promising, $others, $rarities, $part );
			}

			if ( $most !== null ) {
				$scores = Ranking::top( $scores, $most );
			}

			$best = $best ? $best + $scores : $scores;

			if ( $most !== null && count( $best ) > $most ) {
				$best = Ranking::top( $best, $most );
			}
		}

		return array( $best, $total );
	}

	/**
	 * Leaves out the posts that can't be among the best any more. There are mostly very many, and then the other clauses need
	 * not be looked up for them.
	 *
	 * @param array<int, float> $scores
	 * @param array<int, float> $best   Of other posts, with everything added.
	 * @param int               $most   How many posts are wanted.
	 * @param float             $rest   What the other clauses add at most.
	 *
	 * @return array<int, float>
	 */
	private static function promising( array $scores, array $best, int $most, float $rest ): array {
		$has_best   = count( $best ) >= $most;
		$has_scores = count( $scores ) >= $most;

		if ( ! $has_best && ! $has_scores ) {
			return $scores;
		}

		$lowest = -INF;

		if ( $has_best ) {
			// $best is already maintained in descending score order by Ranking::top().
			$lowest = (float) end( $best );
		}

		if ( $has_scores ) {
			$top    = Ranking::top( $scores, $most );
			$lowest = max( $lowest, (float) end( $top ) );
		}

		// A little less, because the last digits depend on the order in which numbers are added up.
		$lowest   -= 1.000001 * $rest;
		$promising = array();

		foreach ( $scores as $post_id => $score ) {
			if ( $score >= $lowest ) {
				$promising[ $post_id ] = $score;
			}
		}

		return $promising;
	}

	/**
	 * Adds what other clauses say about some posts.
	 *
	 * @param array<int, float>  $scores
	 * @param array<int, Clause> $others
	 * @param list<float>        $rarities
	 * @param array{int, int}    $part
	 *
	 * @return array<int, float>
	 */
	private function with_others( array $scores, array $others, array $rarities, array $part ): array {
		$this->occurrences->load( self::terms( $others ), $scores, ...$part );

		foreach ( $others as $i => $clause ) {
			$more = $this->score( $clause, $rarities[ $i ], $part, $scores );

			if ( $more ) {
				$this->met[ $i ] = true;
			}

			foreach ( $more as $post_id => $score ) {
				$scores[ $post_id ] += $score;
			}
		}

		return $scores;
	}

	/**
	 * What each post gets for one clause. This goes through every occurrence of its terms, so it is written to be fast.
	 *
	 * @param array{int, int}        $part The lowest and the highest post ID that matter.
	 * @param array<int, mixed>|null $only The posts that matter, as keys, if not all do.
	 *
	 * @return array<int, float> By post.
	 */
	private function score( Clause $clause, float $rarity, array $part, ?array $only = null ): array {
		$best = array();

		if ( count( $clause->readings ) > 1 ) {
			$this->occurrences->load( $clause->terms(), $only, ...$part );
		}

		foreach ( $clause->readings as $reading ) {
			$weights = $reading->weights();
			arsort( $weights );

			$nearest = reset( $weights );
			$farther = array();
			$scores  = array();

			foreach ( $this->occurrences->of( array_map( strval( ... ), array_keys( $weights ) ), $only, ...$part ) as $term => [ $post_id, $steps, $numbers, $codes ] ) {
				$term_weight = $weights[ $term ];
				$is_farther  = $term_weight < $nearest;
				$is_plain    = $reading->is_plain_word( (string) $term );
				$engine      = $is_plain ? $this->plain : $this->engine;
				$values      = &$this->values[ (int) $is_plain ];

				// When all posts matter, evaluate the block's unique code palette once in bulk via algebraic partial evaluation.
				if ( $only === null ) {
					$unknown = array();

					foreach ( $codes as $code ) {
						if ( ! isset( $values[ $code ] ) ) {
							$unknown[ $code ] = $code;
						}
					}

					if ( $unknown ) {
						$values += $this->occurrences->evaluate_codes( array_values( $unknown ), $engine, $this->eligibility );
					}

					$block_values = array();
					$has_positive = false;

					foreach ( $codes as $number => $code ) {
						$val                     = $values[ $code ];
						$block_values[ $number ] = $val;

						if ( $val > 0.0 ) {
							$has_positive = true;
						}
					}

					// Whole-block skip when every code in the palette scores zero for the current query.
					if ( ! $has_positive ) {
						continue;
					}

					$cur_id = $post_id;
					$acc    = 0.0;

					if ( $numbers === null ) {
						foreach ( $steps as $i => $step ) {
							if ( $step !== 0 ) {
								if ( $acc > 0.0 ) {
									if ( $is_farther && ! isset( $scores[ $cur_id ] ) ) {
										$farther[ $cur_id ] = $term_weight;
									}

									$scores[ $cur_id ] = ( $scores[ $cur_id ] ?? 0.0 ) + $acc;
									$acc               = 0.0;
								}

								$cur_id += $step;
							}

							$acc += $block_values[ $i ];
						}
					} else {
						foreach ( $steps as $i => $step ) {
							if ( $step !== 0 ) {
								if ( $acc > 0.0 ) {
									if ( $is_farther && ! isset( $scores[ $cur_id ] ) ) {
										$farther[ $cur_id ] = $term_weight;
									}

									$scores[ $cur_id ] = ( $scores[ $cur_id ] ?? 0.0 ) + $acc;
									$acc               = 0.0;
								}

								$cur_id += $step;
							}

							$acc += $block_values[ $numbers[ $i ] ];
						}
					}

					if ( $acc > 0.0 ) {
						if ( $is_farther && ! isset( $scores[ $cur_id ] ) ) {
							$farther[ $cur_id ] = $term_weight;
						}

						$scores[ $cur_id ] = ( $scores[ $cur_id ] ?? 0.0 ) + $acc;
					}

					continue;
				}

				if ( $numbers === null ) {
					foreach ( $steps as $i => $step ) {
						$post_id += $step;

						if ( ! isset( $only[ $post_id ] ) ) {
							continue;
						}

						$code  = $codes[ $i ];
						$value = $values[ $code ] ??= $this->value( $code, $engine );

						if ( $value <= 0.0 ) {
							continue;
						}

						if ( $is_farther && ! isset( $scores[ $post_id ] ) ) {
							$farther[ $post_id ] = $term_weight;
						}

						$scores[ $post_id ] = ( $scores[ $post_id ] ?? 0.0 ) + $value;
					}
				} else {
					foreach ( $steps as $i => $step ) {
						$post_id += $step;

						if ( ! isset( $only[ $post_id ] ) ) {
							continue;
						}

						$code  = $codes[ $numbers[ $i ] ];
						$value = $values[ $code ] ??= $this->value( $code, $engine );

						if ( $value <= 0.0 ) {
							continue;
						}

						if ( $is_farther && ! isset( $scores[ $post_id ] ) ) {
							$farther[ $post_id ] = $term_weight;
						}

						$scores[ $post_id ] = ( $scores[ $post_id ] ?? 0.0 ) + $value;
					}
				}
			}

			$highest = $rarity * $nearest;

			foreach ( $scores as $post_id => $sum ) {
				$scores[ $post_id ] = $highest * $sum / ( self::SATURATION + $sum );
			}

			foreach ( $farther as $post_id => $weight ) {
				$scores[ $post_id ] *= $weight / $nearest;
			}

			if ( ! $best ) {
				$best = $scores;
				continue;
			}

			foreach ( $scores as $post_id => $score ) {
				if ( $score > ( $best[ $post_id ] ?? 0.0 ) ) {
					$best[ $post_id ] = $score;
				}
			}
		}

		return $best;
	}

	private function value( int $code, Engine $engine ): float {
		$evaluated = $this->occurrences->evaluate_codes( array( $code ), $engine, $this->eligibility );

		return $evaluated[ $code ] ?? 0.0;
	}

	/**
	 * @param non-empty-array<Clause> $clauses
	 *
	 * @return list<string>
	 */
	private static function terms( array $clauses ): array {
		return array_values( array_unique( array_merge( ...array_map( fn ( Clause $clause ) => $clause->terms(), array_values( $clauses ) ) ) ) );
	}
}
