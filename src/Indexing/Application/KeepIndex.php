<?php

namespace FastSiteSearch\Indexing\Application;

use Closure;
use FastSiteSearch\Indexing\Domain\Blueprint;
use FastSiteSearch\Indexing\Domain\Changes;
use FastSiteSearch\Indexing\Domain\DamagedIndex;
use FastSiteSearch\Indexing\Domain\Documents;
use FastSiteSearch\Indexing\Domain\Draft;
use FastSiteSearch\Indexing\Domain\Entry;
use FastSiteSearch\Indexing\Domain\Generation;
use FastSiteSearch\Indexing\Domain\IndexState;
use FastSiteSearch\Indexing\Domain\IndexStates;
use FastSiteSearch\Indexing\Domain\Stage;
use FastSiteSearch\Indexing\Domain\Storage;
use FastSiteSearch\Indexing\Domain\TakenOver;
use FastSiteSearch\Language\Domain\Tokenizer;
use RuntimeException;
use Throwable;

/**
 * Does whatever the site's index needs: keeps the one that searches use up to date, and makes a new one when that is
 * needed. It can stop at any moment, and go on from there in another process.
 */
final readonly class KeepIndex {

	/** How many posts of a new index are read at once. */
	private const int BATCH = 50;

	/**
	 * @param Closure(string): Tokenizer $tokenizer Gives the one for a locale.
	 * @param int                        $batch     How many posts of a new index are read at once.
	 */
	public function __construct(
		private IndexStates $states,
		private Storage $storage,
		private Closure $tokenizer,
		private int $batch = self::BATCH,
	) {}

	/**
	 * @param Closure(): bool $may_go_on Asked after each step.
	 *
	 * @return bool Whether everything is done.
	 */
	public function __invoke( Blueprint $wanted, Closure $may_go_on ): bool {
		$state = $this->states->latest();

		foreach ( $state->kept() as $generation ) {
			if ( ! $this->storage->has( $generation ) ) {
				$state->lose( $generation );
			}
		}

		if ( $state->needs_build( $wanted ) ) {
			$previous = $state->live();
			// The tables come first: from the moment the state names the new index, every request notes its changes there.
			$this->storage->create( $state->start_build( $wanted ) );
			$this->states->save( $state );
			// Drop any abandoned builds older than the current live/next pair immediately.
			$this->storage->clean_up( array_values( array_filter( array( $previous, ...$state->kept() ) ) ) );
		} else {
			$this->states->save( $state );
		}
		$live = $state->searchable();

		if ( $live && ! $this->catch_up( $live, $may_go_on ) ) {
			return false;
		}

		return ! $state->next() || $this->build( $state, $may_go_on );
	}

	/**
	 * @param Closure(): bool $may_go_on
	 */
	private function build( IndexState $state, Closure $may_go_on ): bool {
		if ( $state->next()->stage === Stage::READING ) {
			if ( ! $this->read( $state->next(), $may_go_on ) ) {
				return false;
			}

			$state->reach( Stage::SORTING );
			$this->states->save( $state );
		}

		if ( $state->next()->stage === Stage::SORTING ) {
			$draft = $this->storage->draft( $state->next() );

			while ( $draft->sort_next() ) {
				if ( ! $may_go_on() ) {
					return false;
				}
			}

			$state->reach( Stage::CATCHING_UP );
			$this->states->save( $state );
		}

		for ( $tries = 0; $tries < 5; $tries++ ) {
			if ( ! $this->catch_up( $state->next(), $may_go_on ) ) {
				return false;
			}

			$changes = $this->storage->changes( $state->next() );
			$waiting = $changes->count();

			$previous = $state->live();

			if ( $state->publish( $this->storage->index( $state->next() )->posts(), $waiting, $changes->count_failures() ) ) {
				$this->states->save( $state );
				// Keep the immediately replaced generation as a short grace window for in-flight reads, dropping any older ones.
				$this->storage->clean_up( array_values( array_filter( array( $previous, ...$state->kept() ) ) ) );
				return true;
			}

			if ( $waiting === 0 ) {
				// If too many posts failed, only trying them again later can help.
				return true;
			}

			if ( ! $may_go_on() ) {
				return false;
			}
		}

		return false;
	}

	/**
	 * @param Closure(): bool $may_go_on
	 */
	private function catch_up( Generation $generation, Closure $may_go_on ): bool {
		$index_changes = new IndexChanges(
			$this->storage->changes( $generation ),
			$this->storage->documents( $generation ),
			$this->storage->index( $generation ),
			( $this->tokenizer )( $generation->blueprint->locale ),
		);

		while ( $index_changes() ) {
			if ( ! $may_go_on() ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param Closure(): bool $may_go_on
	 */
	private function read( Generation $next, Closure $may_go_on ): bool {
		$documents = $this->storage->documents( $next );
		$draft     = $this->storage->draft( $next );
		$changes   = $this->storage->changes( $next );
		$tokenizer = ( $this->tokenizer )( $next->blueprint->locale );
		$expected  = $documents->count();
		$last      = $draft->last_post();

		while ( true ) {
			$post_ids = $documents->after( $last, $this->batch );

			if ( ! $post_ids ) {
				$draft->save( $expected, $last );
				return true;
			}

			foreach ( $this->entries( $post_ids, $documents, $changes, $tokenizer ) as $entry ) {
				try {
					$draft->add( $entry );
				} catch ( DamagedIndex | TakenOver $error ) {
					throw $error;
				} catch ( RuntimeException $error ) {
					$changes->add_failure( $entry->post_id, $error->getMessage() );
					continue;
				}

				if ( $draft->is_full() ) {
					$draft->save( $expected, $entry->post_id );
				}
			}

			$last = max( $post_ids );

			if ( ! $may_go_on() ) {
				$draft->save( $expected, $last );
				return false;
			}
		}
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 *
	 * @return list<Entry> In the order of the posts.
	 */
	private function entries( array $post_ids, Documents $documents, Changes $changes, Tokenizer $tokenizer ): array {
		$entries = array();

		try {
			foreach ( $documents->read( $post_ids ) as $document ) {
				$entries[] = Entry::of( $document, $tokenizer );
			}

			return $entries;
		} catch ( Throwable $error ) {
			if ( count( $post_ids ) === 1 ) {
				$changes->add_failure( $post_ids[0], $error->getMessage() );
				return array();
			}
		}

		// One of them failed, and only on its own does it show which.
		return array_merge( ...array_map( fn ( int $post_id ) => $this->entries( array( $post_id ), $documents, $changes, $tokenizer ), $post_ids ) );
	}
}
