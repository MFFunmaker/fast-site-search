<?php

namespace FastSiteSearch\Indexing\Domain;

interface Index {

	/**
	 * Adds the entries, each in place of what the index had for its post.
	 *
	 * @param list<Entry> $entries
	 */
	public function put( array $entries ): void;

	/**
	 * @param list<int> $post_ids Those the index does not have are ignored.
	 */
	public function remove( array $post_ids ): void;

	/**
	 * Every change so far is in: counts again in how many posts each term is, and lets searches use the index if this
	 * was its first build.
	 */
	public function settle(): void;
}
