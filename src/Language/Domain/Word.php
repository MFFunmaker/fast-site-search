<?php

namespace IkesFastSiteSearch\Language\Domain;

/**
 * One word of a search as it was typed. "wi-fi" is one word, though it has two terms.
 */
final readonly class Word {

	/**
	 * @param non-empty-list<string> $terms  Its parts.
	 * @param string|null            $whole  All of it as one term: "wifi", or "12/70".
	 * @param bool                   $is_number  Whether it is a number with parts, such as "12/70". Its parts alone mean
	 *     something else.
	 * @param bool                   $is_start  Whether it is a single character of a script without spaces, which is
	 *     indexed only together with the one after it.
	 */
	public function __construct(
		public array $terms,
		public ?string $whole = null,
		public bool $is_number = false,
		public bool $is_start = false,
	) {}
}
