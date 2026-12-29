<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use FastSiteSearch\Indexing\Domain\Draft;
use FastSiteSearch\Indexing\Domain\Entry;
use FastSiteSearch\Language\Domain\Stemmer;
use FastSiteSearch\Shared\Infrastructure\Database;

/**
 * Collects postings in memory by term. Each time that enough have come together they are saved, cut into slices of the
 * alphabet. When all posts are read, one slice after the other is put together from every save and written to its final
 * place, so that the database only ever adds rows at the end of a table.
 */
final class WpdbDraft implements Draft {

	/** Bytes of memory, about, before a save. */
	private const int FULL = 16_000_000;

	/** Bytes of memory, about, to put one slice together. */
	private const int SLICE = 4_000_000;

	/** What a term takes besides its postings. */
	private const int TERM = 100;

	/** Bytes in one row. As hexadecimal digits they still fit in a statement that every server accepts. */
	private const int ROW = 100_000;

	/** The slices from this number on are not of terms but of the places in NearbyWords, which come out of the terms. */
	private const int PLACES       = 1000;
	private const int PLACE_SLICES = 64;

	/** Not a slice, but where the alphabet is cut. */
	private const int CUTS = 65535;

	private ?Catalog $catalog = null;

	/** @var array<int|string, string> By term, since the last save. */
	private array $postings = array();

	/** @var list<list<int|string>> Of the table with posts, since the last save. */
	private array $rows = array();

	private int $size = 0;

	public function __construct(
		private readonly Database $db,
		private readonly Tables $tables,
		private readonly IndexTransaction $transaction,
		private readonly Stemmer $stemmer,
	) {}

	public function last_post(): int {
		return (int) $this->db->value( 'SELECT MAX( post_id ) FROM %i', array( $this->tables->posts ) );
	}

	public function add( Entry $entry ): void {
		$this->catalog ??= new Catalog( $this->db, $this->tables );

		$packed       = PackedEntry::of( $entry, $this->catalog );
		$row          = $packed->row();
		$this->rows[] = $row;
		$this->size  += self::TERM * count( $row ) + strlen( implode( '', $row ) );
		$this->catalog->count( $packed->kind, $packed->lengths, 1 );

		foreach ( $packed->postings as $term => $postings ) {
			if ( isset( $this->postings[ $term ] ) ) {
				$this->postings[ $term ] .= $postings;
			} else {
				$this->postings[ $term ] = $postings;
				$this->size             += self::TERM;
			}

			$this->size += strlen( $postings );
		}
	}

	public function is_full(): bool {
		return $this->size >= self::FULL;
	}

	public function save( int $expected ): void {
		if ( ! $this->rows ) {
			return;
		}

		ksort( $this->postings, SORT_STRING );

		( $this->transaction )(
			function () use ( $expected ): void {
				$cuts = $this->cuts() ?? $this->cut( $expected / count( $this->rows ) );

				$this->write( $this->by_slice( $this->postings, $cuts ), $this->rows[0][0] );
				PackedEntry::save( $this->rows, $this->db, $this->tables->posts );
				$this->catalog->save();
			}
		);

		$this->postings = array();
		$this->rows     = array();
		$this->size     = 0;
	}

	public function sort_next(): bool {
		$slice = $this->db->value( 'SELECT MIN( slice ) FROM %i WHERE slice < %d', array( $this->tables->drafts, self::CUTS ) );

		if ( $slice === null ) {
			$this->db->run( 'TRUNCATE TABLE %i', array( $this->tables->drafts ) );
			return false;
		}

		( $this->transaction )(
			function () use ( $slice ): void {
				$contents = $this->db->column( 'SELECT content FROM %i WHERE slice = %d ORDER BY source, part', array( $this->tables->drafts, (int) $slice ) );

				if ( (int) $slice < self::PLACES ) {
					$this->finish_terms( (int) $slice, $contents );
				} else {
					$this->finish_places( $contents );
				}

				$this->db->run( 'DELETE FROM %i WHERE slice = %d', array( $this->tables->drafts, (int) $slice ) );
			}
		);

		return true;
	}

	/**
	 * @return list<string>|null The first term of each slice but the first one.
	 */
	private function cuts(): ?array {
		$cuts = $this->db->value( 'SELECT content FROM %i WHERE slice = %d', array( $this->tables->drafts, self::CUTS ) );

		return match ( $cuts ) {
			null    => null,
			''      => array(),
			default => explode( ' ', $cuts ),
		};
	}

	/**
	 * Cuts the alphabet so that every slice will be about as large, going by the first posts.
	 *
	 * @param float $times How many times more posts there will be.
	 *
	 * @return list<string>
	 */
	private function cut( float $times ): array {
		$sizes = array_map( fn ( string $postings ) => self::TERM + strlen( $postings ), $this->postings );
		$total = array_sum( $sizes );
		$slice = $total / min( self::PLACES - 1, max( 1, ceil( $total * $times / self::SLICE ) ) );
		$cuts  = array();
		$size  = 0;

		foreach ( $sizes as $term => $of_term ) {
			if ( $size >= $slice && count( $cuts ) < self::PLACES - 2 ) {
				$cuts[] = (string) $term;
				$size   = 0;
			}

			$size += $of_term;
		}

		$this->write( array( array( self::CUTS, implode( ' ', $cuts ) ) ), 0 );

		return $cuts;
	}

	/**
	 * @param array<int|string, string> $postings In the order of the terms.
	 * @param list<string>              $cuts
	 *
	 * @return iterable<array{int, string}> Slices and pieces of their content.
	 */
	private function by_slice( array $postings, array $cuts ): iterable {
		$slice = 0;

		foreach ( $postings as $term => $of_term ) {
			while ( isset( $cuts[ $slice ] ) && strcmp( (string) $term, $cuts[ $slice ] ) >= 0 ) {
				++$slice;
			}

			foreach ( str_split( $of_term, self::ROW - self::ROW % PackedEntry::BYTES ) as $some ) {
				yield array( $slice, pack( 'vV', strlen( (string) $term ), strlen( $some ) ) . $term . $some );
			}
		}
	}

	/**
	 * @param iterable<array{int, string}> $pieces Of content, by slice.
	 * @param int                          $source Goes up from one write to the next, for the same slice.
	 */
	private function write( iterable $pieces, int $source ): void {
		$rows = function () use ( $pieces, $source ) {
			$contents = array();
			$parts    = array();

			foreach ( $pieces as [ $slice, $piece ] ) {
				$contents[ $slice ] = ( $contents[ $slice ] ?? '' ) . $piece;

				if ( strlen( $contents[ $slice ] ) >= self::ROW ) {
					$parts[ $slice ] = ( $parts[ $slice ] ?? 0 ) + 1;
					yield array( $slice, $source, $parts[ $slice ], bin2hex( $contents[ $slice ] ) );
					unset( $contents[ $slice ] );
				}
			}

			ksort( $contents );

			foreach ( $contents as $slice => $content ) {
				yield array( $slice, $source, 1 + ( $parts[ $slice ] ?? 0 ), bin2hex( $content ) );
			}
		};

		$this->db->insert( 'INSERT INTO %i (slice, source, part, content)', array( $this->tables->drafts ), '(%d,%d,%d,UNHEX(%s))', $rows() );
	}

	/**
	 * @param list<string> $contents
	 */
	private function finish_terms( int $slice, array $contents ): void {
		$postings = array();

		foreach ( $contents as $content ) {
			for ( $at = 0, $end = strlen( $content ); $at < $end; ) {
				$sizes = unpack( 'vterm/Vpostings', $content, $at );
				$term  = substr( $content, $at + 6, $sizes['term'] );
				$at   += 6 + $sizes['term'];

				$postings[ $term ] = ( $postings[ $term ] ?? '' ) . substr( $content, $at, $sizes['postings'] );
				$at               += $sizes['postings'];
			}
		}

		ksort( $postings, SORT_STRING );

		$terms = function () use ( $postings ) {
			foreach ( $postings as $term => $of_term ) {
				yield array( (string) $term, $this->stemmer->stem( (string) $term ), self::count_posts( $of_term ) );
			}
		};

		$places = function () use ( $postings ) {
			foreach ( array_keys( $postings ) as $term ) {
				foreach ( NearbyWords::places( (string) $term ) as $place ) {
					yield array( self::PLACES + $place % self::PLACE_SLICES, "$place $term\n" );
				}
			}
		};

		$this->db->insert( 'INSERT INTO %i (term, stem, posts)', array( $this->tables->terms ), '(%s,%s,%d)', $terms() );
		( new Blocks( $this->db, $this->tables->postings ) )->add( $postings );
		$this->write( $places(), $slice );
	}

	/**
	 * @param list<string> $contents
	 */
	private function finish_places( array $contents ): void {
		$places = array();

		foreach ( $contents as $content ) {
			foreach ( explode( "\n", rtrim( $content, "\n" ) ) as $line ) {
				[ $place, $term ] = explode( ' ', $line, 2 );
				$places[ $place ] = isset( $places[ $place ] ) ? "{$places[ $place ]} $term" : $term;
			}
		}

		ksort( $places );
		( new NearbyWords( $this->db, $this->tables->nearby ) )->save( $places );
	}

	private static function count_posts( string $postings ): int {
		// Most terms are in one field of one post.
		if ( strlen( $postings ) === PackedEntry::BYTES ) {
			return 1;
		}

		$posts = 0;
		$last  = 0;

		foreach ( str_split( $postings, PackedEntry::BYTES ) as $posting ) {
			$post_id = unpack( 'V', $posting )[1];
			$posts  += $post_id === $last ? 0 : 1;
			$last    = $post_id;
		}

		return $posts;
	}
}
