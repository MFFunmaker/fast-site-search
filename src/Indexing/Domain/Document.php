<?php

namespace FastSiteSearch\Indexing\Domain;

/**
 * A post as the index reads it.
 */
final readonly class Document {

	/**
	 * @param string                $modified When the post was last changed, as WordPress has it.
	 * @param array<string, string> $fields   Plain text by field name (Field).
	 */
	public function __construct(
		public int $post_id,
		public string $type,
		public string $status,
		public string $modified,
		public array $fields,
	) {}
}
