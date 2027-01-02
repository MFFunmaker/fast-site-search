<?php

namespace IkesFastSiteSearch\Indexing\Domain;

/**
 * A new index while it is being made. Entries come in the order of the posts and searches need them in the order of the
 * terms, so they are written down first and sorted later. On an index larger than the database's memory that is many
 * times faster than putting each entry where it belongs.
 */
interface Draft {

	/**
	 * The last post that was saved, or 0. The posts after it have to be read.
	 */
	public function last_post(): int;

	public function add( Entry $entry ): void;

	/**
	 * How many bytes of memory, about, the entries take that were added since the last time they were saved.
	 */
	public function size(): int;

	/**
	 * Saves the entries added since the last time, all or nothing.
	 *
	 * @param int $expected  About how many posts the whole index will have.
	 * @param int $last_post Highest post ID inspected so far, even when none were added.
	 *
	 * @throws DamagedIndex When a small part of it may have been done.
	 * @throws TakenOver When another process may write to the index now.
	 */
	public function save( int $expected, int $last_post = 0 ): void;

	/**
	 * Does one step of the sorting.
	 *
	 * @return bool Whether there is more to do.
	 *
	 * @throws DamagedIndex When a small part of it may have been done.
	 * @throws TakenOver When another process may write to the index now.
	 */
	public function sort_next(): bool;
}
