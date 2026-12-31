<?php

namespace IkesFastSiteSearch\Searching\Domain;

/**
 * How a term occurs in one field of one post.
 */
final readonly class Occurrence {

	/**
	 * @param string $type           Of the post.
	 * @param string $status         Of the post.
	 * @param string $field          Such as title, content, meta:_sku or taxonomy:category.
	 * @param int    $frequency      How often the term is there.
	 * @param float  $length         How many words the field has in this post.
	 * @param float  $average_length How many it has in the others.
	 */
	public function __construct(
		public string $type,
		public string $status,
		public string $field,
		public int $frequency,
		public float $length,
		public float $average_length,
	) {}
}
