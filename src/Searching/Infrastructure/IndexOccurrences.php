<?php

namespace IkesFastSiteSearch\Searching\Infrastructure;

use IkesFastSiteSearch\Indexing\Application\Contracts\IndexedField;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexedKind;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexReader;
use IkesFastSiteSearch\Searching\Domain\Occurrence;
use IkesFastSiteSearch\Searching\Domain\Occurrences;

/**
 * The occurrences, as the index has them.
 */
final class IndexOccurrences implements Occurrences {

	/** @var array<int, IndexedKind>|null */
	private ?array $kinds = null;

	/** @var array<int, IndexedField>|null */
	private ?array $fields = null;

	/** @var array<int, Occurrence> */
	private array $meanings = array();

	public function __construct(
		private readonly IndexReader $index,
	) {}

	public function parts( array $terms, int $most ): array {
		return $this->index->parts( $terms, $most );
	}

	public function load( array $terms, ?array $only = null, int $first = 0, int $last = PHP_INT_MAX ): void {
		$this->index->load( $terms, $only, $first, $last );
	}

	public function of( array $terms, ?array $only = null, int $first = 0, int $last = PHP_INT_MAX ): iterable {
		return $this->index->occurrences( $terms, $only, $first, $last );
	}

	public function release(): void {
		$this->index->release();
	}

	public function meaning( int $code ): Occurrence {
		if ( isset( $this->meanings[ $code ] ) ) {
			return $this->meanings[ $code ];
		}

		$this->kinds  ??= $this->index->kinds();
		$this->fields ??= $this->index->fields();
		$occurrence     = $this->index->occurrence( $code );
		$kind           = $this->kinds[ $occurrence->kind ] ?? null;
		$field          = $this->fields[ $occurrence->field ] ?? null;

		if ( ! $kind || ! $field ) {
			$meaning = new Occurrence( '', '', '', 0, 1, 1 );
		} else {
			$meaning = new Occurrence( $kind->type, $kind->status, $field->name, $occurrence->frequency, $occurrence->length, $field->average_length );
		}

		$this->meanings[ $code ] = $meaning;

		return $meaning;
	}
}
