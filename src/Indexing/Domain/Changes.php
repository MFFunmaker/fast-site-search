<?php

namespace IkesFastSiteSearch\Indexing\Domain;

/**
 * The posts that changed since they were last indexed.
 */
interface Changes {

	/**
	 * Gives first what somebody has changed last. The posts that only show something that has changed come after all others,
	 * the newest first.
	 *
	 * @param int $skip So many of the first ones are left out.
	 *
	 * @return array<int, int> Up to $limit changed posts in the order of their IDs, without those set aside: post ID =>
	 *     revision, which is at least 1.
	 */
	public function next( int $limit, int $skip = 0 ): array;

	/**
	 * @param list<int> $post_ids
	 *
	 * @return array<int, int> Those of these posts that wait: post ID => revision.
	 */
	public function among( array $post_ids ): array;

	/**
	 * Keeps a change that can't be indexed out of the way of the others. A post that changed again meanwhile is not set
	 * aside.
	 */
	public function set_aside( int $post_id, int $revision, string $reason ): void;

	/**
	 * Has a post of a new index read after all others.
	 */
	public function postpone( int $post_id ): void;

	/**
	 * Notes that a post could not be read into a new index.
	 */
	public function add_failure( int $post_id, string $reason ): void;

	/**
	 * Puts all that were set aside back in line.
	 */
	public function retry(): void;

	/**
	 * Adds the posts that differ from what the index has of them, because something changed them without telling
	 * WordPress.
	 */
	public function add_unnoticed(): void;

	/**
	 * How many wait, without those set aside.
	 */
	public function count(): int;

	/**
	 * How many were set aside.
	 */
	public function count_failures(): int;

	/**
	 * @return array<int, string> Why posts were set aside, by post ID.
	 */
	public function failures( int $limit ): array;
}
