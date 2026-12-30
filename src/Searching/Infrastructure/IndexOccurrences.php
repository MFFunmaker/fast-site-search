<?php

namespace FastSiteSearch\Searching\Infrastructure;

use FastSiteSearch\Indexing\Application\Contracts\IndexReader;
use FastSiteSearch\Searching\Domain\Occurrence;
use FastSiteSearch\Searching\Domain\OccurrenceBlock;
use FastSiteSearch\Searching\Domain\Occurrences;

/**
 * The occurrences, as the index has them.
 */
final readonly class IndexOccurrences implements Occurrences {

	public function __construct(
		private IndexReader $index,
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
		$fields = $this->index->fields();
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
		$occurrence = $this->index->occurrence( $code );
		$kind       = $this->index->kinds()[ $occurrence->kind ] ?? null;
		$field      = $this->index->fields()[ $occurrence->field ] ?? null;

		if ( ! $kind || ! $field ) {
			return new Occurrence( '', '', '', 0, 1, 1 );
		}

		return new Occurrence( $kind->type, $kind->status, $field->name, $occurrence->frequency, $occurrence->length, $field->average_length );
	}
}
