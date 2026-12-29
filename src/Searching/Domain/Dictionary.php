<?php

namespace FastSiteSearch\Searching\Domain;

/**
 * Every term the site's posts use.
 */
interface Dictionary {

	/**
	 * How many posts are indexed.
	 */
	public function posts(): int;

	/**
	 * @param list<string> $stems
	 *
	 * @return list<KnownTerm> All forms of these words.
	 */
	public function with_stems( array $stems ): array;

	/**
	 * @return list<KnownTerm> The most used terms that start so.
	 */
	public function starting_with( string $beginning ): array;

	/**
	 * @param int $edits How many letters may be added, removed, replaced or swapped.
	 *
	 * @return list<KnownTerm> Terms that may be so near: more than are, so check each.
	 */
	public function resembling( string $term, int $edits ): array;

	/**
	 * Whether some post meets every clause.
	 *
	 * @param non-empty-list<Clause> $clauses
	 * @param Engine                 $engine     Only the fields that it searches count.
	 * @param list<string>           $post_types Only posts of these types; any type when empty.
	 */
	public function has_post_with( array $clauses, Engine $engine, array $post_types ): bool;
}
