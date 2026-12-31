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
	 * @return list<int> The posts that only members may read. Of these it has only what everybody sees, such as the title.
	 */
	public function members_only(): array;

	/**
	 * Whether this post is one of them.
	 */
	public function is_members_only( int $post_id ): bool;

	/**
	 * @return array<int, IndexedField> By the number that occurrences have.
	 */
	public function fields(): array;

	/**
	 * @return array<int, IndexedKind> By the number that occurrences have.
	 */
	public function kinds(): array;

	/**
	 * Prefetches stems and prefix beginnings together in a single storage round-trip when both are needed.
	 *
	 * @param list<string> $stems
	 * @param list<string> $beginnings
	 */
	public function prefetch_terms( array $stems, array $beginnings, int $limit ): void;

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
	 * @param list<string>           $terms
	 * @param array<int, mixed>|null $only  When given, only occurrences for these post IDs (as keys) are needed.
	 */
	public function load( array $terms, ?array $only = null ): void;

	/**
	 * In which posts a term is. This is all that a ranking needs, and there can be hundreds of thousands, so it is lists
	 * of plain numbers: a post ID, the code of an occurrence in it, the next post ID and so on. The post IDs go up, and a
	 * post with the term in several fields is there several times.
	 *
	 * @param array<int, mixed>|null $only When given, the reader may omit occurrences outside these post IDs (as keys).
	 *
	 * @return iterable<array<int, int>> Each list starts at key 1.
	 */
	public function occurrences( string $term, ?array $only = null ): iterable;

	/**
	 * Lets the reader drop cached occurrences for terms that a one-shot search will not read again.
	 *
	 * @param list<string> $terms Empty to drop all.
	 */
	public function release( array $terms = array() ): void;

	/**
	 * Prefetches lightweight block summaries for the given terms without reading large compressed posting bodies from
	 * storage (small terms may still be fetched in full in one round-trip).
	 *
	 * @param list<string> $terms
	 */
	public function load_summaries( array $terms ): void;

	/**
	 * Batch-fetches any posting bodies overlapping [min_post, max_post] that were deferred by load_summaries().
	 *
	 * @param list<string> $terms
	 */
	public function load_range( array $terms, int $min_post, int $max_post ): void;

	/**
	 * Uncompressed block summaries for a term, allowing upper-bound block pruning before decompression.
	 *
	 * @return list<BlockSummary> Empty when the term has no blocks or summaries are unavailable.
	 */
	public function block_summaries( string $term ): array;

	/**
	 * Zero-copy SoA runs of a term from blocks that overlap [min_post, max_post]. Each yielded tuple is
	 * [first_post, count, values] where values[1..count] are post-ID deltas (cumulative from first_post) and
	 * values[(count+1)..(2*count)] are occurrence codes.
	 *
	 * @return iterable<array{int, int, array<int, int>}>
	 */
	public function occurrences_in_range( string $term, int $min_post, int $max_post ): iterable;

	/**
	 * What a code means. The same code always means the same, and there are far fewer codes than occurrences.
	 */
	public function occurrence( int $code ): IndexedOccurrence;
}
