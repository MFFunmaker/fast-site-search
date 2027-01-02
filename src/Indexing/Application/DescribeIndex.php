<?php

namespace IkesFastSiteSearch\Indexing\Application;

use Closure;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexDescription;
use IkesFastSiteSearch\Indexing\Domain\Corpus;
use IkesFastSiteSearch\Indexing\Domain\Generation;
use IkesFastSiteSearch\Indexing\Domain\IndexStates;
use IkesFastSiteSearch\Indexing\Domain\Storage;
use RuntimeException;

/**
 * Tells how the site's index is doing.
 */
final readonly class DescribeIndex {

	/**
	 * @param int                            $others  How many changes wait that are not of a post itself, but of something that posts show.
	 * @param Corpus|null                    $chosen  What should be found.
	 * @param Closure(Generation): bool|null $matches Whether an index has words as this version of the plugin makes them.
	 */
	public function __construct(
		private IndexStates $states,
		private Storage $storage,
		private int $others = 0,
		private ?Corpus $chosen = null,
		private ?Closure $matches = null,
	) {}

	public function __invoke(): IndexDescription {
		$state = $this->states->latest();
		$live  = $this->readable( $state->searchable() );
		$next  = $this->readable( $state->next() );
		// A new index is worth telling about before the old one.
		$changes    = $next ?? $live ? $this->storage->changes( $next ?? $live ) : null;
		$waiting    = $changes?->count() ?? 0;
		$failures   = $changes?->failures( 20 ) ?? array();
		$documents  = $next ?? $live ? $this->storage->documents( $next ?? $live ) : null;
		$posts_read = $next ? $this->storage->index( $next )->posts() : 0;
		$failed     = $next && $failures ? $changes->count_failures() : 0;

		return new IndexDescription(
			is_searchable: $live !== null,
			posts: $live ? $this->storage->index( $live )->posts() : 0,
			waiting: $waiting + $this->others,
			failures: $failures,
			stage: $next?->stage->value,
			posts_read: $posts_read,
			posts_expected: $next ? $documents->count() : 0,
			is_held_up: $next !== null && $state->is_held_up( $posts_read, $waiting, $failed ),
			unprinted: array_slice( $documents?->unprinted() ?? array(), 0, 20, true ),
			is_outdated: $live && $this->chosen && ! $live->blueprint->corpus->has_choice_of( $this->chosen ),
		);
	}

	/**
	 * A table can also be there after a crash, and every statement about it fails. Whoever asks gets to know that there is no
	 * index that works, and can have a new one made.
	 */
	private function readable( ?Generation $generation ): ?Generation {
		if ( ! $generation || ( $this->matches && ! ( $this->matches )( $generation ) ) || ! $this->storage->has( $generation ) ) {
			return null;
		}

		try {
			$this->storage->index( $generation )->posts();
			$this->storage->changes( $generation )->count();
		} catch ( RuntimeException ) {
			return null;
		}

		return $generation;
	}
}
