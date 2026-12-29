<?php

namespace FastSiteSearch\Indexing\Application\Contracts;

/**
 * All that other contexts may know about the index. Its tables are not part of it, and may change.
 */
interface IndexReader {

	/**
	 * Whether the first build is complete. Before that the index misses posts.
	 */
	public function is_ready(): bool;

	/**
	 * @return list<string> The post types it has. Of these it has only what every visitor may read.
	 */
	public function post_types(): array;

	/**
	 * About how many posts it has.
	 */
	public function posts(): int;

	/**
	 * @return list<IndexedField> Those with text in some post.
	 */
	public function fields(): array;

	/**
	 * @param list<string> $stems
	 *
	 * @return list<IndexedTerm> All forms of these words.
	 */
	public function terms_with_stems( array $stems ): array;

	/**
	 * @return list<IndexedTerm> The most used terms that start so.
	 */
	public function terms_starting_with( string $beginning, int $limit ): array;

	/**
	 * @param int $edits How many letters may be added, removed, replaced or swapped.
	 *
	 * @return list<IndexedTerm> The terms most like it, with all that are so near unless that is more than the limit. Some
	 *     may be further away.
	 */
	public function terms_resembling( string $term, int $edits, int $limit ): array;

	/**
	 * Whether some post has a term of every group.
	 *
	 * @param non-empty-list<non-empty-list<int>> $term_groups Term ids. It is quickest with the rarest group first.
	 * @param list<int>                           $field_ids   Only terms in these fields count.
	 * @param list<string>                        $post_types  Only posts of these types; any type when empty.
	 */
	public function has_post_with( array $term_groups, array $field_ids, array $post_types ): bool;

	/**
	 * Every occurrence in the index, to rank posts by. Ranking has to happen inside WP_Query's own query, so this is not
	 * the rows but what to write after FROM.
	 *
	 * It has the columns term_id, post_id, field_id, frequency (how often the term is in the field) and length (how many
	 * terms the field has). A term has one row for each field of each post, and is quick to look up by term_id.
	 */
	public function postings(): string;
}
