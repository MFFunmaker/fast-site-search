<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Domain\DamagedIndex;

/**
 * Some terms that follow each other in the alphabet, as they are stored in one row: about a hundred, in two kilobytes.
 *
 * With a row for each term, its own overhead and three more copies of the term in the database's indexes would take five times as
 * much as the term itself. Here zlib makes use of what neighbours have in common. Most terms are in few posts, and their postings
 * are here too. A page has, one after the other:
 *
 *     2 bytes           how many terms it has
 *     1 byte for each   in how many posts it is
 *     1 byte for each   how many postings of it are here, or 255 if they are in blocks
 *     8 bytes for each that has blocks: their number, and in how many posts the term is
 *     the postings, in eight bytes each
 *     the terms, one in a line
 *     the forms of each term, one term in a line
 */
final class TermPage {

	/** A term with more postings than this has blocks. */
	public const int FEW = 64;

	/** At most so many bytes does a page have before they are deflated, and a new one has fewer, so that there is room. */
	private const int FULL = 6_000;
	private const int NEW  = 4_500;

	private const int HAS_BLOCKS = 255;

	/** @var list<string>|null As the page has them, when somebody has asked for one. */
	private ?array $forms = null;

	/** @var list<int>|null Where the postings of each begin. */
	private ?array $starts = null;

	/**
	 * @param list<string>    $terms
	 * @param list<int>       $posts    Of each term.
	 * @param list<int>       $many     Of each term, as above.
	 * @param array<int, int> $ids      Of those that have blocks, by position.
	 * @param string          $postings
	 * @param string          $lines    With the forms.
	 */
	private function __construct(
		public readonly array $terms,
		public readonly array $posts,
		private readonly array $many,
		private readonly array $ids,
		private readonly string $postings,
		private readonly string $lines,
	) {}

	public static function unpack( string $packed ): self {
		$content = Deflated::unpack( $packed, 64_000 );
		$length  = strlen( $content );

		if ( $length < 2 ) {
			throw new DamagedIndex( 'A part of the index is damaged.' );
		}

		$count = unpack( 'v', $content )[1];

		if ( $count < 1 || 2 + 2 * $count > $length ) {
			throw new DamagedIndex( 'A part of the index is damaged.' );
		}

		$posts           = array_values( unpack( "C$count", $content, 2 ) );
		$many            = array_values( unpack( "C$count", $content, 2 + $count ) );
		$at              = 2 + 2 * $count;
		$ids             = array();
		$block_positions = array_keys( $many, self::HAS_BLOCKS, true );

		if ( $at + 8 * count( $block_positions ) > $length ) {
			throw new DamagedIndex( 'A part of the index is damaged.' );
		}

		foreach ( $block_positions as $i ) {
			[ , $ids[ $i ], $posts[ $i ] ] = unpack( 'V2', $content, $at );
			$at                           += 8;
		}

		$bytes = PackedEntry::BYTES * ( array_sum( $many ) - self::HAS_BLOCKS * count( $ids ) );

		if ( $bytes < 0 || $at + $bytes > $length ) {
			throw new DamagedIndex( 'A part of the index is damaged.' );
		}

		$terms = explode( "\n", substr( $content, $at + $bytes ), $count + 1 );

		if ( count( $terms ) !== $count + 1 ) {
			throw new DamagedIndex( 'A part of the index is damaged.' );
		}

		$lines = array_pop( $terms );

		return new self( $terms, $posts, $many, $ids, substr( $content, $at, $bytes ), $lines );
	}

	public function position( string $term ): ?int {
		$low  = 0;
		$high = count( $this->terms );

		while ( $low < $high ) {
			$middle = ( $low + $high ) >> 1;

			if ( strcmp( $this->terms[ $middle ], $term ) < 0 ) {
				$low = $middle + 1;
			} else {
				$high = $middle;
			}
		}

		return ( $this->terms[ $low ] ?? null ) === $term ? $low : null;
	}

	public function at( int $position ): StoredTerm {
		$this->forms ??= explode( "\n", $this->lines );

		if ( ! isset( $this->forms[ $position ] ) ) {
			throw new DamagedIndex( 'A part of the index is damaged.' );
		}

		$forms = $this->forms[ $position ] === '' ? array() : explode( ' ', $this->forms[ $position ] );

		if ( isset( $this->ids[ $position ] ) ) {
			return new StoredTerm( $this->posts[ $position ], $this->ids[ $position ], '', $forms );
		}

		if ( $this->starts === null ) {
			$start = 0;

			foreach ( $this->many as $many ) {
				$this->starts[] = $start;
				$start         += $many === self::HAS_BLOCKS ? 0 : PackedEntry::BYTES * $many;
			}
		}

		return new StoredTerm( $this->posts[ $position ], 0, substr( $this->postings, $this->starts[ $position ], PackedEntry::BYTES * $this->many[ $position ] ), $forms );
	}

	/**
	 * @return array<int|string, StoredTerm> By term.
	 */
	public function all(): array {
		$all = array();

		foreach ( $this->terms as $i => $term ) {
			$all[ $term ] = $this->at( $i );
		}

		return $all;
	}

	/**
	 * Cuts terms into new pages.
	 *
	 * @param iterable<int|string, StoredTerm> $terms In the order of the alphabet.
	 * @param int                              $size  Of a page.
	 *
	 * @return iterable<string, string> The pages, by the first term of each.
	 */
	public static function pages( iterable $terms, int $size = self::NEW ): iterable {
		$some = array();
		$left = $size;

		foreach ( $terms as $term => $stored ) {
			$some[ $term ] = $stored;
			$left         -= self::size( (string) $term, $stored );

			if ( $left <= 0 ) {
				yield (string) array_key_first( $some ) => self::pack( $some );
				$some = array();
				$left = $size;
			}
		}

		if ( $some ) {
			yield (string) array_key_first( $some ) => self::pack( $some );
		}
	}

	/**
	 * Cuts what one page should have now, but only if that is too much. Then all new ones are about equally full.
	 *
	 * @param array<int|string, StoredTerm> $terms In the order of the alphabet.
	 *
	 * @return iterable<string, string> The pages, by the first term of each.
	 */
	public static function again( array $terms ): iterable {
		$size = 0;

		foreach ( $terms as $term => $stored ) {
			$size += self::size( (string) $term, $stored );
		}

		return self::pages( $terms, $size > self::FULL ? (int) ceil( $size / ceil( $size / self::NEW ) ) : $size );
	}

	private static function size( string $term, StoredTerm $stored ): int {
		return 4 + strlen( $term ) + strlen( $stored->postings ) + strlen( implode( ' ', $stored->forms ) );
	}

	/**
	 * @param non-empty-array<int|string, StoredTerm> $terms
	 */
	private static function pack( array $terms ): string {
		$posts    = array();
		$many     = array();
		$blocks   = '';
		$postings = '';
		$forms    = array();

		foreach ( $terms as $stored ) {
			$forms[] = implode( ' ', $stored->forms );

			if ( $stored->id ) {
				$posts[] = 0;
				$many[]  = self::HAS_BLOCKS;
				$blocks .= pack( 'V2', $stored->id, $stored->posts );
			} else {
				$posts[]   = $stored->posts;
				$many[]    = intdiv( strlen( $stored->postings ), PackedEntry::BYTES );
				$postings .= $stored->postings;
			}
		}

		return Deflated::pack( pack( 'vC*', count( $terms ), ...$posts, ...$many ) . $blocks . $postings . implode( "\n", array_keys( $terms ) ) . "\n" . implode( "\n", $forms ) );
	}
}
