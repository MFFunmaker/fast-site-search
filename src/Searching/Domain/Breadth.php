<?php

namespace IkesFastSiteSearch\Searching\Domain;

/**
 * Whether a search also finds posts that have only some of its words.
 */
enum Breadth {

	/** The best posts will be shown first. Then nobody misses these if there are others, and otherwise they come last. */
	case BEST_FIRST;

	/** In any other order they could come before those with all words, so they are found only if there are no others. */
	case OTHER_ORDER;

	/** They are always found. */
	case WIDEST;

	/**
	 * With so many posts that have every word, those with only some of them are not found.
	 */
	public function enough(): int {
		return match ( $this ) {
			self::BEST_FIRST  => 30,
			self::OTHER_ORDER => 1,
			self::WIDEST      => PHP_INT_MAX,
		};
	}
}
