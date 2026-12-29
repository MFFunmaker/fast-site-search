<?php

namespace FastSiteSearch\Indexing\Domain;

/**
 * The posts that changed since they were last indexed.
 */
interface Changes {

	/**
	 * @return array<int, int> Up to $limit changed posts, without those set aside: post ID => revision.
	 */
	public function next( int $limit ): array;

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
