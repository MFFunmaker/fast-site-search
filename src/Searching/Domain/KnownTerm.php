<?php

namespace FastSiteSearch\Searching\Domain;

/**
 * A term that the site's posts use.
 */
final readonly class KnownTerm {

	/**
	 * @param int $posts In about how many posts it is.
	 */
	public function __construct(
		public int $id,
		public string $text,
		public string $stem,
		public int $posts,
	) {}
}
