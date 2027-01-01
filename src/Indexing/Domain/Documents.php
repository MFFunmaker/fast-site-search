<?php

namespace IkesFastSiteSearch\Indexing\Domain;

/**
 * The posts that belong in the index.
 */
interface Documents {

	/**
	 * @param list<int> $post_ids
	 * @param bool      $only_open Whether to read only what everybody sees of a post for members, because nobody knows yet
	 *     whether these are.
	 *
	 * @return iterable<Document> Those that every visitor may read. A draft, a private or a deleted post is left out.
	 */
	public function read( array $post_ids, bool $only_open = false ): iterable;

	/**
	 * @return list<int> The posts with the next higher IDs.
	 */
	public function after( int $post_id, int $limit ): array;

	/**
	 * About how many there are. A few of them may turn out not to be for everyone.
	 */
	public function count(): int;

	/**
	 * @return array<int, string> The posts whose blocks and shortcodes are not printed, because one of them ended PHP: why, by
	 *     post ID. They are read as they are stored until they change.
	 */
	public function unprinted(): array;
}
