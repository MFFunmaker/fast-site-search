<?php

namespace IkesFastSiteSearch\Language\Domain;

/**
 * The terms of a text, and how long the text is.
 */
final readonly class TermCounts {

	/**
	 * @param array<int|string, int> $counts How often each term is in it. PHP turns a term such as "1911" into an integer
	 *     key.
	 * @param int                    $length In words. A word with several spellings, such as "wi-fi", counts once for each
	 *     of its parts and not again for the whole.
	 */
	public function __construct(
		public array $counts,
		public int $length,
	) {}
}
