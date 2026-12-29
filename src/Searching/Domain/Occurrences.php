<?php

namespace FastSiteSearch\Searching\Domain;

/**
 * Where the terms occur.
 */
interface Occurrences {

	/**
	 * Tells which terms will be asked for, so that they can be fetched together.
	 *
	 * @param list<string> $terms
	 */
	public function load( array $terms ): void;

	/**
	 * All occurrences of a term. There may be hundreds of thousands, so they are not objects but lists of numbers: a post
	 * ID, the code of the occurrence, the next post ID and so on.
	 *
	 * @return iterable<array<int, int>> Each list starts at key 1.
	 */
	public function of( string $term ): iterable;

	/**
	 * What a code stands for. Many occurrences have the same one.
	 */
	public function meaning( int $code ): Occurrence;
}
