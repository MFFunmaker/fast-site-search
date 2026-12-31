<?php

namespace IkesFastSiteSearch\Indexing\Application;

use IkesFastSiteSearch\Indexing\Domain\IndexStates;
use IkesFastSiteSearch\Indexing\Domain\Storage;

/**
 * Finds work that nothing else would start: what failed earlier, what changed without anybody noticing, and what is left
 * of old indexes. KeepIndex does the work.
 */
final readonly class CheckIndex {

	public function __construct(
		private IndexStates $states,
		private Storage $storage,
	) {}

	/**
	 * @param bool $is_thorough Whether to compare every post with the index, which takes longer.
	 */
	public function __invoke( bool $is_thorough ): void {
		$state = $this->states->latest();

		$this->storage->clean_up( $state->kept() );

		// KeepIndex makes those again that are gone.
		foreach ( array_filter( $state->kept(), $this->storage->has( ... ) ) as $generation ) {
			$changes = $this->storage->changes( $generation );
			$changes->retry();

			if ( $is_thorough && $generation === $state->searchable() ) {
				$changes->add_unnoticed();
			}
		}
	}
}
