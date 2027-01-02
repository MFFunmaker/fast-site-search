<?php

namespace Tests\Fakes;

use Closure;
use IkesFastSiteSearch\Indexing\Domain\Changes;
use IkesFastSiteSearch\Indexing\Domain\Document;
use IkesFastSiteSearch\Indexing\Domain\Documents;
use IkesFastSiteSearch\Indexing\Domain\Draft;
use IkesFastSiteSearch\Indexing\Domain\Generation;
use IkesFastSiteSearch\Indexing\Domain\Index;
use IkesFastSiteSearch\Indexing\Domain\IndexState;
use IkesFastSiteSearch\Indexing\Domain\IndexStates;
use IkesFastSiteSearch\Indexing\Domain\Storage;
use RuntimeException;

/**
 * A site in memory: its posts, and its indexes.
 */
final class SmallSite implements Documents, IndexStates, Storage {

	/** @var array<int, string> Titles by post ID. */
	public array $posts = array();

	/** @var list<int> Posts that can't be read. */
	public array $broken = array();

	/** @var list<int> Posts of which this process can read only a part. */
	public array $incomplete = array();

	/** Something that happens right after posts are read, once. */
	public ?Closure $after_reading = null;

	/** @var array<int, SmallIndex> By number of the generation. */
	public array $indexes = array();

	private IndexState $state;

	public function __construct( string ...$titles ) {
		$this->state = new IndexState();

		foreach ( $titles as $i => $title ) {
			$this->posts[ $i + 1 ] = $title;
		}
	}

	/**
	 * Somebody saves a post, or deletes it.
	 */
	public function change( int $post_id, ?string $title ): void {
		if ( $title === null ) {
			unset( $this->posts[ $post_id ] );
		} else {
			$this->posts[ $post_id ] = $title;
		}

		foreach ( $this->state->kept() as $generation ) {
			$this->indexes[ $generation->number ]->note( $post_id );
		}
	}

	/**
	 * The titles as searches find them, or null when there is no index for searches.
	 *
	 * @return array<int, string>|null
	 */
	public function found(): ?array {
		$live = $this->state->searchable();

		return $live ? $this->indexes[ $live->number ]->titles() : null;
	}

	public function current(): IndexState {
		return clone $this->state;
	}

	public function latest(): IndexState {
		return clone $this->state;
	}

	public function save( IndexState $state ): void {
		$this->state = clone $state;
	}

	public function create( Generation $generation ): void {
		$this->indexes[ $generation->number ] = new SmallIndex( $this );
	}

	public function has( Generation $generation ): bool {
		return isset( $this->indexes[ $generation->number ] );
	}

	public function highest(): int {
		return max( array( 0, ...array_keys( $this->indexes ) ) );
	}

	public function clean_up( array $kept ): void {
		$this->indexes = array_intersect_key( $this->indexes, array_flip( array_column( $kept, 'number' ) ) );
	}

	public function changes( Generation $generation ): Changes {
		return $this->indexes[ $generation->number ];
	}

	public function documents( Generation $generation ): Documents {
		return $this;
	}

	public function index( Generation $generation ): Index {
		return $this->indexes[ $generation->number ];
	}

	public function draft( Generation $generation ): Draft {
		$this->indexes[ $generation->number ]->forget_unsaved();

		return $this->indexes[ $generation->number ];
	}

	public function read( array $post_ids, bool $only_open = false ): iterable {
		foreach ( array_intersect_key( $this->posts, array_flip( $post_ids ) ) as $post_id => $title ) {
			if ( in_array( $post_id, $this->broken, true ) ) {
				throw new RuntimeException( "Post $post_id is broken" );
			}

			yield new Document( $post_id, 'post', 'publish', '2020-01-01 00:00:00', array( 'title' => $title, 'content' => '' ), is_complete: ! in_array( $post_id, $this->incomplete, true ) );
		}

		if ( $this->after_reading ) {
			$happens                   = $this->after_reading;
			$this->after_reading = null;
			$happens();
		}
	}

	public function after( int $post_id, int $limit ): array {
		$post_ids = array_filter( array_keys( $this->posts ), fn ( int $id ) => $id > $post_id );
		sort( $post_ids );

		return array_slice( $post_ids, 0, $limit );
	}

	public function count(): int {
		return count( $this->posts );
	}

	public function unprinted(): array {
		return array();
	}
}
