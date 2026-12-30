<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use FastSiteSearch\Indexing\Application\Contracts\BlockSummary;
use FastSiteSearch\Indexing\Application\Contracts\IndexedField;
use FastSiteSearch\Indexing\Application\Contracts\IndexedKind;
use FastSiteSearch\Indexing\Application\Contracts\IndexedOccurrence;
use FastSiteSearch\Indexing\Application\Contracts\IndexedTerm;
use FastSiteSearch\Indexing\Application\Contracts\IndexReader;
use FastSiteSearch\Indexing\Domain\Blueprint;
use FastSiteSearch\Indexing\Domain\Posting;
use FastSiteSearch\Shared\Infrastructure\Database;

final class WpdbIndexReader implements IndexReader {

	/** Up to this many candidate posts use direct B+tree point seeks instead of loading full posting lists. */
	private const int POINT_SEEK_POSTS = 16;

	/** Maximum term-post pairs combined into a single UNION ALL point-seek statement. */
	private const int POINT_SEEK_PAIRS = 64;

	/** Up to this many candidate posts binary-search packed 8-byte blocks instead of unpacking whole blocks. */
	private const int BINARY_SEARCH_POSTS = 32;

	/** @var array<int, IndexedField>|null */
	private ?array $fields = null;

	/** @var array<int, IndexedKind>|null */
	private ?array $kinds = null;

	/** @var array<int|string, list<array{int, string}>> Packed [first_post, postings] blocks by term. */
	private array $loaded = array();

	/** @var array<int|string, int|null> Highest first_post loaded for each term in $loaded, or null when complete. */
	private array $loaded_until = array();

	/** @var array<int|string, array<int, string>> Sparse point-seek blocks [first_post => postings] by term. */
	private array $point_blocks = array();

	/** @var array<int|string, array<int, true>> Post IDs whose covering blocks are present in $point_blocks. */
	private array $point_ids = array();

	/** @var array<int|string, list<BlockSummary>> Memoized uncompressed block headers by term. */
	private array $summaries = array();

	/** @var array<int|string, array{int, array{int, int, array<int, int>}}> Last decoded SoA block per term to avoid straddling re-inflates. */
	private array $last_soa = array();

	/** @var array<int, IndexedOccurrence> */
	private array $occurrences = array();

	/** @var array<string, list<IndexedTerm>> Memoized dictionary lookups for the request. */
	private array $by_stem = array();

	/** @var array<string, list<IndexedTerm>> */
	private array $by_beginning = array();

	/** @var array<string, list<IndexedTerm>> */
	private array $by_near = array();

	public function __construct(
		private readonly Database $db,
		private readonly Tables $tables,
		private readonly Blueprint $blueprint,
		private readonly bool $retain_postings = true,
	) {}

	public function locale(): string {
		return $this->blueprint->locale;
	}

	public function post_types(): array {
		return $this->blueprint->corpus->types;
	}

	public function post_statuses(): array {
		return $this->blueprint->corpus->statuses;
	}

	public function posts(): int {
		return array_sum( array_map( fn ( IndexedKind $kind ) => $kind->posts, $this->kinds() ) );
	}

	public function fields(): array {
		if ( $this->fields === null ) {
			$this->load_metadata();
		}

		return $this->fields;
	}

	public function kinds(): array {
		if ( $this->kinds === null ) {
			$this->load_metadata();
		}

		return $this->kinds;
	}

	public function terms_with_stems( array $stems ): array {
		if ( ! $stems ) {
			return array();
		}

		$stems   = array_values( array_unique( $stems ) );
		$missing = array_values( array_filter( $stems, fn ( string $stem ) => ! isset( $this->by_stem[ $stem ] ) ) );

		if ( $missing ) {
			$found = array_fill_keys( $missing, array() );

			foreach ( array_chunk( $missing, 500 ) as $chunk ) {
				foreach ( $this->terms( 'stem IN (' . Database::marks( $chunk, '%s' ) . ')', $chunk ) as $term ) {
					$found[ $term->stem ][] = $term;
				}
			}

			$this->by_stem += $found;
		}

		return array_merge( ...array_map( fn ( string $stem ) => $this->by_stem[ $stem ], $stems ) );
	}

	public function terms_starting_with( string $beginning, int $limit ): array {
		$key = "$beginning\0$limit";

		if ( isset( $this->by_beginning[ $key ] ) ) {
			return $this->by_beginning[ $key ];
		}

		// Two-character prefixes hit the covering (prefix, posts, term) index via backward scan with zero filesort.
		if ( mb_strlen( $beginning ) === 2 ) {
			$this->by_beginning[ $key ] = $this->terms( 'prefix = %s ORDER BY posts DESC, term DESC LIMIT %d', array( $beginning, $limit ) );

			return $this->by_beginning[ $key ];
		}

		$this->by_beginning[ $key ] = $this->terms( 'term LIKE %s ORDER BY posts DESC, term LIMIT %d', array( addcslashes( $beginning, '%_\\' ) . '%', $limit ) );

		return $this->by_beginning[ $key ];
	}

	public function terms_near( string $term, int $edits ): array {
		$key = "$term\0$edits";

		if ( isset( $this->by_near[ $key ] ) ) {
			return $this->by_near[ $key ];
		}

		$near_ids = ( new NearbyWords( $this->db, $this->tables->nearby ) )->near_ids( $term, $edits );
		$found    = array();

		foreach ( array_chunk( $near_ids, 500 ) as $chunk ) {
			array_push( $found, ...$this->terms( 'id IN (' . Database::marks( $chunk, '%d' ) . ')', $chunk ) );
		}

		$this->by_near[ $key ] = $found;

		return $found;
	}

	public function load( array $terms, ?array $only = null ): void {
		if ( ! $terms || ( $only !== null && ! $only ) ) {
			return;
		}

		$unique = array_values( array_unique( array_map( strval( ... ), $terms ) ) );

		if ( $only !== null ) {
			$post_ids = array_map( intval( ... ), array_keys( $only ) );
			$max_post = max( $post_ids );

			if ( count( $post_ids ) <= self::POINT_SEEK_POSTS ) {
				$point_terms = array_values(
					array_filter(
						$unique,
						fn ( string $term ) => ! $this->has_loaded_up_to( $term, $max_post )
							&& ! $this->has_point_ids( $term, $only )
					)
				);

				if ( $point_terms && count( $point_terms ) * count( $post_ids ) <= self::POINT_SEEK_PAIRS ) {
					$this->load_point_blocks( $point_terms, $post_ids );

					return;
				}
			}

			$this->load_range( $unique, $max_post );

			return;
		}

		$this->load_range( $unique, null );
	}

	public function occurrences( string $term, ?array $only = null ): iterable {
		if ( $only !== null && ! $only ) {
			return;
		}

		if ( $only !== null ) {
			$post_ids = array_map( intval( ... ), array_keys( $only ) );
			$max_post = max( $post_ids );

			if ( $this->has_loaded_up_to( $term, $max_post ) ) {
				yield from self::filter_blocks( $this->loaded[ $term ], $post_ids );

				return;
			}

			if ( $this->has_point_ids( $term, $only ) ) {
				yield from self::search_sparse_blocks( $this->point_blocks[ $term ], $post_ids );

				return;
			}

			$this->load( array( $term ), $only );

			if ( $this->has_loaded_up_to( $term, $max_post ) ) {
				yield from self::filter_blocks( $this->loaded[ $term ], $post_ids );
			} elseif ( isset( $this->point_blocks[ $term ] ) ) {
				yield from self::search_sparse_blocks( $this->point_blocks[ $term ], $post_ids );
			}

			return;
		}

		if ( ! $this->has_loaded_up_to( $term, null ) ) {
			$this->load_range( array( $term ), null );
		}

		foreach ( $this->loaded[ $term ] as $block ) {
			yield PostingBlock::decode_occurrences( $block[1] );
		}
	}

	public function block_summaries( string $term ): array {
		if ( ! $this->has_loaded_up_to( $term, null ) ) {
			$this->load_range( array( $term ), null );
		}

		if ( ! isset( $this->summaries[ $term ] ) ) {
			$this->summaries[ $term ] = array_map(
				static fn ( array $block ) => PostingBlock::summary( $block[1] ),
				$this->loaded[ $term ]
			);
		}

		return $this->summaries[ $term ];
	}

	public function occurrences_in_range( string $term, int $min_post, int $max_post ): iterable {
		if ( ! $this->has_loaded_up_to( $term, null ) ) {
			$this->load_range( array( $term ), null );
		}

		$summaries = $this->block_summaries( $term );

		foreach ( $this->loaded[ $term ] as $i => $block ) {
			$summary = $summaries[ $i ];

			if ( $summary->first_post > $max_post ) {
				break;
			}

			if ( $summary->last_post < $min_post ) {
				continue;
			}

			if ( isset( $this->last_soa[ $term ] ) && $this->last_soa[ $term ][0] === $i ) {
				yield $this->last_soa[ $term ][1];
				continue;
			}

			$decoded                 = PostingBlock::decode_soa_tuple( $block[1] );
			$this->last_soa[ $term ] = array( $i, $decoded );

			yield $decoded;
		}
	}

	public function release( array $terms = array() ): void {
		if ( $this->retain_postings ) {
			return;
		}

		if ( ! $terms ) {
			$this->loaded       = array();
			$this->loaded_until = array();
			$this->point_blocks = array();
			$this->point_ids    = array();
			$this->summaries    = array();
			$this->last_soa     = array();

			return;
		}

		foreach ( $terms as $term ) {
			unset( $this->loaded[ $term ], $this->loaded_until[ $term ], $this->point_blocks[ $term ], $this->point_ids[ $term ], $this->summaries[ $term ], $this->last_soa[ $term ] );
		}
	}

	public function occurrence( int $code ): IndexedOccurrence {
		if ( ! isset( $this->occurrences[ $code ] ) ) {
			$posting                    = Posting::from( $code );
			$this->occurrences[ $code ] = new IndexedOccurrence( $posting->kind, $posting->field, $posting->frequency, $posting->length );
		}

		return $this->occurrences[ $code ];
	}

	private function load_metadata(): void {
		$cache_key = null;

		if ( function_exists( 'wp_cache_get' ) && function_exists( 'wp_cache_get_last_changed' ) ) {
			$cache_key = 'meta:' . $this->tables->fields . ':' . wp_cache_get_last_changed( WpdbIndex::CACHE_GROUP );
			$cached    = wp_cache_get( $cache_key, WpdbIndex::CACHE_GROUP );

			if ( is_array( $cached ) && isset( $cached['fields'], $cached['kinds'] ) && is_array( $cached['fields'] ) && is_array( $cached['kinds'] ) ) {
				$this->fields = $cached['fields'];
				$this->kinds  = $cached['kinds'];

				return;
			}
		}

		$fields = array();
		$kinds  = array();
		$rows   = $this->db->rows(
			"SELECT 'f' AS kind, id, name AS a, '' AS b, posts, length FROM %i WHERE posts > 0
			UNION ALL
			SELECT 'k' AS kind, id, post_type AS a, post_status AS b, posts, 0 AS length FROM %i WHERE posts > 0",
			array( $this->tables->fields, $this->tables->kinds )
		);

		foreach ( $rows as $row ) {
			$id    = (int) $row['id'];
			$posts = (int) $row['posts'];

			if ( $row['kind'] === 'f' ) {
				$fields[ $id ] = new IndexedField( (string) $row['a'], $posts > 0 ? (float) $row['length'] / $posts : 1.0 );
			} else {
				$kinds[ $id ] = new IndexedKind( (string) $row['a'], (string) $row['b'], $posts );
			}
		}

		$this->fields = $fields;
		$this->kinds  = $kinds;

		if ( $cache_key !== null && function_exists( 'wp_cache_set' ) ) {
			wp_cache_set(
				$cache_key,
				array(
					'fields' => $fields,
					'kinds'  => $kinds,
				),
				WpdbIndex::CACHE_GROUP,
				defined( 'HOUR_IN_SECONDS' ) ? HOUR_IN_SECONDS : 3600
			);
		}
	}

	private function has_loaded_up_to( string $term, ?int $max_post ): bool {
		if ( ! array_key_exists( $term, $this->loaded ) ) {
			return false;
		}

		$until = $this->loaded_until[ $term ];

		return $until === null || ( $max_post !== null && $until >= $max_post );
	}

	/**
	 * @param array<int, mixed> $only
	 */
	private function has_point_ids( string $term, array $only ): bool {
		return isset( $this->point_ids[ $term ] ) && ! array_diff_key( $only, $this->point_ids[ $term ] );
	}

	/**
	 * @param non-empty-list<string> $terms
	 * @param non-empty-list<int>    $post_ids
	 */
	private function load_point_blocks( array $terms, array $post_ids ): void {
		$pairs = array();
		$args  = array();

		foreach ( $terms as $term ) {
			$this->point_blocks[ $term ] ??= array();
			$this->point_ids[ $term ]    ??= array();

			foreach ( $post_ids as $post_id ) {
				if ( isset( $this->point_ids[ $term ][ $post_id ] ) ) {
					continue;
				}

				$pairs[] = '(SELECT term, first_post, postings FROM %i WHERE term = %s AND first_post <= %d ORDER BY first_post DESC LIMIT 1)';
				array_push( $args, $this->tables->postings, $term, $post_id );
			}
		}

		if ( $pairs ) {
			$sql  = count( $pairs ) === 1 ? substr( $pairs[0], 1, -1 ) : implode( ' UNION ALL ', $pairs );
			$rows = $this->db->rows( $sql, $args );

			foreach ( $rows as $row ) {
				$this->point_blocks[ (string) $row['term'] ][ (int) $row['first_post'] ] = (string) $row['postings'];
			}
		}

		$covered = array_fill_keys( $post_ids, true );

		foreach ( $terms as $term ) {
			ksort( $this->point_blocks[ $term ], SORT_NUMERIC );
			$this->point_ids[ $term ] += $covered;
		}
	}

	/**
	 * @param list<string> $terms
	 */
	private function load_range( array $terms, ?int $max_post ): void {
		$fresh   = array();
		$extends = array();

		foreach ( $terms as $term ) {
			if ( $this->has_loaded_up_to( $term, $max_post ) ) {
				continue;
			}

			if ( ! array_key_exists( $term, $this->loaded ) ) {
				$fresh[] = $term;
			} else {
				$extends[ (int) $this->loaded_until[ $term ] ][] = $term;
			}
		}

		if ( $fresh ) {
			$found = array_fill_keys( $fresh, array() );

			foreach ( array_chunk( $fresh, 500 ) as $chunk ) {
				$sql  = 'SELECT term, first_post, postings FROM %i WHERE term IN (' . Database::marks( $chunk, '%s' ) . ')';
				$args = array( $this->tables->postings, ...$chunk );

				if ( $max_post !== null ) {
					$sql   .= ' AND first_post <= %d';
					$args[] = $max_post;
				}

				$sql .= ' ORDER BY term, first_post';

				foreach ( $this->db->rows( $sql, $args ) as $row ) {
					$found[ (string) $row['term'] ][] = array( (int) $row['first_post'], (string) $row['postings'] );
				}
			}

			foreach ( $found as $term => $blocks ) {
				$this->loaded[ $term ]       = $blocks;
				$this->loaded_until[ $term ] = $max_post;
				unset( $this->point_blocks[ $term ], $this->point_ids[ $term ], $this->summaries[ $term ] );
			}
		}

		foreach ( $extends as $after => $group ) {
			foreach ( array_chunk( $group, 500 ) as $chunk ) {
				$sql  = 'SELECT term, first_post, postings FROM %i WHERE term IN (' . Database::marks( $chunk, '%s' ) . ') AND first_post > %d';
				$args = array( $this->tables->postings, ...$chunk, $after );

				if ( $max_post !== null ) {
					$sql   .= ' AND first_post <= %d';
					$args[] = $max_post;
				}

				$sql .= ' ORDER BY term, first_post';

				foreach ( $this->db->rows( $sql, $args ) as $row ) {
					$this->loaded[ (string) $row['term'] ][] = array( (int) $row['first_post'], (string) $row['postings'] );
				}
			}

			foreach ( $group as $term ) {
				$this->loaded_until[ $term ] = $max_post;
				unset( $this->point_blocks[ $term ], $this->point_ids[ $term ], $this->summaries[ $term ] );
			}
		}
	}

	/**
	 * @param list<array{int, string}> $blocks   Sorted by first_post ascending.
	 * @param non-empty-list<int>      $post_ids Candidate post IDs.
	 *
	 * @return iterable<array<int, int>>
	 */
	private static function filter_blocks( array $blocks, array $post_ids ): iterable {
		if ( ! $blocks ) {
			return;
		}

		if ( count( $post_ids ) <= self::BINARY_SEARCH_POSTS ) {
			sort( $post_ids, SORT_NUMERIC );
			$matched = array();
			$index   = 0;
			$t       = 0;
			$t_count = count( $post_ids );

			for ( $b = 0, $b_count = count( $blocks ); $b < $b_count && $t < $t_count; $b++ ) {
				PostingBlock::search( $blocks[ $b ][1], $post_ids, $t, $t_count, $matched, $index );
			}

			if ( $matched ) {
				yield $matched;
			}

			return;
		}

		$min_id = min( $post_ids );
		$max_id = max( $post_ids );

		for ( $b = 0, $b_count = count( $blocks ); $b < $b_count; $b++ ) {
			[ $first_post, $last_post ] = PostingBlock::bounds( $blocks[ $b ][1] );

			if ( $first_post > $max_id ) {
				break;
			}

			if ( $last_post < $min_id ) {
				continue;
			}

			yield PostingBlock::decode_occurrences( $blocks[ $b ][1] );
		}
	}

	/**
	 * @param array<int, string>  $blocks   By first_post, sorted ascending.
	 * @param non-empty-list<int> $post_ids Candidate post IDs.
	 *
	 * @return iterable<array<int, int>>
	 */
	private static function search_sparse_blocks( array $blocks, array $post_ids ): iterable {
		if ( ! $blocks ) {
			return;
		}

		sort( $post_ids, SORT_NUMERIC );
		$matched = array();
		$index   = 0;
		$t       = 0;
		$t_count = count( $post_ids );

		foreach ( $blocks as $blob ) {
			if ( $t >= $t_count ) {
				break;
			}

			PostingBlock::search( $blob, $post_ids, $t, $t_count, $matched, $index );
		}

		if ( $matched ) {
			yield $matched;
		}
	}

	/**
	 * @param list<int|string> $args
	 *
	 * @return list<IndexedTerm>
	 */
	private function terms( string $which, array $args ): array {
		return array_map(
			fn ( array $row ) => new IndexedTerm( $row['term'], $row['stem'], (int) $row['posts'] ),
			$this->db->rows( "SELECT term, stem, posts FROM %i WHERE $which", array( $this->tables->terms, ...$args ) )
		);
	}
}
