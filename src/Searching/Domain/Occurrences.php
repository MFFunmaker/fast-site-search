<?php

namespace FastSiteSearch\Searching\Domain;

/**
 * Where the terms occur.
 */
interface Occurrences {

	/**
	 * Tells which terms will be asked for, so that they can be fetched together.
	 *
	 * @param list<string>           $terms
	 * @param array<int, mixed>|null $only  When given, only occurrences for these post IDs (as keys) are needed.
	 */
	public function load( array $terms, ?array $only = null ): void;

	/**
	 * All occurrences of a term. There may be hundreds of thousands, so they are not objects but lists of numbers: a post
	 * ID, the code of the occurrence, the next post ID and so on.
	 *
	 * @param array<int, mixed>|null $only When given, the adapter may omit occurrences outside these post IDs (as keys).
	 *
	 * @return iterable<array<int, int>> Each list starts at key 1.
	 */
	public function of( string $term, ?array $only = null ): iterable;

	/**
	 * Lets the adapter free occurrences that will not be needed again in this ranking.
	 *
	 * @param list<string> $terms Empty to free all.
	 */
	public function release( array $terms = array() ): void;

	/**
	 * Prefetches lightweight block summaries for upper-bound pruning before deciding which posting ranges need to be read.
	 *
	 * @param list<string> $terms
	 */
	public function load_summaries( array $terms ): void;

	/**
	 * Batch-fetches any posting bodies overlapping [min_post, max_post] that were deferred by load_summaries().
	 *
	 * @param list<string> $terms
	 */
	public function load_range( array $terms, int $min_post, int $max_post ): void;

	/**
	 * Uncompressed block summaries for a term, or an empty list when unavailable.
	 *
	 * @return list<OccurrenceBlock>
	 */
	public function blocks( string $term ): array;

	/**
	 * Zero-copy SoA runs of a term from blocks that overlap [min_post, max_post]. Each yielded tuple is
	 * [first_post, count, values] where values[1..count] are post-ID deltas (cumulative from first_post) and
	 * values[(count+1)..(2*count)] are occurrence codes.
	 *
	 * @return iterable<array{int, int, array<int, int>}>
	 */
	public function of_range( string $term, int $min_post, int $max_post ): iterable;

	/**
	 * What a code stands for. Many occurrences have the same one.
	 */
	public function meaning( int $code ): Occurrence;
}
