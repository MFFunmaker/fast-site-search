<?php

namespace IkesFastSiteSearch\Searching\Domain;

/**
 * One way to understand a typed word: the terms that may stand for it, and how near each one is.
 */
final readonly class Reading {

	/**
	 * @param array<int|string, KnownTerm> $terms     By text.
	 * @param array<int|string, Closeness> $closeness By text.
	 */
	private function __construct(
		private array $terms = array(),
		private array $closeness = array(),
	) {}

	public static function empty(): self {
		return new self();
	}

	/**
	 * Returns a reading with this term included, unless it is there already as a nearer one.
	 */
	public function with( KnownTerm $term, Closeness $closeness ): self {
		if ( isset( $this->terms[ $term->text ] ) && $closeness->weight() <= $this->closeness[ $term->text ]->weight() ) {
			return $this;
		}

		$terms                 = $this->terms;
		$levels                = $this->closeness;
		$terms[ $term->text ]  = $term;
		$levels[ $term->text ] = $closeness;

		return new self( $terms, $levels );
	}

	/**
	 * Returns a reading with all given terms included at this closeness, keeping any nearer closeness already present.
	 *
	 * @param iterable<KnownTerm> $terms
	 */
	public function with_all( iterable $terms, Closeness $closeness ): self {
		$all     = $this->terms;
		$levels  = $this->closeness;
		$changed = false;

		foreach ( $terms as $term ) {
			if ( ! isset( $all[ $term->text ] ) || $closeness->weight() > $levels[ $term->text ]->weight() ) {
				$all[ $term->text ]    = $term;
				$levels[ $term->text ] = $closeness;
				$changed               = true;
			}
		}

		return $changed ? new self( $all, $levels ) : $this;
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
	 * @return array<int|string, KnownTerm> Those that are spelled alike, by text.
	 */
	public function corrections(): array {
		return array_filter( $this->terms, fn ( KnownTerm $term ) => $this->closeness[ $term->text ] === Closeness::MISSPELLED );
	}

	/**
	 * @return array<int|string, float> The weight of each term.
	 */
	public function weights(): array {
		return array_map( fn ( Closeness $closeness ) => $closeness->weight(), $this->closeness );
	}
}
