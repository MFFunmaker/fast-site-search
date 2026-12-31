<?php

namespace IkesFastSiteSearch\Indexing\Application\Contracts;

/**
 * A part of posts that is indexed on its own.
 */
final readonly class IndexedField {

	/**
	 * @param string $name           title, content, excerpt, author, meta:<key> or taxonomy:<name>, or one that a plugin added.
	 * @param float  $average_length In words, over the posts that have it.
	 */
	public function __construct(
		public string $name,
		public float $average_length,
	) {}
}
