<?php

namespace IkesFastSiteSearch\Searching\Infrastructure;

use IkesFastSiteSearch\Indexing\Application\Contracts\IndexedTerm;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexReader;
use IkesFastSiteSearch\Searching\Domain\Dictionary;
use IkesFastSiteSearch\Searching\Domain\KnownTerm;

/**
 * The dictionary, as the index has it.
 */
final readonly class IndexDictionary implements Dictionary {

	/** For two letters, the most used of these find at least 93% of the posts, and for three nearly all. */
	private const int MOST_BEGINNINGS = 200;

	public function __construct(
		private IndexReader $index,
	) {}

	public function posts(): int {
		return $this->index->posts();
	}

	public function prefetch( array $stems, array $beginnings ): void {
		$this->index->prefetch_terms( $stems, $beginnings, self::MOST_BEGINNINGS );
	}

	public function with_stems( array $stems ): array {
		return self::known( $this->index->terms_with_stems( $stems ) );
	}

	public function starting_with( string $beginning ): array {
		return self::known( $this->index->terms_starting_with( $beginning, self::MOST_BEGINNINGS ) );
	}

	public function near( string $term, int $edits ): array {
		return self::known( $this->index->terms_near( $term, $edits ) );
	}

	/**
	 * @param list<IndexedTerm> $terms
	 *
	 * @return list<KnownTerm>
	 */
	private static function known( array $terms ): array {
		return array_map( fn ( IndexedTerm $term ) => new KnownTerm( $term->text, $term->stem, $term->posts ), $terms );
	}
}
