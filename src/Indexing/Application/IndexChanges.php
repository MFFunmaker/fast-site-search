<?php

namespace IkesFastSiteSearch\Indexing\Application;

use IkesFastSiteSearch\Indexing\Domain\Changes;
use IkesFastSiteSearch\Indexing\Domain\DamagedIndex;
use IkesFastSiteSearch\Indexing\Domain\Documents;
use IkesFastSiteSearch\Indexing\Domain\Entry;
use IkesFastSiteSearch\Indexing\Domain\Index;
use IkesFastSiteSearch\Indexing\Domain\TakenOver;
use IkesFastSiteSearch\Language\Domain\Tokenizer;
use Throwable;

/**
 * Brings the index up to date with some of the changed posts. Its callers repeat it for as long as they have time.
 */
final class IndexChanges {

	private const int BATCH = 50;

	/** So many terms are written at once at most, or long posts would take too much memory. */
	private const int MOST_TERMS = 10000;

	/** After so many seconds of reading, what is there is written. That also keeps the lock. */
	private const float MOST_SECONDS = 10;

	/** A process that had to leave so many posts to another one doesn't look for any that it can do itself. */
	private const int MOST_LEFT = 1000;

	/** How many posts this process had to leave to another one. They stay the first in line. */
	private int $left = 0;

	private bool $only_open = false;

	public function __construct(
		private readonly Changes $changes,
		private readonly Documents $documents,
		private readonly Index $index,
		private readonly Tokenizer $tokenizer,
	) {}

	/**
	 * A post of which this process can read only a part stays among the changes. When it is asked for that post, the index
	 * gets the part that it can read. Otherwise it keeps what it has, because that may be more.
	 *
	 * @param list<int>|null $post_ids  Only these posts, or any that wait.
	 * @param bool           $only_open Whether to take only what everybody sees of a post for members. They stay among the changes.
	 *
	 * @return int How many posts it handled; 0 when nothing was waiting that it can do.
	 *
	 * @throws DamagedIndex When the index has to be made again.
	 * @throws TakenOver When this process has to stop.
	 */
	public function __invoke( ?array $post_ids = null, bool $only_open = false ): int {
		if ( $post_ids === null && $this->left >= self::MOST_LEFT ) {
			return 0;
		}

		$changes = $post_ids === null ? $this->changes->next( self::BATCH, $this->left ) : $this->changes->among( $post_ids );

		if ( ! $changes ) {
			return 0;
		}

		$this->only_open = $only_open;

		try {
			$this->index( $changes, $post_ids !== null );
		} catch ( DamagedIndex | TakenOver $error ) {
			throw $error;
		} catch ( Throwable ) {
			$this->index_one_by_one( $changes, $post_ids !== null );
		}

		return count( $changes );
	}

	/**
	 * Whether posts wait for another process, because this one could read only a part of them.
	 */
	public function has_left_some(): bool {
		return $this->left > 0;
	}

	/**
	 * @param non-empty-array<int, int> $changes
	 * @param bool                      $takes_parts Whether a part of a post is better than what the index has.
	 */
	private function index( array $changes, bool $takes_parts ): void {
		$entries = array();
		$size    = 0;
		$start   = hrtime( true ) / 1e9;

		foreach ( $this->documents->read( array_keys( $changes ), $this->only_open ) as $document ) {
			if ( ! $document->is_complete ) {
				++$this->left;

				if ( ! $takes_parts ) {
					unset( $changes[ $document->post_id ] );
					continue;
				}

				$changes[ $document->post_id ] = 0;
			}

			$entry                      = Entry::of( $document, $this->tokenizer );
			$entries[ $entry->post_id ] = $entry;
			$size                      += $entry->size();

			if ( $size >= self::MOST_TERMS || hrtime( true ) / 1e9 - $start >= self::MOST_SECONDS ) {
				$this->index->apply( array_intersect_key( $changes, $entries ), array_values( $entries ) );
				$changes = array_diff_key( $changes, $entries );
				$entries = array();
				$size    = 0;
				$start   = hrtime( true ) / 1e9;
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
	private function index_one_by_one( array $changes, bool $takes_parts ): void {
		// Some may be done already.
		foreach ( $this->changes->among( array_keys( $changes ) ) as $post_id => $revision ) {
			try {
				$this->index( array( $post_id => $revision ), $takes_parts );
			} catch ( DamagedIndex | TakenOver $error ) {
				throw $error;
			} catch ( Throwable $error ) {
				$this->changes->set_aside( $post_id, $revision, $error->getMessage() );
			}
		}
	}
}
