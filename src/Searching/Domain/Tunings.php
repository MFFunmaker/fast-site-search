<?php

namespace IkesFastSiteSearch\Searching\Domain;

/**
 * Keeps how the owner has set the site's search.
 */
interface Tunings {

	public function current(): Tuning;

	public function save( Tuning $tuning ): void;
}
