<?php

namespace FastSiteSearch\Searching\Domain;

/**
 * One way to understand a typed word: the terms that may stand for it, and how near each one is.
 */
final class Reading {

	/** @var array<int|string, KnownTerm> By text. */
	private array $terms = array();

	/** @var array<int|string, Closeness> By text. */
	private array $closeness = array();

	/**
	 * Adds a term, unless it is there already as a nearer one.
	 */
	public function add( KnownTerm $term, Closeness $closeness ): void {
		if ( ! isset( $this->terms[ $term->text ] ) || $closeness->weight() > $this->closeness[ $term->text ]->weight() ) {
			$this->terms[ $term->text ]     = $term;
			$this->closeness[ $term->text ] = $closeness;
		}
	}

	public function is_empty(): bool {
		return ! $this->terms;
	}

	/**
	 * @return array<int|string, KnownTerm> By text.
	 */
	public function terms(): array {
		return $this->terms;
	}

	/**
	 * @return array<int|string, KnownTerm> Those that surely mean the word, by text.
	 */
	public function certain_terms(): array {
		return array_filter( $this->terms, fn ( KnownTerm $term ) => $this->closeness[ $term->text ]->is_certain() );
	}

	/**
	 * @return array<int|string, float> The weight of each term.
	 */
	public function weights(): array {
		return array_map( fn ( Closeness $closeness ) => $closeness->weight(), $this->closeness );
	}
}
