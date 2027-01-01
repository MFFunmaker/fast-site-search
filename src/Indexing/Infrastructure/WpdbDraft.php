<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Domain\DamagedIndex;
use IkesFastSiteSearch\Indexing\Domain\Draft;
use IkesFastSiteSearch\Indexing\Domain\Entry;
use IkesFastSiteSearch\Language\Domain\Stemmer;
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

	/**
	 * Terms are in the slices from this number on, and these are sorted from the last one to the first. So when a stem comes before
	 * its other forms, as nearly all do, these are known when its slice is sorted. They wait in the slice with its number and FORMS.
	 * The slices before the terms are of words with so many letters, for WordLists. They come out of the terms too.
	 */
	private const int TERMS = 100;
	private const int FORMS = 2000;

	/** So many slices there are of terms at most. */
	private const int MOST_SLICES = 1000;

	/** Not a slice, but how far reading and sorting have gone and where the alphabet is cut. */
	private const int SORTED = 65533;
	private const int CURSOR = 65534;
	private const int CUTS   = 65535;

	private ?Catalog $catalog = null;

	/** Null until the first posts are saved. */
	private ?CommonWords $common = null;

	private readonly WordLists $words;

	/** @var array<int|string, string> By term, since the last save. */
	private array $postings = array();

	/** @var array<int|string, int> Public post counts per term, collected while CommonWords has not yet been chosen. */
	private array $public_counts = array();

	/** @var list<list<int|string>> Of the table with posts, since the last save. */
	private array $rows = array();

	private int $size = 0;

	public function __construct(
		private readonly Database $db,
		private readonly Tables $tables,
		private readonly IndexTransaction $transaction,
		private readonly Stemmer $stemmer,
	) {
		$this->words = new WordLists( $db, $tables->words );
	}

	public function last_post(): int {
		$saved  = (int) $this->db->value( 'SELECT MAX( post_id ) FROM %i', array( $this->tables->posts ) );
		$cursor = (int) $this->db->value( 'SELECT content FROM %i WHERE slice = %d', array( $this->tables->drafts, self::CURSOR ) );

		return max( $saved, $cursor );
	}

	public function add( Entry $entry ): void {
		if ( $this->catalog === null ) {
			$this->catalog = new Catalog( $this->db, $this->tables );
			$this->common  = $this->words->common();
		}

		$packed       = PackedEntry::of( $entry, $this->catalog );
		$row          = $packed->row( $this->common ?? CommonWords::of( array() ) );
		$this->rows[] = $row;
		$this->size  += 631 + strlen( $row[3] ) + strlen( $row[4] );
		$this->catalog->count( $packed->kind, $packed->lengths, 1 );

		foreach ( $packed->postings as $term => $postings ) {
			if ( isset( $this->postings[ $term ] ) ) {
				$this->postings[ $term ] .= $postings;
			} else {
				$this->postings[ $term ] = $postings;
				$this->size             += self::TERM;
			}

			if ( $this->common === null && ! $entry->is_members_only ) {
				$this->public_counts[ $term ] = ( $this->public_counts[ $term ] ?? 0 ) + 1;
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

					$this->write( $this->by_slice( $this->postings, $cuts ), $this->rows[0][0], true );
				}

				if ( $this->rows ) {
					if ( $this->common === null ) {
						$common = $this->most_common();

						// Wait until at least one batch has enough public posts so an early timeout does not freeze an empty list.
						// Rows saved before then have 0 common-word references and unpack identically under any future list.
						if ( ! $common->is_empty() ) {
							$this->rows = array_map( fn ( array $row ) => PackedEntry::row_with( $common, $row, CommonWords::of( array() ) ), $this->rows );
							$this->words->save_common( $common );
							$this->common = $common;
						}
					}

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

		$this->postings      = array();
		$this->public_counts = array();
		$this->rows          = array();
		$this->size          = 0;
	}

	public function sort_next(): bool {
		$last  = $this->db->value( 'SELECT content FROM %i WHERE slice = %d', array( $this->tables->drafts, self::SORTED ) );
		$slice = $this->db->value( 'SELECT MAX( slice ) FROM %i WHERE slice < %d', array( $this->tables->drafts, $last ?? self::FORMS ) );

		if ( $slice === null ) {
			$this->db->run( 'TRUNCATE TABLE %i', array( $this->tables->drafts ) );

			return false;
		}

		( $this->transaction )(
			function () use ( $slice ): void {
				$contents = $this->contents( (int) $slice );

				if ( (int) $slice >= self::TERMS ) {
					$this->finish_terms( (int) $slice, $contents );
				} else {
					// Their sources are the slices of the alphabet, so they are in its order.
					$this->words->add( (int) $slice, explode( "\n", rtrim( implode( '', $contents ), "\n" ) ) );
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
	 * @return list<string>
	 */
	private function contents( int $slice ): array {
		return $this->db->column( 'SELECT content FROM %i WHERE slice = %d ORDER BY source, part', array( $this->tables->drafts, $slice ) );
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
		$slice = $total / min( self::MOST_SLICES - 1, max( 1, ceil( $total * $times / self::SLICE ) ) );
		$cuts  = array();
		$size  = 0;

		foreach ( $sizes as $term => $of_term ) {
			if ( $size >= $slice && count( $cuts ) < self::MOST_SLICES - 2 ) {
				$cuts[] = (string) $term;
				$size   = 0;
			}

			$size += $of_term;
		}

		$this->write( array( array( self::CUTS, implode( ' ', $cuts ) ) ), 0 );

		return $cuts;
	}

	/**
	 * @return CommonWords Of the public posts since the last save.
	 */
	private function most_common(): CommonWords {
		$counts = array_filter( $this->public_counts, static fn ( int $count ) => $count >= CommonWords::LEAST_POSTS );
		arsort( $counts, SORT_NUMERIC );

		return CommonWords::of( array_map( strval( ... ), array_slice( array_keys( $counts ), 0, CommonWords::MOST ) ) );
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
				yield array( self::TERMS + $slice, pack( 'vV', strlen( (string) $term ), strlen( $some ) ) . $term . $some );
			}
		}
	}

	/**
	 * @param iterable<array{int, string}> $pieces   Of content, by slice.
	 * @param int                          $source   Goes up from one write to the next, for the same slice.
	 * @param bool                         $compress Prefix chunks with '1' (deflated) or '0' (raw) to cut draft table I/O.
	 */
	private function write( iterable $pieces, int $source, bool $compress = false ): void {
		$encode = static function ( string $blob ) use ( $compress ): string {
			if ( ! $compress ) {
				return $blob;
			}

			$deflated = function_exists( 'gzdeflate' ) ? gzdeflate( $blob, 1 ) : false;

			return $deflated !== false ? "1$deflated" : "0$blob";
		};

		$rows = function () use ( $pieces, $source, $encode ) {
			$contents = array();
			$parts    = array();

			foreach ( $pieces as [ $slice, $piece ] ) {
				$contents[ $slice ] = ( $contents[ $slice ] ?? '' ) . $piece;

				if ( strlen( $contents[ $slice ] ) >= self::ROW ) {
					$parts[ $slice ] = ( $parts[ $slice ] ?? 0 ) + 1;
					yield array( $slice, $source, $parts[ $slice ], $encode( $contents[ $slice ] ) );
					unset( $contents[ $slice ] );
				}
			}

			ksort( $contents );

			foreach ( $contents as $slice => $content ) {
				yield array( $slice, $source, 1 + ( $parts[ $slice ] ?? 0 ), $encode( $content ) );
			}
		};

		$this->db->insert( 'INSERT INTO %i (slice, source, part, content)', array( $this->tables->drafts ), '(%d,%d,%d,%b)', $rows() );
	}

	/**
	 * @param list<string> $contents
	 */
	private function finish_terms( int $slice, array $contents ): void {
		$postings = array();

		foreach ( $contents as $i => $raw ) {
			if ( $raw === '' ) {
				unset( $contents[ $i ] );
				continue;
			}

			if ( $raw[0] === '1' ) {
				if ( ! function_exists( 'gzinflate' ) ) {
					throw new DamagedIndex( 'This server needs the PHP extension "zlib" to read compressed draft slices.' );
				}

				$content = @gzinflate( substr( $raw, 1 ), 4_000_000 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Checked immediately below.

				if ( $content === false ) {
					throw new DamagedIndex( 'A draft slice of the index is damaged.' );
				}
			} elseif ( $raw[0] === '0' ) {
				$content = substr( $raw, 1 );
			} else {
				throw new DamagedIndex( 'A draft slice of the index is damaged.' );
			}

			for ( $at = 0, $end = strlen( $content ); $at < $end; ) {
				if ( $at + 6 > $end ) {
					throw new DamagedIndex( 'A draft slice of the index is truncated.' );
				}

				$sizes        = unpack( 'vterm/Vpostings', $content, $at );
				$term_len     = (int) ( $sizes['term'] ?? 0 );
				$postings_len = (int) ( $sizes['postings'] ?? 0 );

				if ( $term_len <= 0 || $postings_len <= 0 || $postings_len % PackedEntry::BYTES !== 0 || $at + 6 + $term_len + $postings_len > $end ) {
					throw new DamagedIndex( 'A draft slice of the index is damaged.' );
				}

				$term = substr( $content, $at + 6, $term_len );
				$at  += 6 + $term_len;

				$postings[ $term ] = ( $postings[ $term ] ?? '' ) . substr( $content, $at, $postings_len );
				$at               += $postings_len;
			}

			unset( $contents[ $i ] );
		}

		$cuts   = $this->cuts() ?? array();
		$lowest = $cuts[ $slice - self::TERMS - 1 ] ?? '';
		$end    = $cuts[ $slice - self::TERMS ] ?? null;
		$forms  = array();
		$before = array();
		$after  = array();

		foreach ( $this->contents( self::FORMS + $slice ) as $content ) {
			foreach ( explode( "\n", rtrim( $content, "\n" ) ) as $line ) {
				[ $stem, $form ]  = explode( ' ', $line, 2 );
				$forms[ $stem ][] = $form;
			}
		}

		foreach ( array_keys( $postings ) as $term ) {
			$stem = $this->stemmer->stem( (string) $term );
			$form = StoredTerm::form( (string) $term, $stem );

			if ( strcmp( $stem, $lowest ) < 0 ) {
				$before[] = array( self::FORMS + self::TERMS + self::slice_of( $stem, $cuts ), "$stem $form\n" );
			} elseif ( $end !== null && strcmp( $stem, $end ) >= 0 ) {
				$after[ $stem ][] = $form;
			} else {
				$forms[ $stem ][] = $form;
			}
		}

		$this->write( $before, $slice );

		$all     = $postings + array_fill_keys( array_keys( $forms ), '' );
		$catalog = new Catalog( $this->db, $this->tables );
		$blocks  = array();
		ksort( $all, SORT_STRING );

		foreach ( $all as $term => $of_term ) {
			$posts = $of_term === '' ? 0 : self::count_posts( $of_term );
			$id    = 0;

			if ( strlen( $of_term ) > TermPage::FEW * PackedEntry::BYTES ) {
				$id            = $catalog->new_term();
				$blocks[ $id ] = $of_term;
				$of_term       = '';
			}

			$all[ $term ] = new StoredTerm( $posts, $id, $of_term, $forms[ $term ] ?? array() );
		}

		$pages = new TermPages( $this->db, $this->tables->terms );
		$pages->add( $all );
		( new Blocks( $this->db, $this->tables->postings ) )->add( $blocks );
		$catalog->save();

		if ( $after ) {
			$pages->change( array_map( strval( ... ), array_keys( $after ) ), fn ( string $stem, StoredTerm $stored ) => $stored->with_forms( array( ...$stored->forms, ...$after[ $stem ] ) ) );
		}

		ksort( $postings, SORT_STRING );

		$words = function () use ( $postings ) {
			foreach ( array_keys( $postings ) as $term ) {
				$length = WordLists::length( (string) $term );

				if ( $length > 0 ) {
					yield array( $length, "$term\n" );
				}
			}
		};

		$this->write( $words(), $slice );
	}

	/**
	 * @param list<string> $cuts
	 *
	 * @return int The slice that a term belongs in, from 0.
	 */
	private static function slice_of( string $term, array $cuts ): int {
		$low  = 0;
		$high = count( $cuts );

		while ( $low < $high ) {
			$middle = ( $low + $high ) >> 1;

			if ( strcmp( $cuts[ $middle ], $term ) <= 0 ) {
				$low = $middle + 1;
			} else {
				$high = $middle;
			}
		}

		return $low;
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
