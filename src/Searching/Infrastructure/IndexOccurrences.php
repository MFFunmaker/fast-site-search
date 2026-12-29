<?php

namespace FastSiteSearch\Searching\Infrastructure;

use FastSiteSearch\Indexing\Application\Contracts\IndexReader;
use FastSiteSearch\Searching\Domain\Occurrence;
use FastSiteSearch\Searching\Domain\Occurrences;

/**
 * The occurrences, as the index has them.
 */
final readonly class IndexOccurrences implements Occurrences {

	public function __construct(
		private IndexReader $index,
	) {}

	public function load( array $terms ): void {
		$this->index->load( $terms );
	}

	public function of( string $term ): iterable {
		return $this->index->occurrences( $term );
	}

	public function meaning( int $code ): Occurrence {
		$occurrence = $this->index->occurrence( $code );
		$kind       = $this->index->kinds()[ $occurrence->kind ];
		$field      = $this->index->fields()[ $occurrence->field ];

		return new Occurrence( $kind->type, $kind->status, $field->name, $occurrence->frequency, $occurrence->length, $field->average_length );
	}
}
