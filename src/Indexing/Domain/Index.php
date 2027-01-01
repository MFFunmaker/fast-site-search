<?php

namespace IkesFastSiteSearch\Indexing\Domain;

/**
 * An index that searches use, or will soon.
 */
interface Index {

	/**
	 * Brings the index up to date with these changes, all or nothing, and then forgets them. A post that changed again
	 * meanwhile has a newer revision, and stays among the changes.
	 *
	 * @param array<int, int> $changes Post ID => revision, as Changes gives them, or 0 to have the post stay among them.
	 * @param list<Entry>     $entries What the index should have for those posts. A post without an entry is removed.
	 *
	 * @throws DamagedIndex When a small part of it may have been done.
	 * @throws TakenOver When another process may write to the index now.
	 */
	public function apply( array $changes, array $entries ): void;

	/**
	 * How many posts it has.
	 */
	public function posts(): int;
}
