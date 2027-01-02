<?php

namespace IkesFastSiteSearch\Indexing\Application;

use Closure;
use IkesFastSiteSearch\Indexing\Domain\Blueprint;
use IkesFastSiteSearch\Indexing\Domain\Changes;
use IkesFastSiteSearch\Indexing\Domain\DamagedIndex;
use IkesFastSiteSearch\Indexing\Domain\Documents;
use IkesFastSiteSearch\Indexing\Domain\Draft;
use IkesFastSiteSearch\Indexing\Domain\Entry;
use IkesFastSiteSearch\Indexing\Domain\Generation;
use IkesFastSiteSearch\Indexing\Domain\IndexState;
use IkesFastSiteSearch\Indexing\Domain\IndexStates;
use IkesFastSiteSearch\Indexing\Domain\Stage;
use IkesFastSiteSearch\Indexing\Domain\Storage;
use IkesFastSiteSearch\Indexing\Domain\TakenOver;
use IkesFastSiteSearch\Language\Domain\Tokenizer;
use RuntimeException;
use Throwable;

/**
 * Does whatever the site's index needs: keeps the one that searches use up to date, and makes a new one when that is
 * needed. It can stop at any moment, and go on from there in another process.
 */
final readonly class KeepIndex {

	/** How many posts of a new index are read at once. */
	private const int BATCH = 50;

	/** So many batches of changes the index in use gets at most before a process goes on with a new one, which will have all of them. */
	private const int CHANGES_FIRST = 5;

	/** After so many seconds of reading, it looks whether it may go on. */
	private const float AT_ONCE = 5;

	/** It also does when reading has taken so much memory. */
	private const int MOST_BYTES = 48_000_000;

	/** A new index is saved each time that its entries take this part of it. */
	private const float TO_SAVE = 1 / 3;

	/** Of the memory that is left, reading may take so much. Saving takes some more. */
	private const float OF_MEMORY = 0.4;

	/** But never less than this. Otherwise each post would be saved by itself, and a new index would never be done. */
	private const int FEWEST_BYTES = 4_000_000;

	/** How much memory reading may take. */
	private int $bytes;

	/**
	 * @param Closure(string): Tokenizer $tokenizer Gives the one for a locale.
	 * @param int                        $batch     How many posts of a new index are read at once.
	 * @param float                      $seconds   What was read for so long is saved.
	 * @param int                        $memory    How many bytes this process may still take.
	 */
	public function __construct(
		private IndexStates $states,
		private Storage $storage,
		private Closure $tokenizer,
		private int $batch = self::BATCH,
		private float $seconds = self::AT_ONCE,
		int $memory = PHP_INT_MAX,
	) {
		$this->bytes = (int) min( self::MOST_BYTES, max( self::FEWEST_BYTES, $memory * self::OF_MEMORY ) );
	}

	/**
	 * @param Closure(): bool $may_go_on Asked after each step.
	 *
	 * @return bool Whether everything is done. If not, another process has to go on.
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
			$this->storage->create( $state->start_build( $wanted, $this->storage->highest() ) );
			$this->states->save( $state );
			// Drop any abandoned builds older than the current live/next pair immediately.
			$this->storage->clean_up( array_values( array_filter( array( $previous, ...$state->kept() ) ) ) );
		} else {
			$this->states->save( $state );
		}

		$live = $state->searchable();

		try {
			$is_up_to_date = $live ? $this->catch_up( $live, $may_go_on, $state->next() ? self::CHANGES_FIRST : PHP_INT_MAX ) : true;
		} catch ( RuntimeException $error ) {
			if ( $error instanceof TakenOver || ! $state->next() ) {
				throw $error;
			}

			// The one that replaces it is being made already, and has all changes in the end.
			$live          = null;
			$is_up_to_date = true;
		}

		if ( $is_up_to_date === null || ! $state->next() ) {
			return (bool) $is_up_to_date;
		}

		// The other one is still in use when too many posts of the new one have failed.
		return $this->build( $state, $may_go_on ) && ( $is_up_to_date || ! $live || ! $state->next() || $this->catch_up( $live, $may_go_on ) );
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
	 * @param int             $batches   So many at most.
	 *
	 * @return bool|null Whether the index has all changes, or null when this process may not go on.
	 */
	private function catch_up( Generation $generation, Closure $may_go_on, int $batches = PHP_INT_MAX ): ?bool {
		$index_changes = new IndexChanges(
			$this->storage->changes( $generation ),
			$this->storage->documents( $generation ),
			$this->storage->index( $generation ),
			( $this->tokenizer )( $generation->blueprint->locale ),
		);

		while ( $index_changes() ) {
			if ( ! $may_go_on() ) {
				return null;
			}

			if ( --$batches === 0 ) {
				return false;
			}
		}

		return ! $index_changes->has_left_some();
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
		$saved     = hrtime( true ) / 1e9;
		$batch     = $this->batch;
		$floor     = min( 10, $this->batch );

		while ( true ) {
			$post_ids = $documents->after( $last, $batch );

			if ( ! $post_ids ) {
				$draft->save( $expected, $last );
				return true;
			}

			$batch_start                      = hrtime( true ) / 1e9;
			[ $entries, $last, $is_complete ] = $this->entries( $post_ids, $documents, $changes, $tokenizer );
			$batch_elapsed                    = hrtime( true ) / 1e9 - $batch_start;
			$processed                        = count( $entries );

			if ( $last < max( $post_ids ) ) {
				// Adapt down to recent throughput so slow-printing posts do not prefetch and discard hundreds of unused rows.
				$batch = max( $floor, min( $this->batch, $processed ) );
			} elseif ( $batch < $this->batch && $batch_elapsed < $this->seconds * 0.5 ) {
				$batch = min( $this->batch, $batch * 2 );
			}

			foreach ( $entries as $entry ) {
				try {
					$draft->add( $entry );
				} catch ( DamagedIndex | TakenOver $error ) {
					throw $error;
				} catch ( RuntimeException $error ) {
					$changes->add_failure( $entry->post_id, $error->getMessage() );
					continue;
				}

				if ( $draft->size() >= $this->bytes * self::TO_SAVE ) {
					$draft->save( $expected, $entry->post_id );
					$saved = hrtime( true ) / 1e9;
				}
			}

			// The next ones need the memory.
			unset( $entries );
			$goes_on = $is_complete && $may_go_on();

			// Some servers kill PHP after a while. The next process should not have to read all of this again.
			if ( ! $goes_on || hrtime( true ) / 1e9 - $saved >= $this->seconds ) {
				$draft->save( $expected, $last );
				$saved = hrtime( true ) / 1e9;
			}

			if ( ! $goes_on ) {
				return false;
			}
		}
	}

	/**
	 * Reads some posts, or the first of them when that takes long or much memory.
	 *
	 * @param non-empty-list<int> $post_ids
	 *
	 * @return array{list<Entry>, int, bool} In the order of the posts, the last post that is done, and whether this process
	 *     can read the next one completely.
	 */
	private function entries( array $post_ids, Documents $documents, Changes $changes, Tokenizer $tokenizer ): array {
		$entries   = array();
		$last      = null;
		$start     = hrtime( true ) / 1e9;
		$memory    = memory_get_usage();
		$is_enough = fn (): bool => hrtime( true ) / 1e9 - $start >= $this->seconds || memory_get_usage() - $memory >= $this->bytes;

		try {
			foreach ( $documents->read( $post_ids ) as $document ) {
				if ( $document->is_postponed ) {
					$changes->postpone( $document->post_id );
					$last = $document->post_id;
					continue;
				}

				if ( ! $document->is_complete ) {
					return array( $entries, $document->post_id - 1, false );
				}

				$entries[] = Entry::of( $document, $tokenizer );
				$last      = $document->post_id;

				if ( $is_enough() ) {
					return array( $entries, $last, true );
				}
			}

			return array( $entries, max( $post_ids ), true );
		} catch ( Throwable $error ) {
			if ( count( $post_ids ) === 1 ) {
				$changes->add_failure( $post_ids[0], $error->getMessage() );
				return array( array(), $post_ids[0], true );
			}

			if ( $last !== null ) {
				// Whatever it is comes after these.
				return array( $entries, $last, true );
			}
		}

		// One of them failed, and only on its own does it show which.
		foreach ( $post_ids as $post_id ) {
			[ $entry, $last, $is_complete ] = $this->entries( array( $post_id ), $documents, $changes, $tokenizer );
			array_push( $entries, ...$entry );

			if ( ! $is_complete || $is_enough() ) {
				return array( $entries, $last, $is_complete );
			}
		}

		return array( $entries, max( $post_ids ), true );
	}
}
