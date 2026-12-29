<?php

namespace FastSiteSearch\Indexing\Domain;

/**
 * What an index has to be like. One that was made to another blueprint has to be made again.
 */
final readonly class Blueprint {

	/**
	 * @param string $layout   How it is stored.
	 * @param string $locale   The language that its text was read in.
	 * @param string $analysis The exact rules by which text became terms.
	 */
	public function __construct(
		public string $layout,
		public string $locale,
		public string $analysis,
		public Corpus $corpus,
	) {}

	public function equals( self $other ): bool {
		return $this->reads_like( $other ) && $this->corpus == $other->corpus; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Compares the values of the two objects.
	}

	/**
	 * Whether an index like this can answer searches made for the other.
	 */
	public function reads_like( self $other ): bool {
		return $this->layout === $other->layout && $this->analysis === $other->analysis;
	}
}
