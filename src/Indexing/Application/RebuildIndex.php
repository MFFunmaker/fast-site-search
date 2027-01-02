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

	/**
	 * @param bool     $only_if_none Whether one that is being made already is enough.
	 * @param int|null $instead_of   The number of the index that should be replaced. When another one is in use now, that is done.
	 */
	public function __invoke( Blueprint $wanted, bool $only_if_none = false, ?int $instead_of = null ): void {
		$state = $this->states->latest();

		if ( ( $only_if_none && $state->next() ) || ( $instead_of !== null && $state->live()?->number !== $instead_of ) ) {
			return;
		}

		$this->storage->create( $state->start_build( $wanted, $this->storage->highest() ) );
		$this->states->save( $state );
		$this->storage->clean_up( $state->kept() );
	}
}
