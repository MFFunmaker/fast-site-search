<?php

namespace FastSiteSearch\Searching\Infrastructure;

use FastSiteSearch\Indexing\Application\Contracts\IndexedTerm;
use FastSiteSearch\Indexing\Application\Contracts\IndexReader;
use FastSiteSearch\Searching\Domain\Clause;
use FastSiteSearch\Searching\Domain\Dictionary;
use FastSiteSearch\Searching\Domain\Engine;
use FastSiteSearch\Searching\Domain\KnownTerm;

/**
 * The dictionary, as the index has it.
 */
final readonly class IndexDictionary implements Dictionary {

	private const int MOST_BEGINNINGS = 50;

	/** The word that was meant is nearly always among the first few of these. */
	private const int MOST_RESEMBLING = 50;

	public function __construct(
		private IndexReader $index,
	) {}

	public function posts(): int {
		return $this->index->posts();
	}

	public function with_stems( array $stems ): array {
		return $this->known( $this->index->terms_with_stems( $stems ) );
	}

	public function starting_with( string $beginning ): array {
		return $this->known( $this->index->terms_starting_with( $beginning, self::MOST_BEGINNINGS ) );
	}

	public function resembling( string $term, int $edits ): array {
		return $this->known( $this->index->terms_resembling( $term, $edits, self::MOST_RESEMBLING ) );
	}

	public function has_post_with( array $clauses, Engine $engine, array $post_types ): bool {
		usort( $clauses, fn ( Clause $a, Clause $b ) => $a->posts() <=> $b->posts() );

		$fields = array_filter( $this->index->fields(), fn ( $field ) => $engine->weight( $field->name ) > 0 );

		return $this->index->has_post_with(
			array_map( fn ( Clause $clause ) => $clause->term_ids(), $clauses ),
			array_values( array_map( fn ( $field ) => $field->id, $fields ) ),
			$post_types,
		);
	}

	/**
	 * @param list<IndexedTerm> $terms
	 *
	 * @return list<KnownTerm>
	 */
	private function known( array $terms ): array {
		return array_map( fn ( IndexedTerm $term ) => new KnownTerm( $term->id, $term->text, $term->stem, $term->posts ), $terms );
	}
}
