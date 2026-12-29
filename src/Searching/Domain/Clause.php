<?php

namespace FastSiteSearch\Searching\Domain;

/**
 * One typed word, as the terms that may stand for it. A post meets the clause with any of them.
 */
final class Clause {

	/** @var array<int, KnownTerm> By term id. */
	private array $terms = array();

	/** @var array<int, Closeness> By term id. */
	private array $closeness = array();

	/**
	 * Adds a term, unless the clause has it already as a nearer one.
	 */
	public function add( KnownTerm $term, Closeness $closeness ): void {
		if ( ! isset( $this->closeness[ $term->id ] ) || $closeness->weight() > $this->closeness[ $term->id ]->weight() ) {
			$this->terms[ $term->id ]     = $term;
			$this->closeness[ $term->id ] = $closeness;
		}
	}

	public function is_empty(): bool {
		return ! $this->terms;
	}

	/**
	 * @return list<int>
	 */
	public function term_ids(): array {
		return array_keys( $this->terms );
	}

	/**
	 * @return array<string, non-empty-list<int>> Term ids by the weight their occurrences have.
	 */
	public function term_ids_by_weight(): array {
		$ids = array();

		foreach ( $this->closeness as $id => $closeness ) {
			$ids[ (string) $closeness->weight() ][] = $id;
		}

		return $ids;
	}

	/**
	 * In at most how many posts one of the terms is.
	 */
	public function posts(): int {
		return array_sum( array_map( fn ( KnownTerm $term ) => $term->posts, $this->terms ) );
	}
}
