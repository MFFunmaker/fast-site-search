<?php

namespace IkesFastSiteSearch\Indexing\Application\Contracts;

/**
 * How a site's index is doing.
 */
final readonly class IndexDescription {

	/**
	 * @param bool               $is_searchable  Whether it answers searches. If not, WordPress does.
	 * @param int                $posts          How many posts it has.
	 * @param int                $waiting        How many changes it doesn't have yet.
	 * @param array<int, string> $failures       Why posts could not be indexed, by post ID; not more than twenty.
	 * @param string|null        $stage          How far a new index is, if one is being made.
	 * @param int                $posts_read     How many posts that one has.
	 * @param int                $posts_expected How many it will have, about.
	 * @param bool               $is_held_up     Whether it can't be used, because too many posts failed. They are tried again later.
	 * @param array<int, string> $unprinted      Why posts are found without what their blocks and shortcodes print, by post ID;
	 *     not more than twenty.
	 * @param bool               $is_outdated    Whether visitors don't search yet what was chosen, because that needs a new index.
	 */
	public function __construct(
		public bool $is_searchable,
		public int $posts,
		public int $waiting,
		public array $failures,
		public ?string $stage,
		public int $posts_read,
		public int $posts_expected,
		public bool $is_held_up,
		public array $unprinted = array(),
		public bool $is_outdated = false,
	) {}
}
