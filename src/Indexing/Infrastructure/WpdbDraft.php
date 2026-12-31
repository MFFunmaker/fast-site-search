<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Domain\Draft;
use IkesFastSiteSearch\Indexing\Domain\Entry;
use IkesFastSiteSearch\Language\Domain\Stemmer;
use IkesFastSiteSearch\Shared\Infrastructure\Cache;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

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

	/** Not a slice, but how far reading and sorting have gone and where the alphabet is cut. */
	private const int SORTED = 65533;
	private const int CURSOR = 65534;
	private const int CUTS   = 65535;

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
		$saved  = (int) $this->db->value( 'SELECT MAX( post_id ) FROM %i', array( $this->tables->posts ) );
		$cursor = (int) $this->db->value( 'SELECT content FROM %i WHERE slice = %d', array( $this->tables->drafts, self::CURSOR ) );

		return max( $saved, $cursor );
	}

	public function add( Entry $entry ): void {
		$this->catalog ??= new Catalog( $this->db, $this->tables );

		$packed       = PackedEntry::of( $entry, $this->catalog );
		$row          = $packed->row();
		$this->rows[] = $row;
		$this->size  += 631 + strlen( (string) $row[3] ) + strlen( (string) $row[4] ) + strlen( (string) $row[5] );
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

	public function save( int $expected, int $last_post = 0 ): void {
		$highest_row = $this->rows ? max( array_column( $this->rows, 0 ) ) : 0;

		if ( ! $this->rows && $last_post <= 0 ) {
			return;
		}

		if ( $this->postings ) {
			ksort( $this->postings, SORT_STRING );
		}

		( $this->transaction )(
			function () use ( $expected, $last_post, $highest_row ): void {
				if ( $this->postings ) {
					$cuts = $this->cuts() ?? $this->cut( max( 1.0, $expected / count( $this->rows ) ) );

					$this->write( $this->by_slice( $this->postings, $cuts ), $this->rows[0][0] );
				}

				if ( $this->rows ) {
					PackedEntry::save( $this->rows, $this->db, $this->tables->posts );
					$this->catalog->save();
				}

				if ( $last_post > $highest_row ) {
					$this->db->run(
						'INSERT INTO %i (slice, source, part, content) VALUES (%d, 0, 1, %s) ON DUPLICATE KEY UPDATE content = VALUES( content )',
						array( $this->tables->drafts, self::CURSOR, (string) $last_post )
					);
				}
			}
		);

		$this->postings = array();
		$this->rows     = array();
		$this->size     = 0;
	}

	public function sort_next(): bool {
		$last  = $this->db->value( 'SELECT content FROM %i WHERE slice = %d', array( $this->tables->drafts, self::SORTED ) );
		$slice = $last === null
			? $this->db->value( 'SELECT MIN( slice ) FROM %i WHERE slice < %d', array( $this->tables->drafts, self::SORTED ) )
			: $this->db->value( 'SELECT MIN( slice ) FROM %i WHERE slice > %d AND slice < %d', array( $this->tables->drafts, (int) $last, self::SORTED ) );

		if ( $slice === null ) {
			$this->db->run( 'TRUNCATE TABLE %i', array( $this->tables->drafts ) );
			$this->tables->finish_indexes();
			Cache::bump_index();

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

				$this->db->run(
					'INSERT INTO %i (slice, source, part, content) VALUES (%d, 0, 1, %s) ON DUPLICATE KEY UPDATE content = VALUES( content )',
					array( $this->tables->drafts, self::SORTED, (string) (int) $slice )
				);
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
					yield array( $slice, $source, $parts[ $slice ], $contents[ $slice ] );
					unset( $contents[ $slice ] );
				}
			}

			ksort( $contents );

			foreach ( $contents as $slice => $content ) {
				yield array( $slice, $source, 1 + ( $parts[ $slice ] ?? 0 ), $content );
			}
		};

		$this->db->insert( 'INSERT INTO %i (slice, source, part, content)', array( $this->tables->drafts ), '(%d,%d,%d,%b)', $rows() );
	}

	/**
	 * @param list<string> $contents
	 */
	private function finish_terms( int $slice, array $contents ): void {
		$postings = array();

		foreach ( $contents as $i => $content ) {
			for ( $at = 0, $end = strlen( $content ); $at < $end; ) {
				$sizes = unpack( 'vterm/Vpostings', $content, $at );
				$term  = substr( $content, $at + 6, $sizes['term'] );
				$at   += 6 + $sizes['term'];

				$postings[ $term ] = ( $postings[ $term ] ?? '' ) . substr( $content, $at, $sizes['postings'] );
				$at               += $sizes['postings'];
			}

			unset( $contents[ $i ] );
		}

		ksort( $postings, SORT_STRING );

		$next_id  = 1 + (int) $this->db->value( 'SELECT COALESCE( MAX( id ), 0 ) FROM %i', array( $this->tables->terms ) );
		$term_ids = array();

		$terms = function () use ( $postings, &$next_id, &$term_ids ) {
			foreach ( $postings as $term => $of_term ) {
				$word              = (string) $term;
				$id                = $next_id++;
				$term_ids[ $word ] = $id;
				$prefix            = mb_substr( $word, 0, 2 );

				yield array( $id, $word, $this->stemmer->stem( $word ), $prefix, self::count_posts( $of_term ) );
			}
		};

		$this->db->insert( 'INSERT INTO %i (id, term, stem, prefix, posts)', array( $this->tables->terms ), '(%d,%s,%s,%s,%d)', $terms() );

		$by_term_id = function () use ( $postings, $term_ids ) {
			foreach ( $postings as $term => $of_term ) {
				yield $term_ids[ (string) $term ] => $of_term;
			}
		};

		( new Blocks( $this->db, $this->tables->postings ) )->add( $by_term_id() );

		// Range-partition places by high bits so finish_places() appends strictly monotonically to _nearby's PRIMARY KEY.
		$places = function () use ( $term_ids ) {
			foreach ( $term_ids as $word => $id ) {
				$buckets = NearbyWords::places( $word );

				if ( ! $buckets ) {
					continue;
				}

				$packed = NearbyWords::encode( $id, $word );

				foreach ( $buckets as $place ) {
					yield array( self::PLACES + intdiv( $place * self::PLACE_SLICES, NearbyWords::PLACES ), pack( 'VV', $place, $packed ) );
				}
			}
		};

		$this->write( $places(), $slice );
	}

	/**
	 * @param list<string> $contents
	 */
	private function finish_places( array $contents ): void {
		$places = array();

		foreach ( $contents as $i => $content ) {
			if ( $content !== '' ) {
				$ints = unpack( 'V*', $content );

				for ( $at = 1, $end = count( $ints ); $at < $end; $at += 2 ) {
					$places[ $ints[ $at ] ][ $ints[ $at + 1 ] ] = true;
				}
			}

			unset( $contents[ $i ] );
		}

		ksort( $places, SORT_NUMERIC );
		$packed = array();

		foreach ( $places as $place => $entries ) {
			$packed[ $place ] = pack( 'V*', ...array_keys( $entries ) );
		}

		( new NearbyWords( $this->db, $this->tables->nearby ) )->add( $packed );
	}

	private static function count_posts( string $postings ): int {
		$length = strlen( $postings );

		// Most terms are in one field of one post.
		if ( $length === PackedEntry::BYTES ) {
			return 1;
		}

		$posts = 0;
		$last  = '';

		for ( $at = 0; $at < $length; $at += PackedEntry::BYTES ) {
			$post_id = substr( $postings, $at, 4 );

			if ( $post_id !== $last ) {
				++$posts;
				$last = $post_id;
			}
		}

		return $posts;
	}
}
