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
		$fields = array();
		$hash   = hash_init( 'xxh128' );
		hash_update( $hash, $document->type . "\0" . $document->status . "\0" . ( $document->is_members_only ? '1' : '0' ) );

		foreach ( $document->fields as $name => $value ) {
			$terms = $tokenizer->count( $value );

			if ( $terms->length <= 0 ) {
				continue;
			}

			$fields[ $name ] = $terms;
			hash_update( $hash, "\x01" . $name . "\0" . $terms->length );

			foreach ( $terms->counts as $term => $count ) {
				hash_update( $hash, "\x02" . $term . "\0" . $count );
			}
		}

		return new self( $document->post_id, $document->type, $document->status, $document->modified, $fields, $document->is_members_only, hash_final( $hash, true ) );
	}

	/**
	 * About how much work it is to index.
	 */
	public function size(): int {
		return array_sum( array_map( fn ( TermCounts $terms ) => count( $terms->counts ), $this->fields ) );
	}
}
