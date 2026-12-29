<?php

namespace FastSiteSearch\Indexing\Application;

use FastSiteSearch\Indexing\Domain\Changes;
use FastSiteSearch\Indexing\Domain\DamagedIndex;
use FastSiteSearch\Indexing\Domain\Documents;
use FastSiteSearch\Indexing\Domain\Entry;
use FastSiteSearch\Indexing\Domain\Index;
use FastSiteSearch\Indexing\Domain\TakenOver;
use FastSiteSearch\Language\Domain\Tokenizer;
use Throwable;

/**
 * Brings the index up to date with some of the changed posts. Its callers repeat it for as long as they have time.
 */
final readonly class IndexChanges {

	private const int BATCH = 50;

	/** So many terms are written at once at most, or long posts would take too much memory. */
	private const int MOST_TERMS = 10000;

	public function __construct(
		private Changes $changes,
		private Documents $documents,
		private Index $index,
		private Tokenizer $tokenizer,
	) {}

	/**
	 * @param list<int>|null $post_ids Only these posts, or any that wait.
	 *
	 * @return int How many posts it handled; 0 when nothing was waiting.
	 *
	 * @throws DamagedIndex When the index has to be made again.
	 * @throws TakenOver When this process has to stop.
	 */
	public function __invoke( ?array $post_ids = null ): int {
		$changes = $post_ids === null ? $this->changes->next( self::BATCH ) : $this->changes->among( $post_ids );

		if ( ! $changes ) {
			return 0;
		}

		try {
			$this->index( $changes );
		} catch ( DamagedIndex | TakenOver $error ) {
			throw $error;
		} catch ( Throwable ) {
			$this->index_one_by_one( $changes );
		}

		return count( $changes );
	}

	/**
	 * @param non-empty-array<int, int> $changes
	 */
	private function index( array $changes ): void {
		$entries = array();
		$size    = 0;

		foreach ( $this->documents->read( array_keys( $changes ) ) as $document ) {
			$entry                      = Entry::of( $document, $this->tokenizer );
			$entries[ $entry->post_id ] = $entry;
			$size                      += $entry->size();

			if ( $size >= self::MOST_TERMS ) {
				$this->index->apply( array_intersect_key( $changes, $entries ), array_values( $entries ) );
				$changes = array_diff_key( $changes, $entries );
				$entries = array();
				$size    = 0;
			}
		}

		// Also the posts that no document came for: they are gone, or no longer for everyone.
		if ( $changes ) {
			$this->index->apply( $changes, array_values( $entries ) );
		}
	}

	/**
	 * One of the posts failed, and the others should not wait for it. When it is the database that fails, setting posts
	 * aside fails as well, and all of them keep waiting.
	 *
	 * @param non-empty-array<int, int> $changes
	 */
	private function index_one_by_one( array $changes ): void {
		// Some may be done already.
		foreach ( $this->changes->among( array_keys( $changes ) ) as $post_id => $revision ) {
			try {
				$this->index( array( $post_id => $revision ) );
			} catch ( DamagedIndex | TakenOver $error ) {
				throw $error;
			} catch ( Throwable $error ) {
				$this->changes->set_aside( $post_id, $revision, $error->getMessage() );
			}
		}
	}
}
