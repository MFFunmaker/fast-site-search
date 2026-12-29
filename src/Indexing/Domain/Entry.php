<?php

namespace FastSiteSearch\Indexing\Domain;

use FastSiteSearch\Language\Domain\Tokenizer;

/**
 * What the index keeps of a document: how often each term is in each field.
 */
final readonly class Entry {

	/**
	 * @param array<string, non-empty-array<int|string, int>> $counts Occurrences by field, then by term. PHP turns a
	 *     term such as "1911" into an integer key.
	 */
	private function __construct(
		public int $post_id,
		public string $post_type,
		public array $counts,
	) {}

	public static function of( Document $document, Tokenizer $tokenizer ): self {
		$counts = array_map( fn ( string $text ) => array_count_values( $tokenizer->terms( $text ) ), $document->fields );

		return new self( $document->post_id, $document->post_type, array_filter( $counts ) );
	}
}
