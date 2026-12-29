<?php

namespace FastSiteSearch\Indexing\Application\Contracts;

/**
 * All that other contexts may know about the index. How it is stored is not part of it, and may change.
 */
interface IndexReader {

	/**
	 * The language that the posts were read in. A search has to be read in the same one.
	 */
	public function locale(): string;

	/**
	 * @return list<string> The post types that it covers. Of these it has only what every visitor may read.
	 */
	public function post_types(): array;

	/**
	 * @return list<string> The post statuses that it covers.
	 */
	public function post_statuses(): array;

	/**
	 * How many posts it has.
	 */
	public function posts(): int;

	/**
	 * @return array<int, IndexedField> By the number that occurrences have.
	 */
	public function fields(): array;

	/**
	 * @return array<int, IndexedKind> By the number that occurrences have.
	 */
	public function kinds(): array;

	/**
	 * @param list<string> $stems
	 *
	 * @return list<IndexedTerm> All forms of these words.
	 */
	public function terms_with_stems( array $stems ): array;

	/**
	 * @return list<IndexedTerm> The terms that start so, or the most used ones when there are more than the limit.
	 */
	public function terms_starting_with( string $beginning, int $limit ): array;

	/**
	 * @param int $edits How many letters may be added, removed, replaced or swapped: 1 or 2.
	 *
	 * @return list<IndexedTerm> All terms that are so near and have no digits. Some may be further away.
	 */
	public function terms_near( string $term, int $edits ): array;

	/**
	 * Gets the occurrences of several terms at once, which is quicker than one by one.
	 *
	 * @param list<string> $terms
	 */
	public function load( array $terms ): void;

	/**
	 * In which posts a term is. This is all that a ranking needs, and there can be hundreds of thousands, so it is lists
	 * of plain numbers: a post ID, the code of an occurrence in it, the next post ID and so on. The post IDs go up, and a
	 * post with the term in several fields is there several times.
	 *
	 * @return iterable<array<int, int>> Each list starts at key 1.
	 */
	public function occurrences( string $term ): iterable;

	/**
	 * What a code means. The same code always means the same, and there are far fewer codes than occurrences.
	 */
	public function occurrence( int $code ): IndexedOccurrence;
}
