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

	/** Bytes of memory, about, to put one slice together. */
	private const int SLICE = 4_000_000;

	/** What a term takes besides its postings. */
	private const int TERM = 100;

	/** Bytes in one row. As hexadecimal digits they still fit in a statement that every server accepts. */
	private const int ROW = 100_000;

	/**
	 * Terms are in slices with a multiple of this number, and between two of them is room for the pieces of one that has become too
	 * large, and for the pieces of these. They are sorted from the last one to the first. So when a stem comes before its other
	 * forms, as nearly all do, these are known when its slice is sorted. They wait in the slice with its number and FORMS. The
	 * slices before the terms are of words with so many letters, for WordLists. They come out of the terms too.
	 */
	private const int TERMS = 1000;
	private const int FORMS = 10_000_000;

	/** So many slices there are of terms at most, before the too large ones are cut again. */
	private const int MOST_SLICES = 1000;

	/** So many times larger than it should be a slice may become. */
	private const float TOO_LARGE = 1.5;

	/** So many rows of a slice that is too large get their new places at once. */
	private const int MOVED = 20;

	/** At most so many rows show where to cut. Each takes about a millisecond to read. */
	private const int SAMPLES = 400;

	/** Steps of these lengths never fall into the rhythm of anything else, nor into that of each other. */
	private const float UNEVEN      = 0.754878;
	private const float ALSO_UNEVEN = 0.569840;

	/** Not a slice, but how far reading and sorting have gone and where the alphabet is cut. */
	private const int SORTED = 20_000_001;
	private const int CURSOR = 20_000_002;
	private const int CUTS   = 20_000_003;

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
		private readonly int $slice = self::SLICE,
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

	public function size(): int {
		return $this->size;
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
					$this->note( self::CURSOR, (string) $last_post );
				}
			}
		);

		$this->postings      = array();
		$this->public_counts = array();
		$this->rows          = array();
		$this->size          = 0;
	}

	public function sort_next(): bool {
		$last = $this->noted( self::SORTED );

		// Before the first one is sorted, because then no forms wait for a slice yet.
		if ( $last === null && $this->cut_next() ) {
			return true;
		}

		$last ??= self::FORMS;
		$slice = (int) $this->db->value( 'SELECT MAX( slice ) FROM %i WHERE slice < %d', array( $this->tables->drafts, $last ) );
		$forms = (int) $this->db->value( 'SELECT MAX( slice ) FROM %i WHERE slice > %d AND slice < %d', array( $this->tables->drafts, self::FORMS, self::FORMS + (int) $last ) );
		// When a slice was cut again, one of its pieces can be without any terms, and the forms of a stem wait there nevertheless.
		$slice = max( $slice, $forms - self::FORMS );

		if ( $slice <= 0 ) {
			$this->db->run( 'TRUNCATE TABLE %i', array( $this->tables->drafts ) );

			return false;
		}

		( $this->transaction )(
			function () use ( $slice ): void {
				$contents = $this->contents( $slice );

				if ( $slice >= self::TERMS ) {
					$this->finish_terms( $slice, $contents );
				} else {
					// Their sources are the slices of the alphabet, so they are in its order.
					$this->words->add( $slice, explode( "\n", rtrim( implode( '', $contents ), "\n" ) ) );
				}

				$this->note( self::SORTED, (string) $slice );
			}
		);

		return true;
	}

	/**
	 * How large the slices become depends on what the first posts were like. When these are in another alphabet than the rest, or
	 * only a few of them fitted into the memory, nearly all can be in one slice. That one is cut again, and so is a piece of it that
	 * has still become too large.
	 *
	 * @return bool Whether there was anything to do.
	 */
	private function cut_next(): bool {
		$cuts   = $this->cuts() ?? array();
		$slices = $this->db->rows( 'SELECT slice, SUM( bytes ) AS bytes FROM %i WHERE slice >= %d AND slice < %d GROUP BY slice', array( $this->tables->drafts, self::TERMS, self::FORMS ) );

		foreach ( $slices as $row ) {
			$slice    = (int) $row['slice'];
			$is_begun = ! isset( $cuts[ $slice ] );

			if ( $is_begun || ( (int) $row['bytes'] > $this->slice * self::TOO_LARGE && self::room_after( $slice, $cuts ) > 0 ) ) {
				( $this->transaction )( fn () => $this->move( $slice, $is_begun ? $cuts : $this->cut_again( $slice, (int) $row['bytes'], $cuts ) ) );

				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<int, string> $cuts
	 *
	 * @return int How many numbers are free between this slice and the next one.
	 */
	private static function room_after( int $slice, array $cuts ): int {
		$next = ( intdiv( $slice, self::TERMS ) + 1 ) * self::TERMS;

		return min( array( $next, ...array_filter( array_keys( $cuts ), fn ( int $other ) => $other > $slice ) ) ) - $slice - 1;
	}

	/**
	 * @param array<int, string> $cuts
	 *
	 * @return array<int, string> With the pieces of this slice instead of it.
	 */
	private function cut_again( int $slice, int $bytes, array $cuts ): array {
		$room   = self::room_after( $slice, $cuts );
		$pieces = min( $room, (int) ceil( $bytes / $this->slice ) );
		// The rows of one source are in the order of the alphabet, so those with the same part have about the same terms.
		$rows   = $this->db->rows( 'SELECT source, part, bytes FROM %i WHERE slice = %d ORDER BY part, source', array( $this->tables->drafts, $slice ) );
		$every  = (int) ceil( count( $rows ) / self::SAMPLES );
		$points = array();

		// One of so many rows shows well enough how many bytes there are up to which term. But not always the same one of them: small
		// and large sources can take turns, for example when each process saves twice.
		foreach ( array_chunk( $rows, $every ) as $i => $some ) {
			$row  = $some[ (int) ( count( $some ) * fmod( $i * self::UNEVEN, 1 ) ) ];
			$step = min( (int) $row['bytes'], $this->slice ) / 16;
			// When all have the same kinds of terms, steps from the start of each would only ever end at the same few places.
			$next = $step * fmod( $i * self::ALSO_UNEVEN, 1 );
			$size = 0;
			$term = '';

			foreach ( $this->terms_in( (string) $this->row( $slice, $row ) ) as $term => $postings ) {
				$size += self::TERM + strlen( $postings );

				if ( $size >= $next ) {
					$points[] = array( $term, $size );
					$size     = 0;
					$next     = $step;
				}
			}

			$points[] = array( $term, $size );
		}

		usort( $points, fn ( array $a, array $b ) => strcmp( $a[0], $b[0] ) );

		$each = array_sum( array_column( $points, 1 ) ) / $pieces;
		$new  = array( $cuts[ $slice ] );
		$size = 0;

		foreach ( $points as [ $term, $of_term ] ) {
			if ( $size >= $each && count( $new ) < $room && strcmp( $term, end( $new ) ) > 0 ) {
				$new[] = $term;
				$size  = 0;
			}

			$size += $of_term;
		}

		unset( $cuts[ $slice ] );

		// Each gets a part of the free numbers. What can't be cut gets the last one, so nobody tries that again.
		foreach ( $new as $i => $term ) {
			$cuts[ $slice + ( count( $new ) === 1 ? $room : 1 + intdiv( $i * $room, count( $new ) ) ) ] = $term;
		}

		ksort( $cuts );
		$this->save_cuts( $cuts );

		return $cuts;
	}

	/**
	 * Moves some rows of a slice to its pieces.
	 *
	 * @param array<int, string> $cuts
	 */
	private function move( int $slice, array $cuts ): void {
		$rows = $this->db->rows( 'SELECT source, part FROM %i WHERE slice = %d ORDER BY source, part LIMIT %d', array( $this->tables->drafts, $slice, self::MOVED ) );

		foreach ( $rows as $row ) {
			// What was one row becomes one in each of these slices, or two if there was a lot of a single term.
			$this->write( $this->by_slice( $this->terms_in( (string) $this->row( $slice, $row ) ), $cuts ), (int) $row['source'], true, 8 * (int) $row['part'] );
			$this->db->run( 'DELETE FROM %i WHERE slice = %d AND source = %d AND part = %d', array( $this->tables->drafts, $slice, $row['source'], $row['part'] ) );
		}
	}

	/**
	 * @param array{source: string, part: string} $row
	 */
	private function row( int $slice, array $row ): ?string {
		return $this->db->value( 'SELECT content FROM %i WHERE slice = %d AND source = %d AND part = %d', array( $this->tables->drafts, $slice, $row['source'], $row['part'] ) );
	}

	private function note( int $what, string $content ): void {
		$this->db->run(
			'INSERT INTO %i (slice, source, part, bytes, content) VALUES (%d, 0, 1, 0, %s) ON DUPLICATE KEY UPDATE content = VALUES( content )',
			array( $this->tables->drafts, $what, $content )
		);
	}

	private function noted( int $what ): ?string {
		return $this->db->value( 'SELECT content FROM %i WHERE slice = %d', array( $this->tables->drafts, $what ) );
	}

	/**
	 * @return list<string>
	 */
	private function contents( int $slice ): array {
		return $this->db->column( 'SELECT content FROM %i WHERE slice = %d ORDER BY source, part', array( $this->tables->drafts, $slice ) );
	}

	/**
	 * @return array<int, string>|null The first term of each slice, by its number and in their order. For the first slice it is empty.
	 */
	private function cuts(): ?array {
		$noted = $this->noted( self::CUTS );

		if ( $noted === null ) {
			return null;
		}

		$cuts = array();

		foreach ( explode( "\n", $noted ) as $line ) {
			[ $slice, $term ]     = explode( ' ', $line, 2 );
			$cuts[ (int) $slice ] = $term;
		}

		return $cuts;
	}

	/**
	 * @param array<int, string> $cuts
	 */
	private function save_cuts( array $cuts ): void {
		$this->note( self::CUTS, implode( "\n", array_map( fn ( int $slice, string $term ) => "$slice $term", array_keys( $cuts ), $cuts ) ) );
	}

	/**
	 * Cuts the alphabet so that every slice will be about as large, going by the first posts.
	 *
	 * @param float $times How many times more posts there will be.
	 *
	 * @return array<int, string> As from cuts().
	 */
	private function cut( float $times ): array {
		$sizes = array_map( fn ( string $postings ) => self::TERM + strlen( $postings ), $this->postings );
		$total = array_sum( $sizes );
		$slice = $total / min( self::MOST_SLICES - 1, max( 1, ceil( $total * $times / $this->slice ) ) );
		$cuts  = array( self::TERMS => '' );
		$size  = 0;

		foreach ( $sizes as $term => $of_term ) {
			if ( $size >= $slice && count( $cuts ) < self::MOST_SLICES - 1 ) {
				$cuts[ self::TERMS * ( 1 + count( $cuts ) ) ] = (string) $term;
				$size = 0;
			}

			$size += $of_term;
		}

		$this->save_cuts( $cuts );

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
	 * @param iterable<int|string, string> $postings In the order of the terms.
	 * @param array<int, string>           $cuts
	 *
	 * @return iterable<array{int, string, int}> Slices, pieces of their content, and about how much memory each will take.
	 */
	private function by_slice( iterable $postings, array $cuts ): iterable {
		$slices = array_keys( $cuts );
		$firsts = array_values( $cuts );
		$at     = 0;

		foreach ( $postings as $term => $of_term ) {
			while ( isset( $firsts[ $at + 1 ] ) && strcmp( (string) $term, $firsts[ $at + 1 ] ) >= 0 ) {
				++$at;
			}

			foreach ( str_split( $of_term, self::ROW - self::ROW % PackedEntry::BYTES ) as $some ) {
				yield array( $slices[ $at ], pack( 'vV', strlen( (string) $term ), strlen( $some ) ) . $term . $some, self::TERM + strlen( $some ) );
			}
		}
	}

	/**
	 * @param iterable<array{int, string, 2?: int}> $pieces   Of content, by slice.
	 * @param int                                   $source   Goes up from one write to the next, for the same slice.
	 * @param bool                                  $compress Prefix chunks with '1' (deflated) or '0' (raw) to cut draft table I/O.
	 * @param int                                   $part     The number of the first row in each slice.
	 */
	private function write( iterable $pieces, int $source, bool $compress = false, int $part = 1 ): void {
		$encode = static function ( string $blob ) use ( $compress ): string {
			if ( ! $compress ) {
				return $blob;
			}

			$deflated = function_exists( 'gzdeflate' ) ? gzdeflate( $blob, 1 ) : false;

			return $deflated !== false ? "1$deflated" : "0$blob";
		};

		$rows = function () use ( $pieces, $source, $encode, $part ) {
			$contents = array();
			$bytes    = array();
			$parts    = array();

			foreach ( $pieces as $piece ) {
				$slice              = $piece[0];
				$contents[ $slice ] = ( $contents[ $slice ] ?? '' ) . $piece[1];
				$bytes[ $slice ]    = ( $bytes[ $slice ] ?? 0 ) + ( $piece[2] ?? 0 );

				if ( strlen( $contents[ $slice ] ) >= self::ROW ) {
					$parts[ $slice ] ??= $part;
					yield array( $slice, $source, $parts[ $slice ]++, $bytes[ $slice ], $encode( $contents[ $slice ] ) );
					unset( $contents[ $slice ], $bytes[ $slice ] );
				}
			}

			ksort( $contents );

			foreach ( $contents as $slice => $content ) {
				yield array( $slice, $source, $parts[ $slice ] ?? $part, $bytes[ $slice ], $encode( $content ) );
			}
		};

		$this->db->insert( 'INSERT INTO %i (slice, source, part, bytes, content)', array( $this->tables->drafts ), '(%d,%d,%d,%d,%b)', $rows() );
	}

	/**
	 * @param string $row What write() has made of some terms.
	 *
	 * @return iterable<string, string> Terms and some of their postings. A term can be there twice.
	 */
	private function terms_in( string $row ): iterable {
		if ( $row === '' ) {
			return;
		}

		if ( $row[0] === '1' ) {
			if ( ! function_exists( 'gzinflate' ) ) {
				throw new DamagedIndex( 'This server needs the PHP extension "zlib" to read compressed draft slices.' );
			}

			$content = @gzinflate( substr( $row, 1 ), 4_000_000 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Checked immediately below.

			if ( $content === false ) {
				throw new DamagedIndex( 'A draft slice of the index is damaged.' );
			}
		} elseif ( $row[0] === '0' ) {
			$content = substr( $row, 1 );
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

			yield $term => substr( $content, $at, $postings_len );

			$at += $postings_len;
		}
	}

	/**
	 * @param list<string> $contents
	 */
	private function finish_terms( int $slice, array $contents ): void {
		$postings = array();

		foreach ( $contents as $i => $row ) {
			foreach ( $this->terms_in( $row ) as $term => $some ) {
				$postings[ $term ] = ( $postings[ $term ] ?? '' ) . $some;
			}

			unset( $contents[ $i ] );
		}

		$cuts   = $this->cuts() ?? array();
		$slices = array_keys( $cuts );
		$lowest = $cuts[ $slice ] ?? '';
		$end    = $cuts[ $slices[ 1 + (int) array_search( $slice, $slices, true ) ] ?? 0 ] ?? null;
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
				$before[] = array( self::FORMS + self::slice_of( $stem, $cuts ), "$stem $form\n" );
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
	 * @param array<int, string> $cuts
	 *
	 * @return int The number of the slice that a term belongs in.
	 */
	private static function slice_of( string $term, array $cuts ): int {
		$slices = array_keys( $cuts );
		$low    = 0;
		$high   = count( $slices ) - 1;

		while ( $low < $high ) {
			$middle = ( $low + $high + 1 ) >> 1;

			if ( strcmp( $cuts[ $slices[ $middle ] ], $term ) <= 0 ) {
				$low = $middle;
			} else {
				$high = $middle - 1;
			}
		}

		return $slices[ $low ];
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
