<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use FastSiteSearch\Shared\Infrastructure\Database;

/**
 * The postings of each term, in the order of the posts, cut into blocks. A block is small enough to be written again
 * whenever one post changes, and large enough that a search reads hundreds of postings with every row.
 *
 * A block is known by the first post that belongs in it. It ends where the next one begins, and the first one of a term
 * begins at 0.
 */
final readonly class Blocks {

	/** So that four full blocks fit in one page of the database. */
	private const int MOST_POSTINGS = 500;

	public function __construct(
		private Database $db,
		private string $table,
	) {}

	/**
	 * @param array<int|string, array<int, string>> $changes By term and post: the postings that the post should have
	 *     there now, or an empty string.
	 */
	public function change( array $changes ): void {
		foreach ( array_chunk( $changes, 500, true ) as $chunk ) {
			$last    = $this->last_blocks( $chunk );
			$changed = $this->by_block( $chunk, $last );
			$blocks  = $this->read( $changed );
			$new     = array();
			$gone    = array();

			foreach ( $changed as $term => $starts ) {
				foreach ( $starts as $start => $posts ) {
					$before = isset( $blocks[ $term ][ $start ] ) ? PostingBlock::decode_raw_pairs( $blocks[ $term ][ $start ] ) : '';
					$after  = self::merge( $before, $posts );

					if ( $after === '' && $before !== '' ) {
						$gone[] = array( (string) $term, $start );
					} elseif ( $after !== $before ) {
						foreach ( self::cut( $after, $start, $start === ( $last[ $term ] ?? 0 ) ) as $first_post => $postings ) {
							$new[] = array( (string) $term, $first_post, PostingBlock::encode( $postings ) );
						}
					}
				}
			}

			$this->save( $new );

			foreach ( array_chunk( $gone, 200 ) as $keys ) {
				$this->db->run( "DELETE FROM %i WHERE {$this->is_one_of( $keys )}", array( $this->table, ...array_merge( ...$keys ) ) );
			}
		}
	}

	/**
	 * Writes terms that are not there yet.
	 *
	 * @param iterable<int|string, string> $terms All postings of each.
	 */
	public function add( iterable $terms ): void {
		$rows = function () use ( $terms ) {
			foreach ( $terms as $term => $postings ) {
				foreach ( self::cut( $postings, 0, true ) as $first_post => $block ) {
					yield array( (string) $term, $first_post, PostingBlock::encode( $block ) );
				}
			}
		};

		$this->db->insert( 'INSERT INTO %i (term, first_post, postings)', array( $this->table ), '(%s,%d,%b)', $rows() );
	}

	/**
	 * @param iterable<array{string, int, string}> $rows
	 */
	private function save( iterable $rows ): void {
		$this->db->insert( 'REPLACE INTO %i (term, first_post, postings)', array( $this->table ), '(%s,%d,%b)', $rows );
	}

	/**
	 * @param non-empty-array<int|string, mixed> $terms
	 *
	 * @return array<int|string, int> The first post of each term's last block.
	 */
	private function last_blocks( array $terms ): array {
		// PHP has made integers of terms such as "1911".
		$terms = array_map( strval( ... ), array_keys( $terms ) );
		$rows  = $this->db->rows(
			'SELECT term, MAX( first_post ) AS last FROM %i WHERE term IN (' . Database::marks( $terms, '%s' ) . ') GROUP BY term',
			array( $this->table, ...$terms )
		);

		return array_map( intval( ... ), array_column( $rows, 'last', 'term' ) );
	}

	/**
	 * Finds the block that each post belongs in.
	 *
	 * @param array<int|string, array<int, string>> $changes
	 * @param array<int|string, int>                $last
	 *
	 * @return array<int|string, array<int, array<int, string>>> The changes by term, block and post.
	 */
	private function by_block( array $changes, array $last ): array {
		$found   = array();
		$earlier = array();

		foreach ( $changes as $term => $posts ) {
			$last_block = $last[ $term ] ?? 0;

			foreach ( $posts as $post_id => $postings ) {
				if ( $post_id >= $last_block ) {
					$found[ $term ][ $last_block ][ $post_id ] = $postings;
				} else {
					$earlier[] = array( (string) $term, $post_id );
				}
			}
		}

		foreach ( array_chunk( $earlier, 200 ) as $chunk ) {
			$blocks = $this->db->rows(
				implode( ' UNION ALL ', array_fill( 0, count( $chunk ), 'SELECT %d AS number, MAX( first_post ) AS block FROM %i WHERE term = %s AND first_post <= %d' ) ),
				array_merge( ...array_map( fn ( int $number, array $pair ) => array( $number, $this->table, ...$pair ), array_keys( $chunk ), $chunk ) )
			);

			foreach ( $blocks as $row ) {
				[ $term, $post_id ] = $chunk[ (int) $row['number'] ];

				$found[ $term ][ (int) $row['block'] ][ $post_id ] = $changes[ $term ][ $post_id ];
			}
		}

		return $found;
	}

	/**
	 * @param array<int|string, array<int, mixed>> $wanted By term and block.
	 *
	 * @return array<int|string, array<int, string>> Their postings.
	 */
	private function read( array $wanted ): array {
		$first  = array();
		$others = array();
		$rows   = array();
		$blocks = array();

		foreach ( $wanted as $term => $starts ) {
			foreach ( array_keys( $starts ) as $start ) {
				if ( $start === 0 ) {
					$first[] = (string) $term;
				} else {
					$others[] = array( (string) $term, $start );
				}
			}
		}

		if ( $first ) {
			$rows = $this->db->rows(
				'SELECT term, first_post, postings FROM %i WHERE first_post = 0 AND term IN (' . Database::marks( $first, '%s' ) . ')',
				array( $this->table, ...$first )
			);
		}

		foreach ( array_chunk( $others, 200 ) as $keys ) {
			array_push(
				$rows,
				...$this->db->rows( "SELECT term, first_post, postings FROM %i WHERE {$this->is_one_of( $keys )}", array( $this->table, ...array_merge( ...$keys ) ) )
			);
		}

		foreach ( $rows as $row ) {
			$blocks[ $row['term'] ][ (int) $row['first_post'] ] = $row['postings'];
		}

		return $blocks;
	}

	/**
	 * @param list<array{string, int}> $keys
	 */
	private function is_one_of( array $keys ): string {
		return '(term, first_post) IN (' . implode( ',', array_fill( 0, count( $keys ), '(%s,%d)' ) ) . ')';
	}

	/**
	 * Linear two-pointer merge of sorted replacement postings into a sorted packed 8-byte block.
	 *
	 * @param non-empty-array<int, string> $posts The postings that some posts should have now.
	 */
	private static function merge( string $block, array $posts ): string {
		ksort( $posts );
		$length = strlen( $block );

		// Mostly a new post comes after all others.
		if ( $length === 0 || self::post_at( $block, $length - PackedEntry::BYTES ) < array_key_first( $posts ) ) {
			return $block . implode( '', $posts );
		}

		$result     = '';
		$at         = 0;
		$copy_start = 0;

		foreach ( $posts as $target_id => $replacement ) {
			while ( $at < $length && self::post_at( $block, $at ) < $target_id ) {
				$at += PackedEntry::BYTES;
			}

			if ( $at > $copy_start ) {
				$result .= substr( $block, $copy_start, $at - $copy_start );
			}

			while ( $at < $length && self::post_at( $block, $at ) === $target_id ) {
				$at += PackedEntry::BYTES;
			}

			if ( $replacement !== '' ) {
				$result .= $replacement;
			}

			$copy_start = $at;
		}

		if ( $copy_start < $length ) {
			$result .= substr( $block, $copy_start );
		}

		return $result;
	}

	/**
	 * Cuts postings into blocks, and never between two of the same post.
	 *
	 * @param int  $first_post Of the block that they come from.
	 * @param bool $is_last    Whether nothing follows. New posts are added there, and full blocks waste no space. In other
	 *     blocks there has to be room, or each change would cut them again.
	 *
	 * @return array<int, string> By first post.
	 */
	private static function cut( string $postings, int $first_post, bool $is_last ): array {
		$total = strlen( $postings );
		$size  = self::MOST_POSTINGS * PackedEntry::BYTES;

		if ( ! $is_last && $total > $size ) {
			$size = PackedEntry::BYTES * (int) ceil( $total / PackedEntry::BYTES / ( 1 + ceil( $total / $size ) ) );
		}

		$blocks = array();

		for ( $start = 0; $start < $total; $start = $end ) {
			$end = min( $total, $start + $size );

			while ( $end < $total && self::post_at( $postings, $end ) === self::post_at( $postings, $end - PackedEntry::BYTES ) ) {
				$end += PackedEntry::BYTES;
			}

			$blocks[ $start === 0 ? $first_post : self::post_at( $postings, $start ) ] = substr( $postings, $start, $end - $start );
		}

		return $blocks;
	}

	private static function post_at( string $postings, int $position ): int {
		return unpack( 'V', $postings, $position )[1];
	}
}
