<?php

namespace IkesFastSiteSearch\Indexing\Domain;

use InvalidArgumentException;

/**
 * One index of the site, with tables of its own. A new one is made beside the old one, which answers searches until then.
 */
final readonly class Generation {

	public function __construct(
		public int $number,
		public Blueprint $blueprint,
		public Stage $stage = Stage::READING,
	) {
		if ( $number < 1 ) {
			throw new InvalidArgumentException( 'A generation number has to be 1 or more.' );
		}
	}

	public function at( Stage $stage ): self {
		return new self( $this->number, $this->blueprint, $stage );
	}
}
