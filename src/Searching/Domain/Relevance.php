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
	public const float SATURATION = 1.2;

	/**
	 * The most common words of a search, as long as they have together less than this part of its rarity, bring in no posts
	 * of their own. Those would never be among the first, and there are very many.
	 */
	private const float LEAST_SHARE = 0.1;

	/**
	 * When a search's leading clauses have more postings than this, they are loaded and released in groups so peak memory
	 * stays low even for twenty very common words.
	 */
	private const int BATCH_POSTINGS = 100_000;

	/** Post-ID width of one cache-resident scoring window (~256 KB max HashTable, stays inside CPU L2 cache). */
	private const int WINDOW = 8192;

	/** Minimum posts for a leading term before Block-Max WAND windowing can outperform a direct SoA scan. */
	private const int WINDOW_MIN_POSTS = 500;

	/** Relative slack factor guarding IEEE 754 float32 header rounding in Block-Max WAND upper bounds. */
	private const float BOUND_SLACK = 1.00001;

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
	 * @param int|null $top_k      When set, only the top K posts need to be kept in memory, enabling cache-resident
	 *     windowed scoring and Block-Max WAND pruning.
	 * @param bool     $need_total When false alongside $top_k (e.g. WP_Query no_found_rows), non-competitive blocks are
	 *     skipped entirely without decompression.
	 */
	public function rank( Requirement $requirement, Breadth $breadth = Breadth::BEST_FIRST, ?int $top_k = null, bool $need_total = true ): Ranking {
		$needed = $requirement->needed;

		if ( ! $needed ) {
			return new Ranking( array() );
		}

		usort( $needed, fn ( Clause $a, Clause $b ) => $a->most_posts() <=> $b->most_posts() );

		$clauses  = array( ...$needed, ...$requirement->extras );
		$rarities = array_map( fn ( Clause $clause ) => $clause->rarity( $this->posts ), $clauses );
		$leading  = $this->leading( array_slice( $rarities, 0, count( $needed ) ) );

		if ( $top_k !== null && $top_k > 0 && ( count( $needed ) === 1 || $breadth === Breadth::WIDEST ) ) {
			$windowed = $this->rank_windowed( $needed, $requirement->extras, $rarities, $leading, $top_k, $need_total );

			if ( $windowed !== null ) {
				return $windowed;
			}
		}

		if ( $breadth === Breadth::WIDEST && count( $needed ) > 1 ) {
			$scores = $this->with_any( $needed, $rarities, $leading, $requirement->extras );
		} else {
			$scores = $this->with_every( $needed, $rarities, $breadth->enough() );

			if ( count( $needed ) > 1 && count( $scores ) < $breadth->enough() ) {
				if ( $top_k !== null && $top_k > 0 ) {
					$windowed = $this->rank_windowed( $needed, $requirement->extras, $rarities, $leading, $top_k, $need_total );

					if ( $windowed !== null ) {
						return $windowed;
					}
				}

				$scores = $this->with_any( $needed, $rarities, $leading, $requirement->extras );
			}
		}

		if ( $scores && $requirement->extras ) {
			$this->occurrences->load( array_merge( ...array_map( fn ( Clause $clause ) => $clause->terms(), $requirement->extras ) ), $scores );

			foreach ( $requirement->extras as $i => $clause ) {
				foreach ( $this->score( $clause, $rarities[ count( $needed ) + $i ], $scores ) as $post_id => $score ) {
					$scores[ $post_id ] += $score;
				}
			}
		}

		return new Ranking( $scores, $clauses, count( $needed ), $leading, $rarities );
	}

	/**
	 * Priority-Window cache-resident scoring with Dynamic Block-Max WAND pruning.
	 *
	 * Evaluates disjoint post-ID windows in descending order of exact BM25F upper bound (computed from uncompressed block
	 * headers and live Engine weights):
	 * - When $need_total is false, stops immediately once the next window's upper bound cannot beat the K-th score.
	 * - When $need_total is true, skips non-leading clauses, stopwords ($extras), and BM25F scoring math in non-competitive
	 *   windows while still computing exact found_posts and keeping peak memory bounded to one L2-sized window.
	 *
	 * @param non-empty-list<Clause> $needed
	 * @param list<Clause>           $extras
	 * @param list<float>            $rarities
	 *
	 * @return Ranking|null Null when block summaries are unavailable or too few blocks exist to benefit from windowing.
	 */
	private function rank_windowed( array $needed, array $extras, array $rarities, int $leading, int $top_k, bool $need_total ): ?Ranking {
		if ( $this->posts < self::WINDOW_MIN_POSTS ) {
			return null;
		}

		$has_large = false;

		for ( $i = 0; $i < $leading && ! $has_large; $i++ ) {
			foreach ( $needed[ $i ]->readings as $reading ) {
				foreach ( $reading->terms() as $known ) {
					if ( $known->posts >= self::WINDOW_MIN_POSTS ) {
						$has_large = true;
						break 2;
					}
				}
			}
		}

		if ( ! $has_large ) {
			return null;
		}

		$all_clauses = array( ...$needed, ...$extras );
		$all_terms   = array_values( array_unique( array_merge( ...array_map( fn ( Clause $clause ) => $clause->terms(), $all_clauses ) ) ) );

		$this->occurrences->load_summaries( $all_terms );

		/** @var array<string, list<OccurrenceBlock>> $blocks_by_term */
		$blocks_by_term = array();
		/** @var array<string, list<float>> $block_max_by_term */
		$block_max_by_term = array();
		$leading_blocks    = array();
		$leading_count     = 0;

		foreach ( $all_terms as $term ) {
			$blocks = $this->occurrences->blocks( $term );

			if ( ! $blocks ) {
				continue;
			}

			$blocks_by_term[ $term ]    = $blocks;
			$block_max_by_term[ $term ] = array_map( $this->block_max_value( ... ), $blocks );
		}

		for ( $i = 0; $i < $leading; $i++ ) {
			foreach ( $needed[ $i ]->terms() as $term ) {
				foreach ( $blocks_by_term[ $term ] ?? array() as $block ) {
					$leading_blocks[] = array( $block->first_post, $block->last_post );
					++$leading_count;
				}
			}
		}

		// Single-block rare terms are faster on the direct path without window-building overhead.
		if ( $leading_count < 2 ) {
			return null;
		}

		$windows = $leading === 1 && count( $needed[0]->terms() ) === 1
			? $leading_blocks
			: self::build_windows( $leading_blocks, $blocks_by_term[ $needed[0]->terms()[0] ] ?? array() );

		if ( count( $windows ) < 2 ) {
			return null;
		}

		// Score each window's exact BM25F upper bound across all clauses (leading + non-leading + extras).
		$ranked_windows = array();

		foreach ( $windows as [ $start, $end ] ) {
			$upper         = 0.0;
			$clause_uppers = array();

			foreach ( $all_clauses as $c => $clause ) {
				$c_upper             = $this->clause_window_upper( $clause, $rarities[ $c ], $start, $end, $blocks_by_term, $block_max_by_term );
				$clause_uppers[ $c ] = $c_upper;
				$upper              += $c_upper;
			}

			$ranked_windows[] = array( $upper, $start, $end, $clause_uppers );
		}

		usort(
			$ranked_windows,
			static function ( array $a, array $b ): int {
				$by_upper = $b[0] <=> $a[0];

				return $by_upper !== 0 ? $by_upper : ( $b[2] <=> $a[2] );
			}
		);

		$top             = array();
		$threshold_score = -INF;
		$threshold_id    = PHP_INT_MIN;
		$total           = 0;
		$total_clauses   = count( $all_clauses );

		foreach ( $ranked_windows as [ $upper, $start, $end, $clause_uppers ] ) {
			$is_prunable = count( $top ) >= $top_k && $upper * self::BOUND_SLACK < $threshold_score;

			if ( $is_prunable ) {
				if ( ! $need_total ) {
					// Windows are sorted by upper bound DESC: no remaining window can enter the top K.
					break;
				}

				// Exact found_posts mode: skip non-leading clauses, stopwords, and BM25F math in this window.
				$leading_clauses = array_slice( $needed, 0, $leading );
				$this->occurrences->load_range( array_merge( ...array_map( fn ( Clause $clause ) => $clause->terms(), $leading_clauses ) ), $start, $end );
				$present = $this->present_in_window( $leading_clauses, $start, $end );

				if ( $present ) {
					$total += count( $this->eligibility->filter( $present ) );
				}

				continue;
			}

			if ( ! $need_total && count( $top ) >= $top_k && $total_clauses >= 2 ) {
				// Window-local Block-Max MaxScore: split clauses into non-essential vs essential for this window,
				// score only essential leading clauses first, and skip non-essential clauses whenever no post can win.
				$scores = $this->score_window_maxscore( $all_clauses, $rarities, $leading, $clause_uppers, $start, $end, $threshold_score );
			} else {
				$needed_terms = array();

				for ( $i = 0, $n = count( $needed ); $i < $n; $i++ ) {
					if ( $clause_uppers[ $i ] > 0.0 ) {
						array_push( $needed_terms, ...$needed[ $i ]->terms() );
					}
				}

				if ( $needed_terms ) {
					$this->occurrences->load_range( $needed_terms, $start, $end );
				}

				$scores = array();

				for ( $i = 0; $i < $leading; $i++ ) {
					if ( $clause_uppers[ $i ] <= 0.0 ) {
						continue;
					}

					$scored = $this->score_window( $needed[ $i ], $rarities[ $i ], $start, $end );

					if ( ! $scores ) {
						$scores = $scored;
					} else {
						foreach ( $scored as $post_id => $score ) {
							$scores[ $post_id ] = ( $scores[ $post_id ] ?? 0.0 ) + $score;
						}
					}
				}

				if ( ! $scores ) {
					continue;
				}

				for ( $i = $leading, $n = count( $needed ); $i < $n; $i++ ) {
					if ( $clause_uppers[ $i ] <= 0.0 ) {
						continue;
					}

					foreach ( $this->score_window( $needed[ $i ], $rarities[ $i ], $start, $end, $scores ) as $post_id => $score ) {
						$scores[ $post_id ] += $score;
					}
				}

				$scores = $this->eligibility->filter( $scores );

				if ( ! $scores ) {
					continue;
				}

				$total += count( $scores );

				$extra_terms = array();

				foreach ( $extras as $e => $clause ) {
					if ( $clause_uppers[ count( $needed ) + $e ] > 0.0 ) {
						array_push( $extra_terms, ...$clause->terms() );
					}
				}

				if ( $extra_terms ) {
					$this->occurrences->load_range( $extra_terms, $start, $end );
				}

				foreach ( $extras as $e => $clause ) {
					$c = count( $needed ) + $e;

					if ( $clause_uppers[ $c ] <= 0.0 ) {
						continue;
					}

					foreach ( $this->score_window( $clause, $rarities[ $c ], $start, $end, $scores ) as $post_id => $score ) {
						$scores[ $post_id ] += $score;
					}
				}
			}

			if ( ! $scores ) {
				continue;
			}

			$added = false;

			foreach ( $scores as $post_id => $score ) {
				$value = (float) $score;

				if ( count( $top ) < $top_k || $value > $threshold_score || ( $value === $threshold_score && $post_id > $threshold_id ) ) {
					$top[ $post_id ] = $value;
					$added           = true;
				}
			}

			if ( $added && count( $top ) >= $top_k ) {
				krsort( $top );
				arsort( $top );

				if ( count( $top ) > $top_k ) {
					$top = array_slice( $top, 0, $top_k, true );
				}

				$threshold_score = (float) end( $top );
				$threshold_id    = (int) array_key_last( $top );
			}
		}

		return new Ranking( $top, $all_clauses, count( $needed ), $leading, $rarities, $need_total ? $total : null );
	}

	/**
	 * Window-local Block-Max MaxScore (Turtle & Flood / Ding & Suel) for no_found_rows queries:
	 * partitions active clauses into non-essential (combined upper bound < threshold) and essential leading clauses,
	 * scores essential clauses first, prunes dead candidates, and skips non-essential clauses completely when none survive.
	 *
	 * @param list<Clause>       $all_clauses
	 * @param list<float>        $rarities
	 * @param array<int, float>  $clause_uppers
	 *
	 * @return array<int, float>
	 */
	private function score_window_maxscore( array $all_clauses, array $rarities, int $leading, array $clause_uppers, int $start, int $end, float $threshold_score ): array {
		$non_essential_max = 0.0;
		$non_essential     = array();
		$leading_active    = array();

		for ( $c = $leading, $n = count( $all_clauses ); $c < $n; $c++ ) {
			if ( $clause_uppers[ $c ] > 0.0 ) {
				$non_essential[]    = $c;
				$non_essential_max += $clause_uppers[ $c ];
			}
		}

		for ( $c = 0; $c < $leading; $c++ ) {
			if ( $clause_uppers[ $c ] > 0.0 ) {
				$leading_active[ $c ] = $clause_uppers[ $c ];
			}
		}

		if ( ! $leading_active ) {
			return array();
		}

		// Move lowest-upper-bound leading clauses into non-essential while combined non-essential sum stays < threshold.
		asort( $leading_active );
		$essential = array();

		foreach ( $leading_active as $c => $u ) {
			if ( ( $non_essential_max + $u ) * self::BOUND_SLACK < $threshold_score ) {
				$non_essential[]    = $c;
				$non_essential_max += $u;
			} else {
				$essential[] = $c;
			}
		}

		if ( ! $essential ) {
			return array();
		}

		$essential_terms = array();

		foreach ( $essential as $c ) {
			array_push( $essential_terms, ...$all_clauses[ $c ]->terms() );
		}

		$this->occurrences->load_range( $essential_terms, $start, $end );

		$scores = array();
		$parts  = array();
		sort( $essential );

		foreach ( $essential as $c ) {
			$parts[ $c ] = $this->score_window( $all_clauses[ $c ], $rarities[ $c ], $start, $end );

			if ( ! $scores ) {
				$scores = $parts[ $c ];
			} else {
				foreach ( $parts[ $c ] as $post_id => $score ) {
					$scores[ $post_id ] = ( $scores[ $post_id ] ?? 0.0 ) + $score;
				}
			}
		}

		if ( ! $scores ) {
			return array();
		}

		// Drop candidates that cannot reach threshold even with every non-essential clause at its block upper bound.
		$cutoff = $threshold_score - $non_essential_max * self::BOUND_SLACK;

		if ( $cutoff > 0.0 ) {
			foreach ( $scores as $post_id => $score ) {
				if ( $score * self::BOUND_SLACK < $cutoff ) {
					unset( $scores[ $post_id ] );
				}
			}
		}

		if ( ! $scores ) {
			return array();
		}

		$scores = $this->eligibility->filter( $scores );

		if ( ! $scores || ! $non_essential ) {
			return $scores;
		}

		// Score non-essential clauses highest-upper-bound first, loading their bodies only after essential candidates survive.
		usort( $non_essential, static fn ( int $a, int $b ): int => $clause_uppers[ $b ] <=> $clause_uppers[ $a ] );
		$non_essential_terms = array();

		foreach ( $non_essential as $c ) {
			array_push( $non_essential_terms, ...$all_clauses[ $c ]->terms() );
		}

		$this->occurrences->load_range( $non_essential_terms, $start, $end );
		$remaining = $non_essential_max;

		foreach ( $non_essential as $c ) {
			$parts[ $c ] = $this->score_window( $all_clauses[ $c ], $rarities[ $c ], $start, $end, $scores );

			foreach ( $parts[ $c ] as $post_id => $score ) {
				$scores[ $post_id ] += $score;
			}

			$remaining -= $clause_uppers[ $c ];
			$cutoff     = $threshold_score - max( 0.0, $remaining ) * self::BOUND_SLACK;

			if ( $cutoff > 0.0 ) {
				foreach ( $scores as $post_id => $score ) {
					if ( $score * self::BOUND_SLACK < $cutoff ) {
						unset( $scores[ $post_id ] );
					}
				}
			}

			if ( ! $scores ) {
				return array();
			}
		}

		// The order in which the parts are added up can change the last digit of a score. Posts that are equally good only keep
		// their places from one page to the next when it is the same order everywhere.
		ksort( $parts );

		foreach ( $scores as $post_id => $score ) {
			$scores[ $post_id ] = array_sum( array_column( $parts, $post_id ) );
		}

		return $scores;
	}

	private function block_max_value( OccurrenceBlock $block ): float {
		if ( ! $block->field_stats ) {
			return INF;
		}

		$sum = 0.0;

		foreach ( $block->field_stats as $field => [ $max_freq, $max_density, $avg_length ] ) {
			$sum += $this->engine->max_value( $field, $avg_length, $max_freq, $max_density );
		}

		return $sum;
	}

	/**
	 * Exact upper bound on a clause's contribution to any post inside [start, end].
	 *
	 * @param array<string, list<OccurrenceBlock>> $blocks_by_term
	 * @param array<string, list<float>>           $block_max_by_term
	 */
	private function clause_window_upper( Clause $clause, float $rarity, int $start, int $end, array $blocks_by_term, array $block_max_by_term ): float {
		$clause_upper = 0.0;

		foreach ( $clause->readings as $reading ) {
			$weights       = $reading->weights();
			$max_closeness = max( $weights );
			$sum_upper     = 0.0;

			foreach ( array_keys( $weights ) as $term ) {
				$term   = (string) $term;
				$blocks = $blocks_by_term[ $term ] ?? null;

				if ( ! $blocks ) {
					continue;
				}

				$term_max = self::overlapping_term_max( $blocks, $block_max_by_term[ $term ], $start, $end );

				if ( $term_max > 0.0 ) {
					$sum_upper += $term_max;
				}
			}

			if ( $sum_upper > 0.0 ) {
				$reading_upper = is_finite( $sum_upper )
					? $rarity * $max_closeness * $sum_upper / ( self::SATURATION + $sum_upper )
					: $rarity * $max_closeness;

				if ( $reading_upper > $clause_upper ) {
					$clause_upper = $reading_upper;
				}
			}
		}

		return $clause_upper;
	}

	/**
	 * Maximum per-block value for one term across blocks overlapping [start, end].
	 * Because a single post is never split across two blocks of a term, max() is a sound and tight upper bound.
	 *
	 * @param list<OccurrenceBlock> $blocks Sorted by first_post ascending.
	 * @param list<float>           $maxes
	 */
	private static function overlapping_term_max( array $blocks, array $maxes, int $start, int $end ): float {
		// Binary search for the first block with last_post >= start.
		$lo = 0;
		$hi = count( $blocks );

		while ( $lo < $hi ) {
			$mid = ( $lo + $hi ) >> 1;

			if ( $blocks[ $mid ]->last_post < $start ) {
				$lo = $mid + 1;
			} else {
				$hi = $mid;
			}
		}

		$best = 0.0;

		for ( $i = $lo, $n = count( $blocks ); $i < $n; $i++ ) {
			if ( $blocks[ $i ]->first_post > $end ) {
				break;
			}

			if ( $maxes[ $i ] > $best ) {
				$best = $maxes[ $i ];
			}
		}

		return $best;
	}

	/**
	 * Partitions active leading-block spans into disjoint post-ID windows aligned to primary block boundaries when
	 * possible, so sparse 32-bit post IDs never iterate empty gaps and straddling block re-inflates are minimized.
	 *
	 * @param non-empty-list<array{int, int}> $intervals      [first_post, last_post] spans.
	 * @param list<OccurrenceBlock>           $primary_blocks Blocks of the primary leading term for clean alignment.
	 *
	 * @return list<array{int, int}> Disjoint ascending [start, end] windows.
	 */
	private static function build_windows( array $intervals, array $primary_blocks = array() ): array {
		usort( $intervals, static fn ( array $a, array $b ): int => $a[0] <=> $b[0] );

		// Merge into disjoint active spans first.
		$merged = array();

		foreach ( $intervals as [ $first, $last ] ) {
			$last_idx = count( $merged ) - 1;

			if ( $last_idx >= 0 && $first <= $merged[ $last_idx ][1] + 1 ) {
				if ( $last > $merged[ $last_idx ][1] ) {
					$merged[ $last_idx ][1] = $last;
				}
			} else {
				$merged[] = array( $first, $last );
			}
		}

		$boundaries = array();

		foreach ( $primary_blocks as $block ) {
			$boundaries[] = $block->last_post;
		}

		$windows = array();

		foreach ( $merged as [ $span_start, $span_end ] ) {
			if ( $span_end - $span_start < self::WINDOW ) {
				$windows[] = array( $span_start, $span_end );
				continue;
			}

			if ( intdiv( $span_end - $span_start, self::WINDOW ) <= 256 ) {
				$at = $span_start;
				$b  = 0;
				$bn = count( $boundaries );

				while ( $at <= $span_end ) {
					$target = min( $span_end, $at + self::WINDOW - 1 );

					// Snap window end to the nearest primary block boundary within [at, target] to avoid splitting blocks.
					if ( $target < $span_end && $bn > 0 ) {
						while ( $b < $bn && $boundaries[ $b ] < $at ) {
							++$b;
						}

						$snapped = null;

						while ( $b < $bn && $boundaries[ $b ] <= $target ) {
							$snapped = $boundaries[ $b ];
							++$b;
						}

						if ( $snapped !== null && $snapped >= $at ) {
							$target = $snapped;
						}
					}

					$windows[] = array( $at, $target );
					$at        = $target + 1;
				}

				continue;
			}

			// Huge sparse span (e.g. post IDs 1 and 4,294,967,295): slice only at actual block boundaries.
			$points = array(
				$span_start => true,
				$span_end   => true,
			);

			foreach ( $intervals as [ $first, $last ] ) {
				if ( $first >= $span_start && $first <= $span_end ) {
					$points[ $first ] = true;
				}

				if ( $last >= $span_start && $last < $span_end ) {
					$points[ $last + 1 ] = true;
				}
			}

			$sorted = array_keys( $points );
			sort( $sorted, SORT_NUMERIC );

			for ( $i = 0, $n = count( $sorted ); $i < $n; $i++ ) {
				$w_start = $sorted[ $i ];
				$w_end   = $i + 1 < $n ? $sorted[ $i + 1 ] - 1 : $span_end;

				if ( $w_start <= $w_end ) {
					$windows[] = array( $w_start, $w_end );
				}
			}
		}

		return $windows;
	}

	/**
	 * Marks posts inside [start, end] that have at least one eligible positive-weight occurrence in any leading clause,
	 * skipping BM25F saturation arithmetic when a window cannot enter the top K.
	 *
	 * @param list<Clause> $clauses
	 *
	 * @return array<int, true>
	 */
	private function present_in_window( array $clauses, int $start, int $end ): array {
		$present = array();
		$values  = &$this->values;

		foreach ( $clauses as $clause ) {
			foreach ( $clause->terms() as $term ) {
				foreach ( $this->occurrences->of_range( $term, $start, $end ) as [ $post_id, $count, $ints ] ) {
					for ( $i = 1; $i <= $count; $i++ ) {
						$post_id += $ints[ $i ];

						if ( $post_id < $start ) {
							continue;
						}

						if ( $post_id > $end ) {
							break;
						}

						if ( isset( $present[ $post_id ] ) ) {
							continue;
						}

						$code  = $ints[ $i + $count ];
						$value = $values[ $code ] ??= $this->value( $code );

						if ( $value > 0 ) {
							$present[ $post_id ] = true;
						}
					}
				}
			}
		}

		return $present;
	}

	/**
	 * Scores one clause strictly within [start, end] using zero-copy SoA runs.
	 *
	 * @param array<int, mixed>|null $only
	 *
	 * @return array<int, float>
	 */
	private function score_window( Clause $clause, float $rarity, int $start, int $end, ?array $only = null ): array {
		$values = &$this->values;

		if ( count( $clause->readings ) === 1 ) {
			$weights = $clause->readings[0]->weights();

			if ( min( $weights ) === max( $weights ) ) {
				$sums = array();

				foreach ( array_keys( $weights ) as $term ) {
					foreach ( $this->occurrences->of_range( (string) $term, $start, $end ) as [ $post_id, $count, $ints ] ) {
						if ( $only === null ) {
							for ( $i = 1; $i <= $count; $i++ ) {
								$post_id += $ints[ $i ];

								if ( $post_id < $start ) {
									continue;
								}

								if ( $post_id > $end ) {
									break;
								}

								$code  = $ints[ $i + $count ];
								$value = $values[ $code ] ??= $this->value( $code );

								if ( $value > 0 ) {
									$sums[ $post_id ] = ( $sums[ $post_id ] ?? 0.0 ) + $value;
								}
							}
						} else {
							for ( $i = 1; $i <= $count; $i++ ) {
								$post_id += $ints[ $i ];

								if ( $post_id < $start ) {
									continue;
								}

								if ( $post_id > $end ) {
									break;
								}

								if ( ! isset( $only[ $post_id ] ) ) {
									continue;
								}

								$code  = $ints[ $i + $count ];
								$value = $values[ $code ] ??= $this->value( $code );

								if ( $value > 0 ) {
									$sums[ $post_id ] = ( $sums[ $post_id ] ?? 0.0 ) + $value;
								}
							}
						}
					}
				}

				$most = $rarity * reset( $weights );

				foreach ( $sums as &$sum ) {
					$sum = $most * $sum / ( self::SATURATION + $sum );
				}

				unset( $sum );

				return $sums;
			}
		}

		$scores = array();

		foreach ( $clause->readings as $reading ) {
			$weights = $reading->weights();
			$is_even = min( $weights ) === max( $weights );
			$sums    = array();
			$nearest = array();

			foreach ( $weights as $term => $weight ) {
				foreach ( $this->occurrences->of_range( (string) $term, $start, $end ) as [ $post_id, $count, $ints ] ) {
					for ( $i = 1; $i <= $count; $i++ ) {
						$post_id += $ints[ $i ];

						if ( $post_id < $start ) {
							continue;
						}

						if ( $post_id > $end ) {
							break;
						}

						if ( $only !== null && ! isset( $only[ $post_id ] ) ) {
							continue;
						}

						$code  = $ints[ $i + $count ];
						$value = $values[ $code ] ??= $this->value( $code );

						if ( $value > 0 ) {
							$sums[ $post_id ] = ( $sums[ $post_id ] ?? 0.0 ) + $value;

							if ( ! $is_even && $weight > ( $nearest[ $post_id ] ?? 0.0 ) ) {
								$nearest[ $post_id ] = $weight;
							}
						}
					}
				}
			}

			$most = $rarity * reset( $weights );

			foreach ( $sums as $post_id => $sum ) {
				$score = ( $is_even ? $most : $rarity * $nearest[ $post_id ] ) * $sum / ( self::SATURATION + $sum );

				if ( $score > ( $scores[ $post_id ] ?? 0.0 ) ) {
					$scores[ $post_id ] = $score;
				}
			}
		}

		return $scores;
	}

	/**
	 * @param non-empty-list<Clause> $clauses  The rarest first.
	 * @param list<float>            $rarities
	 *
	 * @return array<int, float> The posts that meet all of them. Fewer than are enough may not meet all.
	 */
	private function with_every( array $clauses, array $rarities, int $enough ): array {
		$this->occurrences->load( $clauses[0]->terms() );
		$scores = $this->score( $clauses[0], $rarities[0] );

		for ( $i = 1, $end = count( $clauses ); $i < $end; $i++ ) {
			if ( count( $scores ) < $enough ) {
				return $scores;
			}

			$this->occurrences->load( $clauses[ $i ]->terms(), $scores );
			$both = array();

			foreach ( $this->score( $clauses[ $i ], $rarities[ $i ], $scores ) as $post_id => $score ) {
				$both[ $post_id ] = $scores[ $post_id ] + $score;
			}

			$scores = $both;
		}

		return $this->eligibility->filter( $scores );
	}

	/**
	 * @param non-empty-list<Clause> $clauses  The rarest first.
	 * @param list<float>            $rarities
	 * @param int                    $leading  How many of them bring in posts.
	 * @param list<Clause>           $extras   Terms that are still needed afterwards must not be released early.
	 *
	 * @return array<int, float> The posts that meet at least one of those.
	 */
	private function with_any( array $clauses, array $rarities, int $leading, array $extras ): array {
		$scores      = array();
		$clause_uses = array();

		foreach ( array( ...$clauses, ...$extras ) as $clause ) {
			foreach ( $clause->terms() as $term ) {
				$clause_uses[ $term ] = ( $clause_uses[ $term ] ?? 0 ) + 1;
			}
		}

		$groups = $this->batch_groups( array_slice( $clauses, 0, $leading ) );
		$offset = 0;

		foreach ( $groups as $group ) {
			$batch_terms = array_merge( ...array_map( fn ( Clause $clause ) => $clause->terms(), $group ) );
			$this->occurrences->load( $batch_terms );
			$done = array();

			foreach ( $group as $clause ) {
				$scored = $this->score( $clause, $rarities[ $offset ] );

				if ( $offset === 0 ) {
					$scores = $scored;
				} else {
					foreach ( $scored as $post_id => $score ) {
						$scores[ $post_id ] = ( $scores[ $post_id ] ?? 0.0 ) + $score;
					}
				}

				foreach ( $clause->terms() as $term ) {
					if ( --$clause_uses[ $term ] <= 0 ) {
						$done[] = $term;
					}
				}

				++$offset;
			}

			if ( $done && count( $groups ) > 1 ) {
				$this->occurrences->release( $done );
			}
		}

		if ( $scores && $leading < count( $clauses ) ) {
			$rest = array_slice( $clauses, $leading );
			$this->occurrences->load( array_merge( ...array_map( fn ( Clause $clause ) => $clause->terms(), $rest ) ), $scores );

			foreach ( $rest as $j => $clause ) {
				foreach ( $this->score( $clause, $rarities[ $leading + $j ], $scores ) as $post_id => $score ) {
					$scores[ $post_id ] += $score;
				}
			}
		}

		return $this->eligibility->filter( $scores );
	}

	/**
	 * Groups clauses so normal queries load all leading terms in one round-trip while huge common-word queries stream in
	 * memory-bounded batches.
	 *
	 * @param list<Clause> $clauses
	 *
	 * @return list<non-empty-list<Clause>>
	 */
	private function batch_groups( array $clauses ): array {
		$groups = array();
		$group  = array();
		$size   = 0;

		foreach ( $clauses as $clause ) {
			$posts = $clause->most_posts();

			if ( $group && $size + $posts > self::BATCH_POSTINGS ) {
				$groups[] = $group;
				$group    = array();
				$size     = 0;
			}

			$group[] = $clause;
			$size   += $posts;
		}

		if ( $group ) {
			$groups[] = $group;
		}

		return $groups;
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
	 * What each post gets for one clause. This goes through every occurrence of its terms, so it is written to be fast.
	 *
	 * @param array<int, mixed>|null $only The posts that matter, as keys, if not all do.
	 *
	 * @return array<int, float> By post.
	 */
	private function score( Clause $clause, float $rarity, ?array $only = null ): array {
		$values = &$this->values;

		// Most clauses have one reading with uniform weights: score in place without a second HashTable.
		if ( count( $clause->readings ) === 1 ) {
			$weights = $clause->readings[0]->weights();

			if ( min( $weights ) === max( $weights ) ) {
				$sums = array();

				if ( $only === null ) {
					foreach ( array_keys( $weights ) as $term ) {
						foreach ( $this->occurrences->of_range( (string) $term, 0, PHP_INT_MAX ) as [ $post_id, $count, $ints ] ) {
							for ( $i = 1; $i <= $count; $i++ ) {
								$post_id += $ints[ $i ];
								$code     = $ints[ $i + $count ];
								$value    = $values[ $code ] ??= $this->value( $code );

								if ( $value > 0 ) {
									$sums[ $post_id ] = ( $sums[ $post_id ] ?? 0.0 ) + $value;
								}
							}
						}
					}
				} else {
					foreach ( array_keys( $weights ) as $term ) {
						foreach ( $this->occurrences->of( (string) $term, $only ) as $list ) {
							for ( $i = 1, $end = count( $list ); $i < $end; $i += 2 ) {
								$post_id = $list[ $i ];

								if ( ! isset( $only[ $post_id ] ) ) {
									continue;
								}

								$code  = $list[ $i + 1 ];
								$value = $values[ $code ] ??= $this->value( $code );

								if ( $value > 0 ) {
									$sums[ $post_id ] = ( $sums[ $post_id ] ?? 0.0 ) + $value;
								}
							}
						}
					}
				}

				$most = $rarity * reset( $weights );

				foreach ( $sums as &$sum ) {
					$sum = $most * $sum / ( self::SATURATION + $sum );
				}

				unset( $sum );

				return $sums;
			}
		}

		$scores = array();

		foreach ( $clause->readings as $reading ) {
			$weights = $reading->weights();
			$is_even = min( $weights ) === max( $weights );
			$sums    = array();
			$nearest = array();

			if ( $only === null ) {
				foreach ( $weights as $term => $weight ) {
					foreach ( $this->occurrences->of_range( (string) $term, 0, PHP_INT_MAX ) as [ $post_id, $count, $ints ] ) {
						for ( $i = 1; $i <= $count; $i++ ) {
							$post_id += $ints[ $i ];
							$code     = $ints[ $i + $count ];
							$value    = $values[ $code ] ??= $this->value( $code );

							if ( $value > 0 ) {
								$sums[ $post_id ] = ( $sums[ $post_id ] ?? 0.0 ) + $value;

								if ( ! $is_even && $weight > ( $nearest[ $post_id ] ?? 0.0 ) ) {
									$nearest[ $post_id ] = $weight;
								}
							}
						}
					}
				}
			} else {
				foreach ( $weights as $term => $weight ) {
					foreach ( $this->occurrences->of( (string) $term, $only ) as $list ) {
						for ( $i = 1, $end = count( $list ); $i < $end; $i += 2 ) {
							$post_id = $list[ $i ];

							if ( ! isset( $only[ $post_id ] ) ) {
								continue;
							}

							$code  = $list[ $i + 1 ];
							$value = $values[ $code ] ??= $this->value( $code );

							if ( $value > 0 ) {
								$sums[ $post_id ] = ( $sums[ $post_id ] ?? 0.0 ) + $value;

								if ( ! $is_even && $weight > ( $nearest[ $post_id ] ?? 0.0 ) ) {
									$nearest[ $post_id ] = $weight;
								}
							}
						}
					}
				}
			}

			$most = $rarity * reset( $weights );

			foreach ( $sums as $post_id => $sum ) {
				$score = ( $is_even ? $most : $rarity * $nearest[ $post_id ] ) * $sum / ( self::SATURATION + $sum );

				if ( $score > ( $scores[ $post_id ] ?? 0.0 ) ) {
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
