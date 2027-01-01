<?php

namespace IkesFastSiteSearch\Indexing\Application;

use IkesFastSiteSearch\Indexing\Domain\Blueprint;
use IkesFastSiteSearch\Indexing\Domain\IndexStates;
use IkesFastSiteSearch\Indexing\Domain\Storage;

/**
 * Starts a new index although the present one may be fine. KeepIndex makes it.
 */
final readonly class RebuildIndex {

	public function __construct(
		private IndexStates $states,
		private Storage $storage,
	) {}

	public function __invoke( Blueprint $wanted ): void {
		$state = $this->states->latest();

		$this->storage->create( $state->start_build( $wanted ) );
		$this->states->save( $state );
		$this->storage->clean_up( $state->kept() );
	}
}
