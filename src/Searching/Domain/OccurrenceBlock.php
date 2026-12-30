<?php

namespace FastSiteSearch\Searching\Domain;

/**
 * Uncompressed summary of one block of a term's occurrences, in the language of Searching: post-ID span and per-field
 * maximum occurrence statistics for upper-bound Block-Max WAND pruning.
 */
final readonly class OccurrenceBlock {

	/**
	 * @param int                                     $first_post  Lowest post ID in this block.
	 * @param int                                     $last_post   Highest post ID in this block.
	 * @param array<string, array{int, float, float}> $field_stats By field name: [max_frequency, max_density, average_length].
	 */
	public function __construct(
		public int $first_post,
		public int $last_post,
		public array $field_stats,
	) {}
}
