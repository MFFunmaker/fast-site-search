<?php

namespace IkesFastSiteSearch\Searching\Application;

/**
 * The posts that could get to the top of a search if its fields were worth something else.
 */
final readonly class Contenders {

	/**
	 * @param list<int> $posts   Post IDs, in no order.
	 * @param bool      $are_all Whether these are all posts that the search could find, whatever its fields are worth.
	 */
	public function __construct(
		public array $posts,
		public bool $are_all,
	) {}
}
