<?php

namespace FastSiteSearch\Indexing\Application;

use FastSiteSearch\Indexing\Domain\Changes;
use FastSiteSearch\Indexing\Domain\Document;
use FastSiteSearch\Indexing\Domain\Documents;
use FastSiteSearch\Indexing\Domain\Entry;
use FastSiteSearch\Indexing\Domain\Index;
use FastSiteSearch\Language\Domain\Tokenizer;
use Throwable;

/**
 * Brings the index up to date with some of the changed posts. Its callers repeat it for as long as they have time.
 */
final readonly class IndexChanges {

	public function __construct(
		private Changes $changes,
		private Documents $documents,
		private Index $index,
		private Tokenizer $tokenizer,
	) {}

	/**
	 * @return int How many posts it handled; 0 when nothing was waiting.
	 */
	public function __invoke( int $limit ): int {
		$changes = $this->changes->next( $limit );

		if ( ! $changes ) {
			return 0;
		}

		try {
			$this->index( $changes );
		} catch ( Throwable ) {
			$this->index_one_by_one( $changes );
		}

		return count( $changes );
	}

	/**
	 * @param non-empty-array<int, int> $changes
	 */
	private function index( array $changes ): void {
		$documents = $this->documents->read( array_keys( $changes ) );
		$found     = array_map( fn ( Document $document ) => $document->post_id, $documents );

		$this->index->put( array_map( fn ( Document $document ) => Entry::of( $document, $this->tokenizer ), $documents ) );
		$this->index->remove( array_values( array_diff( array_keys( $changes ), $found ) ) );
		$this->changes->finish( $changes );
	}

	/**
	 * One of the posts failed, and the others should not wait for it.
	 *
	 * @param non-empty-array<int, int> $changes
	 */
	private function index_one_by_one( array $changes ): void {
		foreach ( $changes as $post_id => $revision ) {
			try {
				$this->index( array( $post_id => $revision ) );
			} catch ( Throwable $error ) {
				$this->changes->set_aside( $post_id, $revision, $error->getMessage() );
			}
		}
	}
}
