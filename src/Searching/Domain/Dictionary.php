<?php

namespace FastSiteSearch\Searching\Domain;

/**
 * Every term that the site's posts use.
 */
interface Dictionary {

	/**
	 * How many posts there are.
	 */
	public function posts(): int;

	/**
	 * @param list<string> $stems
	 *
	 * @return list<KnownTerm> All forms of these words.
	 */
	public function with_stems( array $stems ): array;

	/**
	 * @return list<KnownTerm> Terms that start so. If there are very many, only the most used ones.
	 */
	public function starting_with( string $beginning ): array;

	/**
	 * @param int $edits How many letters may be added, removed, replaced or swapped.
	 *
	 * @return list<KnownTerm> All terms that are so near, and some that are not.
	 */
	public function near( string $term, int $edits ): array;
}
