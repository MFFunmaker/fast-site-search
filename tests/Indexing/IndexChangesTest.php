<?php

use FastSiteSearch\Indexing\Application\IndexChanges;
use FastSiteSearch\Indexing\Domain\Changes;
use FastSiteSearch\Indexing\Domain\Document;
use FastSiteSearch\Indexing\Domain\Documents;
use FastSiteSearch\Indexing\Domain\Entry;
use FastSiteSearch\Indexing\Domain\Index;
use FastSiteSearch\Language\Domain\AccentFolder;
use FastSiteSearch\Language\Domain\Tokenizer;

/**
 * A site in memory: its posts, the changes and the index.
 */
final class SmallSite implements Changes, Documents, Index {

	/** @var array<int, string> Titles by post ID. */
	public array $posts = array();

	/** @var array<int, int> Revisions by post ID. */
	public array $waiting = array();

	/** @var array<int, string> */
	public array $aside = array();

	/** @var array<int, array<string, array<int|string, int>>> Counts by post ID. */
	public array $index = array();

	/** @var list<int> Posts that can't be read. */
	public array $broken = array();

	/** Something to do right after posts are read. */
	public ?Closure $after_reading = null;

	public function add( array $post_ids ): void {
		foreach ( $post_ids as $id ) {
			$this->waiting[ $id ] = ( $this->waiting[ $id ] ?? 0 ) + 1;
			unset( $this->aside[ $id ] );
		}
	}

	public function add_everything(): void {
		$this->add( array_keys( $this->posts + $this->index ) );
	}

	public function next( int $limit ): array {
		return array_slice( array_diff_key( $this->waiting, $this->aside ), 0, $limit, true );
	}

	public function finish( array $changes ): void {
		$this->waiting = array_diff_assoc( $this->waiting, $changes );
	}

	public function set_aside( int $post_id, int $revision, string $reason ): void {
		if ( $this->waiting[ $post_id ] === $revision ) {
			$this->aside[ $post_id ] = $reason;
		}
	}

	public function retry(): void {
		$this->aside = array();
	}

	public function count(): int {
		return count( array_diff_key( $this->waiting, $this->aside ) );
	}

	public function failures(): array {
		return $this->aside;
	}

	public function read( array $post_ids ): array {
		$broken = array_intersect( $post_ids, $this->broken );

		if ( $broken ) {
			throw new RuntimeException( 'Broken: ' . implode( ', ', $broken ) );
		}

		$documents = array();

		foreach ( array_intersect_key( $this->posts, array_flip( $post_ids ) ) as $id => $title ) {
			$documents[] = new Document( $id, 'post', array( 'title' => $title, 'content' => '' ) );
		}

		if ( $this->after_reading ) {
			( $this->after_reading )();
		}

		return $documents;
	}

	public function put( array $entries ): void {
		foreach ( $entries as $entry ) {
			$this->index[ $entry->post_id ] = $entry->counts;
		}
	}

	public function remove( array $post_ids ): void {
		$this->index = array_diff_key( $this->index, array_flip( $post_ids ) );
	}

	public function settle(): void {}
}

function plain_tokenizer(): Tokenizer {
	return new Tokenizer(
		new class() implements AccentFolder {
			public function fold( string $text ): string {
				return $text;
			}
		}
	);
}

function index_changes( SmallSite $site, int $limit = 50 ): int {
	return ( new IndexChanges( $site, $site, $site, plain_tokenizer() ) )( $limit );
}

it( 'counts each term per field and leaves empty fields out', function () {
	$entry = Entry::of( new Document( 7, 'post', array( 'title' => 'Oak and oak 1911', 'content' => ' - ' ) ), plain_tokenizer() );

	expect( $entry->counts )->toBe( array( 'title' => array( 'oak' => 2, 'and' => 1, 1911 => 1 ) ) );
} );

it( 'indexes what changed and removes what is gone', function () {
	$site        = new SmallSite();
	$site->posts = array( 1 => 'oak', 2 => 'walnut' );
	$site->index = array( 3 => array( 'title' => array( 'gone' => 1 ) ) );
	$site->add( array( 1, 2, 3 ) );

	expect( index_changes( $site ) )->toBe( 3 )
		->and( array_keys( $site->index ) )->toBe( array( 1, 2 ) )
		->and( $site->waiting )->toBe( array() )
		->and( index_changes( $site ) )->toBe( 0 );
} );

it( 'does no more than it is asked', function () {
	$site        = new SmallSite();
	$site->posts = array( 1 => 'oak', 2 => 'walnut', 3 => 'cherry' );
	$site->add_everything();

	expect( index_changes( $site, 2 ) )->toBe( 2 )->and( $site->count() )->toBe( 1 );
} );

it( 'keeps a change that was made while it worked', function () {
	$site                = new SmallSite();
	$site->posts         = array( 1 => 'oak' );
	$site->after_reading = function () use ( $site ) {
		$site->after_reading = null;
		$site->posts[1]      = 'cherry';
		$site->add( array( 1 ) );
	};
	$site->add( array( 1 ) );

	index_changes( $site );
	expect( $site->waiting )->toBe( array( 1 => 2 ) );

	index_changes( $site );
	expect( $site->waiting )->toBe( array() )->and( $site->index[1]['title'] )->toBe( array( 'cherry' => 1 ) );
} );

it( 'sets a post aside that fails, and indexes the others', function () {
	$site         = new SmallSite();
	$site->posts  = array( 1 => 'oak', 2 => 'walnut', 3 => 'cherry' );
	$site->broken = array( 2 );
	$site->add_everything();

	expect( index_changes( $site ) )->toBe( 3 )
		->and( array_keys( $site->index ) )->toBe( array( 1, 3 ) )
		->and( $site->failures() )->toBe( array( 2 => 'Broken: 2' ) )
		->and( index_changes( $site ) )->toBe( 0 );

	$site->broken = array();
	$site->retry();
	index_changes( $site );
	expect( array_keys( $site->index ) )->toEqualCanonicalizing( array( 1, 2, 3 ) )->and( $site->waiting )->toBe( array() );
} );

it( 'tries a post again as soon as it changes', function () {
	$site         = new SmallSite();
	$site->posts  = array( 2 => 'walnut' );
	$site->broken = array( 2 );
	$site->add( array( 2 ) );
	index_changes( $site );

	$site->broken = array();
	$site->add( array( 2 ) );
	expect( index_changes( $site ) )->toBe( 1 )->and( array_keys( $site->index ) )->toBe( array( 2 ) );
} );
