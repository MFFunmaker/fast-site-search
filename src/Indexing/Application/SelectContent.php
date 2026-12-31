<?php

namespace IkesFastSiteSearch\Indexing\Application;

use IkesFastSiteSearch\Indexing\Domain\Selection;
use IkesFastSiteSearch\Indexing\Domain\Selections;

/**
 * Chooses what of a site is found.
 */
final readonly class SelectContent {

	public function __construct(
		private Selections $selections,
	) {}

	/**
	 * @return bool Whether that is another choice than before. Then the index has to be made again.
	 */
	public function __invoke( Selection $selection ): bool {
		if ( $selection->equals( $this->selections->current() ) ) {
			return false;
		}

		$this->selections->save( $selection );

		return true;
	}
}
