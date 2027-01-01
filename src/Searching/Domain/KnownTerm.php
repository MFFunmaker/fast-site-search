<?php

namespace IkesFastSiteSearch\Searching\Domain;

/**
 * A term that the site's posts use.
 */
final readonly class KnownTerm {

	/**
	 * @param string $stem  If it was looked up by that, and otherwise nothing.
	 * @param int    $posts In how many posts it is.
	 */
	public function __construct(
		public string $text,
		public string $stem,
		public int $posts,
	) {}
}
