<?php

namespace IkesFastSiteSearch\Indexing\Application\Contracts;

/**
 * All that other contexts may know about the index. How it is stored is not part of it, and may change.
 */
interface IndexReader {

	/**
	 * What is another one after every change of the index. Whoever keeps what it has found keeps this with it.
	 */
	public function revision(): string;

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
	 * The posts that are in the index without a word, because another plugin keeps them out. Nobody finds them here, but WordPress
	 * would when it answers a search itself.
	 *
	 * @return string|null A SELECT of their IDs, for a condition in another statement, because there can be too many to write them
	 *     down. Null when there are none.
	 */
	public function kept_out(): ?string;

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
	 * Cuts the posts into parts. Whoever looks at one after the other never needs much memory, however large the site is.
	 *
	 * @param list<string> $terms
	 * @param int          $most  In each part, these terms are about so often at most.
	 *
	 * @return non-empty-list<array{int, int}> The lowest and the highest post ID of each part, in rising order. Nearly always
	 *     one part with all.
	 */
	public function parts( array $terms, int $most ): array;

	/**
	 * Gets what occurrences() will need of several terms at once, which is quicker than one by one.
	 *
	 * @param list<string>           $terms
	 * @param array<int, mixed>|null $only  The posts that matter, as keys, if not all do.
	 * @param int                    $first The lowest post ID that matters.
	 * @param int                    $last  The highest one.
	 */
	public function load( array $terms, ?array $only = null, int $first = 0, int $last = PHP_INT_MAX ): void;

	/**
	 * In which posts some terms are. This is all that a ranking needs, and there can be hundreds of thousands, so it is lists
	 * of plain numbers. A term has one list or more, and this goes through one of them:
	 *
	 *     [ $post_id, $steps, $numbers, $codes ] = $list;
	 *
	 *     foreach ( $steps as $i => $step ) {
	 *         $post_id += $step;
	 *         $code     = $codes[ $numbers[ $i ] ];
	 *     }
	 *
	 * The post IDs go up, and a post with the term in several fields is there several times.
	 *
	 * @param list<string>           $terms
	 * @param array<int, mixed>|null $only  The posts that matter, as keys, if not all do. The lists may have others as well.
	 * @param int                    $first The lowest post ID that matters.
	 * @param int                    $last  The highest one.
	 *
	 * @return iterable<int|string, array{int, array<int, int>, array<int, int>|null, array<int, int>}> By term, one term
	 *     after the other as they are given. A null numbers array means each step index maps directly to the same code index.
	 */
	public function occurrences( array $terms, ?array $only = null, int $first = 0, int $last = PHP_INT_MAX ): iterable;

	/**
	 * Lets the reader forget the occurrences that it has read.
	 */
	public function release(): void;

	/**
	 * What a code means. The same code always means the same, and there are far fewer codes than occurrences.
	 */
	public function occurrence( int $code ): IndexedOccurrence;

	/**
	 * Computes length-normalized weighted values for a batch of posting codes without allocating per-code objects:
	 * for each allowed kind and weighted field, weight * frequency / (base + slope * length).
	 *
	 * @param list<int>         $codes
	 * @param array<int, bool>  $allowed_kinds By kind ID.
	 * @param array<int, float> $field_weight  By field ID (only positive weights).
	 * @param array<int, float> $field_base    By field ID.
	 * @param array<int, float> $field_slope   By field ID.
	 *
	 * @return array<int, float>
	 */
	public function score_codes( array $codes, array $allowed_kinds, array $field_weight, array $field_base, array $field_slope ): array;
}
