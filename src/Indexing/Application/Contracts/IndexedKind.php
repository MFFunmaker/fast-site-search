<?php

namespace IkesFastSiteSearch\Indexing\Application\Contracts;

/**
 * A post type and status that posts in the index have.
 */
final readonly class IndexedKind {

	/**
	 * @param int $posts How many posts are of this kind.
	 */
	public function __construct(
		public string $type,
		public string $status,
		public int $posts,
	) {}
}
