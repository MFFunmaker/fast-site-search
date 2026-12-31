<?php

namespace IkesFastSiteSearch\Indexing\Application\Contracts;

/**
 * How a term occurs in one field of one post.
 */
final readonly class IndexedOccurrence {

	/**
	 * @param int   $kind      Which of IndexReader::kinds() the post is.
	 * @param int   $field     Which of IndexReader::fields() the term is in.
	 * @param int   $frequency How often it is there.
	 * @param float $length    How many words the field has, within a few percent.
	 */
	public function __construct(
		public int $kind,
		public int $field,
		public int $frequency,
		public float $length,
	) {}
}
