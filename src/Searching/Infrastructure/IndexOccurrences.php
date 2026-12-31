<?php

namespace FastSiteSearch\Searching\Infrastructure;

use FastSiteSearch\Indexing\Application\Contracts\IndexedField;
use FastSiteSearch\Indexing\Application\Contracts\IndexedKind;
use FastSiteSearch\Indexing\Application\Contracts\IndexReader;
use FastSiteSearch\Searching\Domain\Occurrence;
use FastSiteSearch\Searching\Domain\OccurrenceBlock;
use FastSiteSearch\Searching\Domain\Occurrences;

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

	public function load( array $terms, ?array $only = null ): void {
		$this->index->load( $terms, $only );
	}

	public function of( string $term, ?array $only = null ): iterable {
		return $this->index->occurrences( $term, $only );
	}

	public function release( array $terms = array() ): void {
		$this->index->release( $terms );
	}

	public function load_summaries( array $terms ): void {
		$this->index->load_summaries( $terms );
	}

	public function load_range( array $terms, int $min_post, int $max_post ): void {
		$this->index->load_range( $terms, $min_post, $max_post );
	}

	public function blocks( string $term ): array {
		$fields = $this->fields ??= $this->index->fields();
		$blocks = array();

		foreach ( $this->index->block_summaries( $term ) as $summary ) {
			$stats = array();

			foreach ( $summary->field_max as $field_id => [ $max_freq, $max_density ] ) {
				$field = $fields[ $field_id ] ?? null;

				if ( $field ) {
					$stats[ $field->name ] = array( $max_freq, $max_density, $field->average_length );
				}
			}

			$blocks[] = new OccurrenceBlock( $summary->first_post, $summary->last_post, $stats );
		}

		return $blocks;
	}

	public function of_range( string $term, int $min_post, int $max_post ): iterable {
		return $this->index->occurrences_in_range( $term, $min_post, $max_post );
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
