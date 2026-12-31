<?php

namespace IkesFastSiteSearch\Searching\Domain;

use IkesFastSiteSearch\Language\Domain\Word;

/**
 * A word of a search, with what its place in the search tells about it.
 */
final readonly class TypedWord {

	/**
	 * @param bool $may_be_unfinished Whether it may be the beginning of a longer word.
	 */
	public function __construct(
		public Word $word,
		public bool $may_be_unfinished,
	) {}
}
