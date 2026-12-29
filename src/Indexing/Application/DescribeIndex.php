<?php

namespace FastSiteSearch\Indexing\Application;

use FastSiteSearch\Indexing\Domain\Generation;
use FastSiteSearch\Indexing\Domain\IndexStates;
use FastSiteSearch\Indexing\Domain\Storage;

/**
 * Tells how the site's index is doing.
 */
final readonly class DescribeIndex {

	public function __construct(
		private IndexStates $states,
		private Storage $storage,
	) {}

	public function __invoke(): IndexDescription {
		$state = $this->states->latest();
		$live  = $this->existing( $state->searchable() );
		$next  = $this->existing( $state->next() );
		// A new index is worth telling about before the old one.
		$changes = $next ?? $live ? $this->storage->changes( $next ?? $live ) : null;

		return new IndexDescription(
			is_searchable: $live !== null,
			posts: $live ? $this->storage->index( $live )->posts() : 0,
			waiting: $changes?->count() ?? 0,
			failures: $changes?->failures( 20 ) ?? array(),
			stage: $next?->stage->value,
			posts_read: $next ? $this->storage->index( $next )->posts() : 0,
			posts_expected: $next ? $this->storage->documents( $next )->count() : 0,
		);
	}

	private function existing( ?Generation $generation ): ?Generation {
		return $generation && $this->storage->has( $generation ) ? $generation : null;
	}
}
