<?php

namespace IkesFastSiteSearch\Indexing\Domain;

use IkesFastSiteSearch\Language\Domain\TermCounts;
use IkesFastSiteSearch\Language\Domain\Tokenizer;

/**
 * What the index keeps of a document: how often each term is in each field.
 */
final readonly class Entry {

	/**
	 * @param array<string, TermCounts> $fields      By name, those with any text.
	 * @param string                    $fingerprint The same as before when nothing in the entry has changed.
	 */
	private function __construct(
		public int $post_id,
		public string $type,
		public string $status,
		public string $modified,
		public array $fields,
		public bool $is_members_only,
		public string $fingerprint,
	) {}

	public static function of( Document $document, Tokenizer $tokenizer ): self {
		$fields = array_filter( array_map( $tokenizer->count( ... ), $document->fields ), fn ( TermCounts $terms ) => $terms->length > 0 );
		$prints = array_map( fn ( TermCounts $terms ) => array( $terms->length, $terms->counts ), $fields );

		return new self( $document->post_id, $document->type, $document->status, $document->modified, $fields, $document->is_members_only, hash( 'xxh128', serialize( array( $document->type, $document->status, $document->is_members_only, $prints ) ), true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Only to make the fingerprint. It is never unserialized.
	}

	/**
	 * About how much work it is to index.
	 */
	public function size(): int {
		return array_sum( array_map( fn ( TermCounts $terms ) => count( $terms->counts ), $this->fields ) );
	}
}
