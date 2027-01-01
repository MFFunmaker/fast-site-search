<?php

namespace IkesFastSiteSearch\Searching\Application\Contracts;

/**
 * What the owner of the current site has left out of its search, by rules or one by one. Visitors don't find these posts, and
 * those who work on the site still do, in the admin.
 *
 * A rule is written as
 *
 *     term:12       everything in the category with this number, or with another term, also in those below it
 *     older:2:post  everything of a kind that is older than so many years
 *     below:34      a page with all below it
 */
interface LeftOut {

	/**
	 * @param list<string> $types Post types.
	 *
	 * @return int How many posts of these types visitors can't find because of a rule.
	 */
	public function by_rule( string $rule, array $types ): int;

	/**
	 * @param list<string> $types Post types.
	 *
	 * @return int How many posts of these types visitors can't find because each was left out by itself.
	 */
	public function one_by_one( array $types ): int;

	/**
	 * @param list<string> $types Post types.
	 *
	 * @return list<int> The newest of these.
	 */
	public function newest_of_these( array $types, int $most ): array;

	/**
	 * @param list<string> $types Post types.
	 *
	 * @return list<int> The newest posts that are not left out, neither by a rule nor by themselves.
	 */
	public function newest_others( array $types, int $most ): array;

	/**
	 * Whether a post was left out by itself.
	 */
	public function has( int $post_id ): bool;

	/**
	 * Leaves a post out, or lets visitors find it again. Nobody asks here who may do that.
	 */
	public function set( int $post_id, bool $is_left_out ): void;
}
