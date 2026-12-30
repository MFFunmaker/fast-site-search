<?php

namespace FastSiteSearch\Indexing\Application\Contracts;

/**
 * Uncompressed bounds and per-field maximum occurrence statistics for one posting block, allowing a search engine to skip
 * non-competitive blocks before decompressing them.
 */
final readonly class BlockSummary {

	/**
	 * @param int                              $first_post Lowest post ID stored in the block.
	 * @param int                              $last_post  Highest post ID stored in the block.
	 * @param array<int, array{int, float}>    $field_max  By field number: [max_frequency, max_frequency_per_length].
	 */
	public function __construct(
		public int $first_post,
		public int $last_post,
		public array $field_max,
	) {}
}
