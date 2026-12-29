<?php

namespace FastSiteSearch\Indexing\Application\Contracts;

final readonly class IndexedTerm {

	/**
	 * @param int $posts In about how many posts it is.
	 */
	public function __construct(
		public int $id,
		public string $text,
		public string $stem,
		public int $posts,
	) {}
}
