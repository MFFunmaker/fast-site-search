<?php

namespace Tests\Fakes;

use IkesFastSiteSearch\Indexing\Domain\Changes;
use IkesFastSiteSearch\Indexing\Domain\Draft;
use IkesFastSiteSearch\Indexing\Domain\Entry;
use IkesFastSiteSearch\Indexing\Domain\Index;
use Throwable;

/**
 * One index of a SmallSite.
 */
final class SmallIndex implements Changes, Draft, Index {

	/** @var array<int, int> Revisions by post ID. */
	public array $waiting = array();

	/** @var array<int, string> Reasons by post ID. */
	public array $aside = array();

	/** @var list<int> How many posts each write to the index was about. */
	public array $writes = array();

	/** What happens to every write, if the database is out of order. */
	public ?Throwable $error = null;

	/** @var array<int, Entry> */
	private array $entries = array();

	/** @var array<int, Entry> Read, but not sorted yet. */
	private array $read = array();

	/** @var array<int, Entry> */
	private array $unsaved = array();

	private int $last = 0;

	public function __construct( private readonly SmallSite $site ) {}

	public function note( int $post_id ): void {
		$this->waiting[ $post_id ] = ( $this->waiting[ $post_id ] ?? 0 ) + 1;
		unset( $this->aside[ $post_id ] );
	}

	/**
	 * @return array<int, string>
	 */
	public function titles(): array {
		ksort( $this->entries );

		return array_map( fn ( Entry $entry ) => implode( ' ', array_keys( $entry->fields['title']->counts ) ), $this->entries );
	}

	public function forget_unsaved(): void {
		$this->unsaved = array();
	}

	public function next( int $limit, int $skip = 0 ): array {
		$all = array_diff_key( $this->waiting, $this->aside );
		uksort( $all, fn ( int $a, int $b ) => array( $all[ $b ], $b ) <=> array( $all[ $a ], $a ) );
		$next = array_slice( $all, $skip, $limit, true );
		ksort( $next );

		return $next;
	}

	public function among( array $post_ids ): array {
		return array_intersect_key( array_diff_key( $this->waiting, $this->aside ), array_flip( $post_ids ) );
	}

	public function set_aside( int $post_id, int $revision, string $reason ): void {
		$this->fail_if_broken();

		if ( $this->waiting[ $post_id ] === $revision ) {
			$this->aside[ $post_id ] = $reason;
		}
	}

	public function postpone( int $post_id ): void {
		$this->waiting[ $post_id ] ??= 1;
	}

	public function add_failure( int $post_id, string $reason ): void {
		if ( ! isset( $this->waiting[ $post_id ] ) ) {
			$this->waiting[ $post_id ] = 1;
			$this->aside[ $post_id ]   = $reason;
		}
	}

	public function retry(): void {
		$this->aside = array();
	}

	public function add_unnoticed(): void {
		$titles = $this->titles();

		foreach ( array_keys( $this->site->posts + $titles ) as $post_id ) {
			if ( ( $this->site->posts[ $post_id ] ?? null ) !== ( $titles[ $post_id ] ?? null ) ) {
				$this->waiting[ $post_id ] ??= 1;
			}
		}
	}

	public function count(): int {
		return count( array_diff_key( $this->waiting, $this->aside ) );
	}

	public function count_failures(): int {
		return count( $this->aside );
	}

	public function failures( int $limit ): array {
		return array_slice( $this->aside, 0, $limit, true );
	}

	public function apply( array $changes, array $entries ): void {
		$this->fail_if_broken();
		$this->writes[] = count( $changes );
		$this->entries  = array_column( $entries, null, 'post_id' ) + array_diff_key( $this->entries, $changes );

		foreach ( $changes as $post_id => $revision ) {
			if ( $this->waiting[ $post_id ] === $revision ) {
				unset( $this->waiting[ $post_id ] );
			}
		}
	}

	public function posts(): int {
		return count( $this->entries ) + count( $this->read );
	}

	public function last_post(): int {
		return max( $this->last, $this->read ? max( array_keys( $this->read ) ) : 0 );
	}

	public function add( Entry $entry ): void {
		$this->unsaved[ $entry->post_id ] = $entry;
	}

	/** As if 70 posts took as much as is saved at once. */
	public function size(): int {
		return count( $this->unsaved ) * 230_000;
	}

	public function save( int $expected, int $last_post = 0 ): void {
		$this->read   += $this->unsaved;
		$this->unsaved = array();
		$this->last    = max( $this->last, $last_post );
	}

	public function sort_next(): bool {
		$some          = array_slice( $this->read, 0, 40, true );
		$this->entries = $some + $this->entries;
		$this->read    = array_diff_key( $this->read, $some );

		return (bool) $some;
	}

	private function fail_if_broken(): void {
		if ( $this->error ) {
			throw $this->error;
		}
	}
}
