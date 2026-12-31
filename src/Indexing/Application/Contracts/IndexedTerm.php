<?php

namespace IkesFastSiteSearch\Indexing\Application\Contracts;

/**
 * A term that the index has.
 */
final readonly class IndexedTerm {

	/**
	 * @param int $posts In how many posts it is.
	 */
	public function __construct(
		public string $text,
		public string $stem,
		public int $posts,
	) {}
}
