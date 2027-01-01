<?php

namespace IkesFastSiteSearch\Searching\Infrastructure;

use IkesFastSiteSearch\Indexing\Application\Contracts\IndexedField;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexedKind;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexReader;
use IkesFastSiteSearch\Searching\Domain\Eligibility;
use IkesFastSiteSearch\Searching\Domain\Engine;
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

	/** @var array<int, array{Engine, Eligibility, array<int, bool>, array<int, float>, array<int, float>, array<int, float>}> By engine: a search has one more for plain words. */
	private array $compiled = array();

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

	public function count_posts( array $terms ): int {
		$posts = array();

		foreach ( $this->index->occurrences( $terms ) as [ $post_id, $steps ] ) {
			foreach ( $steps as $step ) {
				$post_id          += $step;
				$posts[ $post_id ] = true;
			}
		}

		return count( $posts );
	}

	public function evaluate_codes( array $codes, Engine $engine, Eligibility $eligibility ): array {
		if ( ! $codes ) {
			return array();
		}

		$compiled = $this->compiled[ spl_object_id( $engine ) ] ?? null;

		if ( $compiled === null || $compiled[0] !== $engine || $compiled[1] !== $eligibility ) {
			$this->kinds  ??= $this->index->kinds();
			$this->fields ??= $this->index->fields();
			$allowed_kinds = array();

			foreach ( $this->kinds as $id => $kind ) {
				if ( $eligibility->allows( $kind->type, $kind->status ) ) {
					$allowed_kinds[ $id ] = true;
				}
			}

			$field_weight = array();
			$field_base   = array();
			$field_slope  = array();

			foreach ( $this->fields as $id => $field ) {
				$weight = $engine->weight( $field->name );

				if ( $weight > 0.0 ) {
					$b                   = $engine->length_correction( $field->name );
					$field_weight[ $id ] = $weight;
					$field_base[ $id ]   = 1.0 - $b;
					$field_slope[ $id ]  = $b / max( 1.0, $field->average_length );
				}
			}

			$compiled = array( $engine, $eligibility, $allowed_kinds, $field_weight, $field_base, $field_slope );

			$this->compiled[ spl_object_id( $engine ) ] = $compiled;
		}

		return $this->index->score_codes( $codes, $compiled[2], $compiled[3], $compiled[4], $compiled[5] );
	}

	public function release(): void {
		$this->compiled = array();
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
