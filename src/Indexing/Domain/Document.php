<?php

namespace FastSiteSearch\Indexing\Domain;

/**
 * A post as the index reads it.
 */
final readonly class Document {

	/**
	 * @param array<string, string> $fields Plain text by field name (Field).
	 */
	public function __construct(
		public int $post_id,
		public string $post_type,
		public array $fields,
	) {}
}
