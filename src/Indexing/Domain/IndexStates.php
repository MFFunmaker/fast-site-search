<?php

namespace IkesFastSiteSearch\Indexing\Domain;

/**
 * Where a site's index state is kept.
 */
interface IndexStates {

	/**
	 * As this request knows it. Quick, but another request may have changed it since.
	 */
	public function current(): IndexState;

	/**
	 * As it is at this moment.
	 */
	public function latest(): IndexState;

	public function save( IndexState $state ): void;
}
