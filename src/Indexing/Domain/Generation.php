<?php

namespace FastSiteSearch\Indexing\Domain;

/**
 * One index of the site, with tables of its own. A new one is made beside the old one, which answers searches until then.
 */
final readonly class Generation {

	public function __construct(
		public int $number,
		public Blueprint $blueprint,
		public Stage $stage = Stage::READING,
	) {}

	public function at( Stage $stage ): self {
		return new self( $this->number, $this->blueprint, $stage );
	}
}
