<?php

namespace IkesFastSiteSearch\Searching\Domain;

/**
 * Where the terms occur.
 */
interface Occurrences {

	/**
	 * Cuts the posts into parts. Whoever looks at one after the other never needs much memory, however large the site is.
	 *
	 * @param list<string> $terms
	 * @param int          $most  In each part, these terms are about so often at most.
	 *
	 * @return non-empty-list<array{int, int}> The lowest and the highest post ID of each part, in rising order. Nearly always
	 *     one part with all.
	 */
	public function parts( array $terms, int $most ): array;

	/**
	 * Tells which terms will be asked for, so that they can be fetched together.
	 *
	 * @param list<string>           $terms
	 * @param array<int, mixed>|null $only  The posts that matter, as keys, if not all do.
	 * @param int                    $first The lowest post ID that matters.
	 * @param int                    $last  The highest one.
	 */
	public function load( array $terms, ?array $only = null, int $first = 0, int $last = PHP_INT_MAX ): void;

	/**
	 * All occurrences of some terms. There may be hundreds of thousands, so they are not objects but lists of numbers. A term
	 * has one list or more, and this goes through one of them:
	 *
	 *     [ $post_id, $steps, $numbers, $codes ] = $list;
	 *
	 *     foreach ( $steps as $i => $step ) {
	 *         $post_id += $step;
	 *         $code     = $codes[ $numbers[ $i ] ];
	 *     }
	 *
	 * @param list<string>           $terms
	 * @param array<int, mixed>|null $only  The posts that matter, as keys, if not all do. The lists may have others as well.
	 * @param int                    $first The lowest post ID that matters.
	 * @param int                    $last  The highest one.
	 *
	 * @return iterable<int|string, array{int, array<int, int>, array<int, int>|null, array<int, int>}> By term, one term
	 *     after the other as they are given. Null numbers means each step index maps directly to the same code index.
	 */
	public function of( array $terms, ?array $only = null, int $first = 0, int $last = PHP_INT_MAX ): iterable;

	/**
	 * Evaluates a batch of occurrence codes for the given engine and eligibility without per-code object overhead.
	 *
	 * @param list<int> $codes
	 *
	 * @return array<int, float> Worth by code.
	 */
	public function evaluate_codes( array $codes, Engine $engine, Eligibility $eligibility ): array;

	/**
	 * Counts distinct posts that contain at least one of the given terms, without exposing posting encoding to callers.
	 *
	 * @param list<string> $terms
	 */
	public function count_posts( array $terms ): int;

	/**
	 * Tells that nothing will be asked for again soon, so that it can be forgotten.
	 */
	public function release(): void;

	/**
	 * What a code stands for. Many occurrences have the same one.
	 */
	public function meaning( int $code ): Occurrence;
}
