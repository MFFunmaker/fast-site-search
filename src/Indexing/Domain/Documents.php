<?php

namespace FastSiteSearch\Indexing\Domain;

/**
 * The site's searchable posts.
 */
interface Documents {

	/**
	 * @param list<int> $post_ids
	 *
	 * @return list<Document> Those that visitors may find. A draft, a private or a deleted post is left out.
	 */
	public function read( array $post_ids ): array;
}
