<?php

namespace FastSiteSearch\Indexing\Domain;

/**
 * The posts that changed since they were last indexed.
 */
interface Changes {

	/**
	 * @param list<int> $post_ids
	 */
	public function add( array $post_ids ): void;

	/**
	 * Marks every searchable post as changed, and every post in the index, so that those now gone are removed.
	 */
	public function add_everything(): void;

	/**
	 * @return array<int, int> Up to $limit changed posts, without those set aside: post ID => revision.
	 */
	public function next( int $limit ): array;

	/**
	 * Forgets these changes. A post that changed again meanwhile has a newer revision and stays.
	 *
	 * @param array<int, int> $changes As next() returned them.
	 */
	public function finish( array $changes ): void;

	/**
	 * Keeps a change that can't be indexed out of the way of the others. A post that changed again meanwhile is not set
	 * aside.
	 */
	public function set_aside( int $post_id, int $revision, string $reason ): void;

	/**
	 * Puts all that were set aside back in line.
	 */
	public function retry(): void;

	/**
	 * How many wait, without those set aside.
	 */
	public function count(): int;

	/**
	 * @return array<int, string> Why each post was set aside, by post ID.
	 */
	public function failures(): array;
}
