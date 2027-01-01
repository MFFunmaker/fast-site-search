<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Shared\Infrastructure\Database;

/**
 * Reads where terms occur: those of many terms together, and only the blocks that a search needs.
 */
final class PostingReader {

	/** For so few posts it is quicker to look up the block of each one than to read all blocks of a common term. */
	private const int FEW_POSTS = 16;

	/** So many blocks at most are looked up with one statement. */
	private const int MOST_LOOKUPS = 64;

	/** With so few posts, many blocks of a common term have none of them. */
	private const int SOME_POSTS = 500;

	/** @var array<int, array<int, string>> By term and first post: blocks that follow each other. */
	private array $blocks = array();

	/** @var array<int, array{int, int}> By term: from which post up to which one all its blocks are there. */
	private array $range = array();

	/** @var array<int, array{array<int, mixed>, array<int, string>}> By term: some posts, as keys, and the blocks where they would be. */
	private array $looked_up = array();

	/**
	 * @param Database   $db
	 * @param string     $table
	 * @param IndexCache $cache
	 * @param bool       $retain_postings Whether to keep all that was read, because it will be asked for again and again.
	 */
	public function __construct(
		private readonly Database $db,
		private readonly string $table,
		private readonly IndexCache $cache,
		private readonly bool $retain_postings,
	) {}

	/**
	 * Pre-populates complete block maps for multiple terms from a fused dictionary+postings query in one batched cache write.
	 *
	 * @param array<int, array<int, string>> $blocks_by_term Raw posting blocks keyed by term_id => [first_post => blob].
	 */
	public function prime_many( array $blocks_by_term ): void {
		$to_cache = array();

		foreach ( $blocks_by_term as $term_id => $blocks ) {
			if ( ! $blocks || $this->has( $term_id, 0, PHP_INT_MAX ) ) {
				continue;
			}

			ksort( $blocks, SORT_NUMERIC );
			$this->blocks[ $term_id ] = $blocks;
			$this->range[ $term_id ]  = array( 0, PHP_INT_MAX );
			$to_cache[ $term_id ]     = $blocks;
		}

		if ( $to_cache ) {
			$this->cache->set_postings( $to_cache );
		}
	}

	/**
	 * @param array<int|string, array{int, int}> $terms The number of each, and how many posts it is in.
	 * @param int                                $most
	 *
	 * @return non-empty-list<array{int, int}> See IndexReader.
	 */
	public function parts( array $terms, int $most ): array {
		$posts = array_column( $terms, 1, 0 );
		$parts = array();
		$start = 0;
		$size  = 0;

		if ( array_sum( $posts ) > $most ) {
			$entries   = array();
			$query_ids = array();

			foreach ( $posts as $id => $count ) {
				if ( $this->has( $id, 0, PHP_INT_MAX ) ) {
					foreach ( array_keys( $this->blocks[ $id ] ) as $first ) {
						$entries[] = array( $first, $id );
					}
				} elseif ( $count <= Blocks::MOST_POSTINGS ) {
					// Single-block terms cannot span multiple partitions; avoid scanning _postings for them.
					$entries[] = array( 0, $id );
				} else {
					$query_ids[] = $id;
				}
			}

			if ( $query_ids ) {
				$rows = $this->db->rows( 'SELECT term_id, first_post FROM %i WHERE term_id IN (' . Database::marks( $query_ids, '%d' ) . ') ORDER BY first_post', array( $this->table, ...$query_ids ) );

				foreach ( $rows as $row ) {
					$entries[] = array( (int) $row['first_post'], (int) $row['term_id'] );
				}
			}

			usort( $entries, static fn ( array $a, array $b ): int => $a[0] <=> $b[0] );

			foreach ( $entries as [ $first, $term_id ] ) {
				// There can't be more posts than IDs. So as long as those are few, it doesn't matter how often the terms occur.
				if ( $size >= $most && $first - $start >= $most ) {
					$parts[] = array( $start, $first - 1 );
					$start   = $first;
					$size    = 0;
				}

				$size += min( Blocks::MOST_POSTINGS, $posts[ $term_id ] );
			}
		}

		$parts[] = array( $start, PHP_INT_MAX );

		return $parts;
	}

	/**
	 * @param array<int|string, array{int, int}> $terms The number of each, and how many posts it is in.
	 * @param array<int, mixed>|null             $only  See IndexReader.
	 * @param int                                $first
	 * @param int                                $last
	 */
	public function load( array $terms, ?array $only = null, int $first = 0, int $last = PHP_INT_MAX ): void {
		$missing = array();
		$is_few  = $only !== null && count( $only ) <= self::FEW_POSTS;

		foreach ( $terms as [ $id, $posts ] ) {
			$is_looked_up = $is_few && isset( $this->looked_up[ $id ] ) && ! array_diff_key( $only, $this->looked_up[ $id ][0] );

			if ( ! $is_looked_up && ! $this->has( $id, $first, $last ) ) {
				$missing[ $id ] = $posts;
			}
		}

		if ( $is_few ) {
			$common = array_filter( $missing, fn ( int $posts ) => $posts > Blocks::MOST_POSTINGS );

			if ( $common && count( $common ) * count( $only ) <= self::MOST_LOOKUPS ) {
				// Check persistent cache before issuing point-lookup SQL.
				foreach ( $this->cache->get_postings( array_keys( $common ) ) as $id => $blocks ) {
					$this->blocks[ $id ] = $blocks;
					$this->range[ $id ]  = array( 0, PHP_INT_MAX );
					unset( $common[ $id ], $missing[ $id ] );
				}

				if ( $common ) {
					$this->look_up( array_keys( $common ), $only );
					$missing = array_diff_key( $missing, $common );
				}
			}
		}

		if ( $missing ) {
			$this->read( array_keys( $missing ), $first, $last );
		}
	}

	/**
	 * @param array<int|string, array{int, int}> $terms The number of each, and how many posts it is in.
	 * @param array<int, mixed>|null             $only  See IndexReader.
	 * @param int                                $first
	 * @param int                                $last
	 *
	 * @return iterable<int|string, array{int, array<int, int>, array<int, int>|null, array<int, int>}> See IndexReader.
	 */
	public function of( array $terms, ?array $only = null, int $first = 0, int $last = PHP_INT_MAX ): iterable {
		$this->load( $terms, $only, $first, $last );
		$posts = null;

		if ( $only !== null && count( $only ) <= self::SOME_POSTS ) {
			$posts = array_keys( $only );
			sort( $posts );
		}

		foreach ( $terms as $term => [ $id ] ) {
			if ( ! $this->has( $id, $first, $last ) ) {
				foreach ( $this->looked_up[ $id ][1] ?? array() as $block ) {
					yield $term => PostingBlock::unpack( $block );
				}

				continue;
			}

			$starts = array_keys( $this->blocks[ $id ] );

			foreach ( $starts as $i => $start ) {
				// A block ends where the next one begins.
				$end = ( $starts[ $i + 1 ] ?? PHP_INT_MAX ) - 1;

				if ( $start > $last ) {
					break;
				}

				if ( $end < $first || ( $posts !== null && ! self::is_between( $posts, $start, $end ) ) ) {
					continue;
				}

				$list = PostingBlock::unpack( $this->blocks[ $id ][ $start ] );

				// The first block may have been read for the posts before these. If it was split since then, the next one has its last posts too.
				if ( $start < $first || ( $only === null && $end > $last ) ) {
					$list = self::cut( $list, $first, min( $last, $end ) );
				}

				yield $term => $list;
			}
		}
	}

	/**
	 * Forgets what was read, unless that is to be kept.
	 */
	public function release(): void {
		if ( ! $this->retain_postings ) {
			$this->blocks    = array();
			$this->range     = array();
			$this->looked_up = array();
		}
	}

	/**
	 * Whether all blocks of a term are there for the posts from one to another.
	 */
	private function has( int $id, int $first, int $last ): bool {
		[ $from, $until ] = $this->range[ $id ] ?? array( 0, -1 );

		return $from <= $first && $until >= $last;
	}

	/**
	 * Reads all blocks up to a post, but not again those that are there.
	 *
	 * @param non-empty-list<int> $ids
	 * @param int                 $first Blocks that end before this post are not needed any more.
	 * @param int                 $last
	 */
	private function read( array $ids, int $first, int $last ): void {
		$groups = array();

		foreach ( $this->cache->get_postings( array_values( array_filter( $ids, fn ( int $id ) => ! isset( $this->range[ $id ] ) ) ) ) as $id => $blocks ) {
			$this->blocks[ $id ] = $blocks;
			$this->range[ $id ]  = array( 0, PHP_INT_MAX );
		}

		foreach ( $ids as $id ) {
			if ( ! $this->has( $id, $first, $last ) ) {
				$this->forget_before( $id, $first );
				$groups[ $this->range[ $id ][1] ][] = $id;
			}
		}

		foreach ( $groups as $until => $group ) {
			$rows = $this->db->rows(
				'SELECT term_id, first_post, postings FROM %i WHERE term_id IN (' . Database::marks( $group, '%d' ) . ')'
					. ( $until < 0 ? '' : ' AND first_post > %d' ) . ( $last === PHP_INT_MAX ? '' : ' AND first_post <= %d' ) . ' ORDER BY term_id, first_post',
				array( $this->table, ...$group, ...( $until < 0 ? array() : array( $until ) ), ...( $last === PHP_INT_MAX ? array() : array( $last ) ) )
			);

			foreach ( $rows as $row ) {
				$this->blocks[ (int) $row['term_id'] ][ (int) $row['first_post'] ] = (string) $row['postings'];
			}

			// Not before, because the statement may have failed.
			foreach ( $group as $id ) {
				$this->range[ $id ][1] = $last;
			}

			if ( $until < 0 && $last === PHP_INT_MAX ) {
				$this->cache->set_postings( array_intersect_key( $this->blocks, array_flip( $group ) ) );
			}
		}
	}

	/**
	 * Makes room for the next blocks of a term, but never leaves a gap between those that are there and those that follow.
	 *
	 * @param int $first Blocks that end before this post are not needed any more.
	 */
	private function forget_before( int $id, int $first ): void {
		if ( ! isset( $this->range[ $id ] ) || $this->range[ $id ][0] > $first ) {
			$this->blocks[ $id ] = array();
			$this->range[ $id ]  = array( 0, -1 );
		} elseif ( ! $this->retain_postings ) {
			$starts = array_keys( $this->blocks[ $id ] );

			// A block ends where the next one begins, so where the last one ends is not known yet.
			for ( $i = 1, $count = count( $starts ); $i < $count && $starts[ $i ] <= $first; $i++ ) {
				unset( $this->blocks[ $id ][ $starts[ $i - 1 ] ] );
				$this->range[ $id ][0] = $starts[ $i ];
			}
		}
	}

	/**
	 * Reads for each of a few posts only the block where a term would be if the post has it.
	 *
	 * @param non-empty-list<int>         $ids
	 * @param non-empty-array<int, mixed> $only
	 */
	private function look_up( array $ids, array $only ): void {
		$statements = array();
		$args       = array();
		$found      = array_fill_keys( $ids, array() );

		foreach ( $ids as $id ) {
			foreach ( array_keys( $only ) as $post_id ) {
				$statements[] = '(SELECT term_id, first_post, postings FROM %i WHERE term_id = %d AND first_post <= %d ORDER BY first_post DESC LIMIT 1)';
				array_push( $args, $this->table, $id, $post_id );
			}
		}

		foreach ( $this->db->rows( implode( ' UNION ALL ', $statements ), $args ) as $row ) {
			$found[ (int) $row['term_id'] ][ (int) $row['first_post'] ] = (string) $row['postings'];
		}

		foreach ( $found as $id => $blocks ) {
			$this->looked_up[ $id ] = array( $only, $blocks );
		}
	}

	/**
	 * Whether one of these posts, which go up, is between two others.
	 *
	 * @param list<int> $posts
	 */
	private static function is_between( array $posts, int $first, int $last ): bool {
		$low  = 0;
		$high = count( $posts );

		while ( $low < $high ) {
			$middle = ( $low + $high ) >> 1;

			if ( $posts[ $middle ] < $first ) {
				$low = $middle + 1;
			} else {
				$high = $middle;
			}
		}

		return isset( $posts[ $low ] ) && $posts[ $low ] <= $last;
	}

	/**
	 * Takes only the posts from one to another out of a list.
	 *
	 * @param array{int, array<int, int>, array<int, int>|null, array<int, int>} $of_block
	 *
	 * @return array{int, array<int, int>, array<int, int>|null, array<int, int>}
	 */
	private static function cut( array $of_block, int $first, int $last ): array {
		[ $post_id, $steps, $numbers, $codes ] = $of_block;
		$before                                = $post_id;
		$taken                                 = array();

		foreach ( $steps as $i => $step ) {
			$post_id += $step;

			if ( $post_id < $first ) {
				$before = $post_id;
			} elseif ( $post_id <= $last ) {
				$taken[ $i ] = $step;
			} else {
				break;
			}
		}

		return array( $before, $taken, $numbers, $codes );
	}
}
