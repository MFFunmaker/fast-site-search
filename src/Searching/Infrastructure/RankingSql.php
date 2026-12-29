<?php

namespace FastSiteSearch\Searching\Infrastructure;

use FastSiteSearch\Core\Infrastructure\Database;
use FastSiteSearch\Indexing\Application\Contracts\IndexReader;
use FastSiteSearch\Searching\Domain\Clause;
use FastSiteSearch\Searching\Domain\Engine;
use FastSiteSearch\Searching\Domain\Plan;

/**
 * Writes a plan as a query that gives each matching post's score, by BM25F: Robertson, Zaragoza and Taylor, Simple BM25
 * extension to multiple weighted fields, CIKM 2004.
 *
 * A word's occurrences in all fields are first added up, each times its field's weight and corrected for the field's
 * length. Only then do more of them count for less and less, so a word in both title and content is not counted twice at
 * full value.
 */
final readonly class RankingSql {

	/** How soon more occurrences of a word stop mattering. The usual value. */
	private const float SATURATION = 1.2;

	/** How much a long field is held against its post, from 0 to 1. The usual value. */
	private const float LENGTH_CORRECTION = 0.75;

	public function __construct(
		private IndexReader $index,
	) {}

	/**
	 * One pass over the rows of all words. Each clause has a sum of its own, so saturation works per word, and a bit of
	 * its own, so the bits of a post's rows tell which clauses it meets.
	 *
	 * @return string|null A query for post_id and score; null when nothing can match.
	 */
	public function for( Plan $plan, Engine $engine ): ?string {
		$values = $this->field_values( $engine );

		if ( ! $plan->clauses || ! $values ) {
			return null;
		}

		$value  = 'frequency * ( CASE field_id ' . implode( ' ', $values ) . ' END )';
		$scores = array();
		$bits   = array();

		foreach ( array( ...$plan->clauses, ...$plan->extras ) as $i => $clause ) {
			$scores[] = $this->score( $clause, $plan->rarity( $clause ), $value );

			foreach ( $clause->term_ids() as $term_id ) {
				$bits[ $term_id ] = ( $bits[ $term_id ] ?? 0 ) | ( 1 << $i );
			}
		}

		return sprintf(
			"SELECT post_id, %s AS score FROM {$this->index->postings()} WHERE term_id IN (%s) AND field_id IN (%s) GROUP BY post_id%s ORDER BY NULL",
			implode( ' + ', $scores ),
			Database::ids( array_keys( $bits ) ),
			Database::ids( array_keys( $values ) ),
			$this->requirement( $plan, $bits ),
		);
	}

	/**
	 * BM25's rarity * sum / ( saturation + sum ), written so that the database adds up the sum only once.
	 */
	private function score( Clause $clause, float $rarity, string $value ): string {
		$cases = '';

		foreach ( $clause->term_ids_by_weight() as $closeness => $term_ids ) {
			$cases .= sprintf( ' WHEN term_id IN (%s) THEN %F * %s', Database::ids( $term_ids ), $closeness, $value );
		}

		return sprintf( "%F - %F / ( %F + SUM( CASE$cases ELSE 0 END ) )", $rarity, $rarity * self::SATURATION, self::SATURATION );
	}

	/**
	 * @param array<int, int> $bits By term id, the bits of the clauses that it meets.
	 */
	private function requirement( Plan $plan, array $bits ): string {
		$needed = ( 1 << count( $plan->clauses ) ) - 1;

		if ( count( $plan->clauses ) + count( $plan->extras ) === 1 || ( ! $plan->needs_all && ! $plan->extras ) ) {
			return '';
		}

		$cases = '';

		foreach ( array_unique( $bits ) as $value ) {
			$cases .= sprintf( ' WHEN term_id IN (%s) THEN %d', Database::ids( array_keys( $bits, $value, true ) ), $value );
		}

		return " HAVING BIT_OR( CASE$cases END ) & $needed " . ( $plan->needs_all ? "= $needed" : '<> 0' );
	}

	/**
	 * What one occurrence in a field is worth, for the fields that are searched.
	 *
	 * @return array<int, string> Parts of CASE, by field id.
	 */
	private function field_values( Engine $engine ): array {
		$values = array();

		foreach ( $this->index->fields() as $field ) {
			$weight = $engine->weight( $field->name );

			if ( $weight > 0 ) {
				$values[ $field->id ] = sprintf(
					'WHEN %d THEN %F / ( %F + %.9F * length )',
					$field->id,
					$weight,
					1 - self::LENGTH_CORRECTION,
					self::LENGTH_CORRECTION / $field->average_length,
				);
			}
		}

		return $values;
	}
}
