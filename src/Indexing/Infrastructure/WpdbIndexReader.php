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


	/**
	 * Up to this many candidate posts use direct B+tree point seeks for multi-block terms.
	 */
	private const int POINT_SEEK_POSTS = 16;

	/**
	 * Maximum term-post pairs combined into a single UNION ALL point-seek statement.
	 */
	private const int POINT_SEEK_PAIRS = 64;

	/**
	 * Up to this many candidate posts binary-search/merge packed blocks instead of decoding full blocks.
	 */
	private const int BINARY_SEARCH_POSTS = 32;

	/**
	 * Terms with at most this many posts fit in a single posting block; fetching them once beats 16-way point seeks.
	 */
	private const int SINGLE_BLOCK_POSTS = 500;

	/**
	 * Terms with more posts than this load inline summaries first in load_summaries() so pruned blocks skip BLOB I/O.
	 */
	private const int SUMMARY_ONLY_POSTS = 2000;

	private readonly IndexCache $cache;

	/**
	 * @var array<int, IndexedField>|null
	 */
	private ?array $fields = null;

	/**
	 * @var array<int, IndexedKind>|null
	 */
	private ?array $kinds = null;

	/**
	 * @var array<string, int> Known term_id by term text (0 means confirmed absent from _terms).
	 */
	private array $term_ids = array();

	/**
	 * @var array<string, int> Known post count by term text.
	 */
	private array $term_posts = array();

	/**
	 * @var array<int|string, list<array{int, string, ?string}>> Packed [first_post, summary, ?postings] blocks by term.
	 */
	private array $loaded = array();

	/**
	 * @var array<int|string, int|null> Highest first_post loaded for each term in $loaded, or null when complete.
	 */
	private array $loaded_until = array();

	/**
	 * @var array<int|string, array<int, array{string, string}>> Sparse point-seek blocks [first_post => [summary, postings]] by term.
	 */
	private array $point_blocks = array();

	/**
	 * @var array<int|string, array<int, true>> Post IDs whose covering blocks are present in $point_blocks.
	 */
	private array $point_ids = array();

	/**
	 * @var array<int|string, list<BlockSummary>> Memoized uncompressed block headers by term.
	 */
	private array $summaries = array();

	/**
	 * @var array<int|string, array{int, array{int, int, array<int, int>}}> Last decoded SoA block per term to avoid straddling re-inflates.
	 */
	private array $last_soa = array();

	/**
	 * @var array<int, IndexedOccurrence>
	 */
	private array $occurrences = array();

	/**
	 * @var array<string, list<IndexedTerm>> Memoized dictionary lookups for the request.
	 */
	private array $by_stem = array();

	/**
	 * @var array<string, list<IndexedTerm>>
	 */
	private array $by_beginning = array();

	/**
	 * @var array<string, list<IndexedTerm>>
	 */
	private array $by_near = array();

	public function __construct(
		private readonly Database $db,
		private readonly Tables $tables,
		private readonly Blueprint $blueprint,
		private readonly bool $retain_postings = true,
		?IndexCache $cache = null,
	) {
		$this->cache = $cache ?? new IndexCache( $tables->terms );
	}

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

	public function members_only(): array {
		return array_map( intval( ... ), $this->db->column( 'SELECT post_id FROM %i WHERE members_only = 1 ORDER BY post_id', array( $this->tables->posts ) ) );
	}

	public function is_members_only( int $post_id ): bool {
		return (bool) $this->db->value( 'SELECT members_only FROM %i WHERE post_id = %d', array( $this->tables->posts, $post_id ) );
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

	public function prefetch_terms( array $stems, array $beginnings, int $limit ): void {
		$stems      = array_values( array_unique( $stems ) );
		$beginnings = array_values( array_unique( $beginnings ) );

		$missing_stems = array_values( array_filter( $stems, fn ( string $stem ) => ! isset( $this->by_stem[ $stem ] ) ) );

		if ( $missing_stems ) {
			foreach ( $this->cache->get_stems( $missing_stems ) as $stem => $tuples ) {
				$this->by_stem[ $stem ] = $this->hydrate_cached_terms( $tuples );
			}

			$missing_stems = array_values( array_filter( $missing_stems, fn ( string $stem ) => ! isset( $this->by_stem[ $stem ] ) ) );
		}

		$missing_beginnings = array();

		foreach ( $beginnings as $beginning ) {
			$key = "$beginning\0$limit";

			if ( isset( $this->by_beginning[ $key ] ) ) {
				continue;
			}

			$cached = $this->cache->get_beginning( $beginning, $limit );

			if ( $cached !== null ) {
				$this->by_beginning[ $key ] = $this->hydrate_cached_terms( $cached );
				continue;
			}

			$missing_beginnings[] = $beginning;
		}

		if ( ! $missing_beginnings || count( $missing_stems ) > 500 || ( ! $missing_stems && count( $missing_beginnings ) < 2 ) ) {
			return;
		}

		$branches = array();
		$args     = array();

		if ( $missing_stems ) {
			// Branch 0 has no LIMIT so omitting outer parens keeps UNION ALL portable across MariaDB and SQLite.
			$branches[] = 'SELECT 0 AS grp, id, term, stem, posts FROM %i WHERE stem IN (' . Database::marks( $missing_stems, '%s' ) . ')';
			array_push( $args, $this->tables->terms, ...$missing_stems );
		}

		foreach ( $missing_beginnings as $index => $beginning ) {
			$grp = $index + 1;

			if ( mb_strlen( $beginning ) === 2 ) {
				$branches[] = "(SELECT %d AS grp, id, term, '' AS stem, posts FROM %i WHERE prefix = %s ORDER BY posts DESC, term DESC LIMIT %d)";
				array_push( $args, $grp, $this->tables->terms, $beginning, $limit );
			} else {
				$branches[] = '(SELECT %d AS grp, id, term, stem, posts FROM %i WHERE term LIKE %s ORDER BY posts DESC, term LIMIT %d)';
				array_push( $args, $grp, $this->tables->terms, addcslashes( $beginning, '%_\\' ) . '%', $limit );
			}
		}

		$found_stems      = array_fill_keys( $missing_stems, array() );
		$save_stems       = array_fill_keys( $missing_stems, array() );
		$found_beginnings = array_fill( 0, count( $missing_beginnings ), array() );
		$save_beginnings  = array_fill( 0, count( $missing_beginnings ), array() );

		foreach ( $this->db->rows( implode( ' UNION ALL ', $branches ), $args ) as $row ) {
			$grp                       = (int) $row['grp'];
			$id                        = (int) $row['id'];
			$text                      = (string) $row['term'];
			$stem                      = (string) $row['stem'];
			$posts                     = (int) $row['posts'];
			$this->term_ids[ $text ]   = $id;
			$this->term_posts[ $text ] = $posts;
			$term                      = new IndexedTerm( $text, $stem, $posts );
			$tuple                     = array( $id, $text, $stem, $posts );

			if ( $grp === 0 ) {
				$found_stems[ $stem ][] = $term;
				$save_stems[ $stem ][]  = $tuple;
			} else {
				$index                        = $grp - 1;
				$found_beginnings[ $index ][] = $term;
				$save_beginnings[ $index ][]  = $tuple;
			}
		}

		if ( $missing_stems ) {
			$this->by_stem += $found_stems;
			$this->cache->set_stems( $save_stems );
		}

		foreach ( $missing_beginnings as $index => $beginning ) {
			$this->by_beginning[ "$beginning\0$limit" ] = $found_beginnings[ $index ];
			$this->cache->set_beginning( $beginning, $limit, $save_beginnings[ $index ] );
		}
	}

	public function terms_with_stems( array $stems ): array {
		if ( ! $stems ) {
			return array();
		}

		$stems   = array_values( array_unique( $stems ) );
		$missing = array_values( array_filter( $stems, fn ( string $stem ) => ! isset( $this->by_stem[ $stem ] ) ) );

		if ( $missing ) {
			foreach ( $this->cache->get_stems( $missing ) as $stem => $tuples ) {
				$this->by_stem[ $stem ] = $this->hydrate_cached_terms( $tuples );
			}

			$missing = array_values( array_filter( $missing, fn ( string $stem ) => ! isset( $this->by_stem[ $stem ] ) ) );
		}

		if ( $missing ) {
			$found   = array_fill_keys( $missing, array() );
			$to_save = array_fill_keys( $missing, array() );

			foreach ( array_chunk( $missing, 500 ) as $chunk ) {
				// Hits covering KEY stem (stem, posts, id) with zero clustered PK lookups.
				foreach ( $this->term_rows( 'stem IN (' . Database::marks( $chunk, '%s' ) . ')', $chunk ) as $row ) {
					$tuple                         = array( (int) $row['id'], (string) $row['term'], (string) $row['stem'], (int) $row['posts'] );
					$this->term_ids[ $tuple[1] ]   = $tuple[0];
					$this->term_posts[ $tuple[1] ] = $tuple[3];
					$found[ $tuple[2] ][]          = new IndexedTerm( $tuple[1], $tuple[2], $tuple[3] );
					$to_save[ $tuple[2] ][]        = $tuple;
				}
			}

			$this->by_stem += $found;
			$this->cache->set_stems( $to_save );
		}

		return array_merge( ...array_map( fn ( string $stem ) => $this->by_stem[ $stem ], $stems ) );
	}

	public function terms_starting_with( string $beginning, int $limit ): array {
		$key = "$beginning\0$limit";

		if ( isset( $this->by_beginning[ $key ] ) ) {
			return $this->by_beginning[ $key ];
		}

		$cached = $this->cache->get_beginning( $beginning, $limit );

		if ( $cached !== null ) {
			$this->by_beginning[ $key ] = $this->hydrate_cached_terms( $cached );

			return $this->by_beginning[ $key ];
		}

		$found  = array();
		$tuples = array();

		// Two-character prefixes hit the covering (prefix, posts, term, id) index via backward scan with zero filesort and zero PK lookups.
		if ( mb_strlen( $beginning ) === 2 ) {
			$rows = $this->db->rows(
				'SELECT id, term, posts FROM %i WHERE prefix = %s ORDER BY posts DESC, term DESC LIMIT %d',
				array( $this->tables->terms, $beginning, $limit )
			);

			foreach ( $rows as $row ) {
				$id                        = (int) $row['id'];
				$text                      = (string) $row['term'];
				$posts                     = (int) $row['posts'];
				$this->term_ids[ $text ]   = $id;
				$this->term_posts[ $text ] = $posts;
				$found[]                   = new IndexedTerm( $text, '', $posts );
				$tuples[]                  = array( $id, $text, '', $posts );
			}
		} else {
			$rows = $this->term_rows( 'term LIKE %s ORDER BY posts DESC, term LIMIT %d', array( addcslashes( $beginning, '%_\\' ) . '%', $limit ) );

			foreach ( $rows as $row ) {
				$id                        = (int) $row['id'];
				$text                      = (string) $row['term'];
				$stem                      = (string) $row['stem'];
				$posts                     = (int) $row['posts'];
				$this->term_ids[ $text ]   = $id;
				$this->term_posts[ $text ] = $posts;
				$found[]                   = new IndexedTerm( $text, $stem, $posts );
				$tuples[]                  = array( $id, $text, $stem, $posts );
			}
		}

		$this->by_beginning[ $key ] = $found;
		$this->cache->set_beginning( $beginning, $limit, $tuples );

		return $found;
	}

	public function terms_near( string $term, int $edits ): array {
		$key = "$term\0$edits";

		if ( isset( $this->by_near[ $key ] ) ) {
			return $this->by_near[ $key ];
		}

		$cached = $this->cache->get_near( $term, $edits );

		if ( $cached !== null ) {
			$this->by_near[ $key ] = $this->hydrate_cached_terms( $cached );

			return $this->by_near[ $key ];
		}

		$near_ids = ( new NearbyWords( $this->db, $this->tables->nearby ) )->near_ids( $term, $edits );
		$found    = array();
		$tuples   = array();

		foreach ( array_chunk( $near_ids, 500 ) as $chunk ) {
			foreach ( $this->term_rows( 'id IN (' . Database::marks( $chunk, '%d' ) . ')', $chunk ) as $row ) {
				$id                        = (int) $row['id'];
				$text                      = (string) $row['term'];
				$stem                      = (string) $row['stem'];
				$posts                     = (int) $row['posts'];
				$this->term_ids[ $text ]   = $id;
				$this->term_posts[ $text ] = $posts;
				$found[]                   = new IndexedTerm( $text, $stem, $posts );
				$tuples[]                  = array( $id, $text, $stem, $posts );
			}
		}

		$this->by_near[ $key ] = $found;
		$this->cache->set_near( $term, $edits, $tuples );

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
				// Separate single-block terms (posts <= 500): fetching 1 row directly avoids downloading up to 16 duplicate BLOBs.
				$single_terms = array();
				$point_terms  = array();

				foreach ( $unique as $term ) {
					if ( $this->has_loaded_up_to( $term, $max_post, require_bodies: true ) ) {
						continue;
					}

					if ( isset( $this->term_posts[ $term ] ) && $this->term_posts[ $term ] <= self::SINGLE_BLOCK_POSTS ) {
						$single_terms[] = $term;
					} elseif ( ! $this->has_point_ids( $term, $only ) ) {
						$point_terms[] = $term;
					}
				}

				if ( $single_terms ) {
					$this->load_blocks_range( $single_terms, null );
				}

				if ( $point_terms && count( $point_terms ) * count( $post_ids ) <= self::POINT_SEEK_PAIRS ) {
					$this->load_point_blocks( $point_terms, $post_ids );

					return;
				}

				if ( $point_terms ) {
					$this->load_blocks_range( $point_terms, $max_post );
				}

				return;
			}

			$this->load_blocks_range( $unique, $max_post );

			return;
		}

		$this->load_blocks_range( $unique, null );
	}

	public function load_summaries( array $terms ): void {
		if ( ! $terms ) {
			return;
		}

		$unique  = array_values( array_unique( array_map( strval( ... ), $terms ) ) );
		$missing = array_values( array_filter( $unique, fn ( string $term ) => ! $this->has_loaded_up_to( $term, null, require_bodies: false ) ) );

		if ( ! $missing ) {
			return;
		}

		// Try persistent object cache first for bounded hot terms (gives summaries + compressed bodies with zero SQL).
		foreach ( $this->cache->get_postings( $missing ) as $term => $blocks ) {
			$this->loaded[ $term ]       = $blocks;
			$this->loaded_until[ $term ] = null;
			unset( $this->point_blocks[ $term ], $this->point_ids[ $term ], $this->summaries[ $term ], $this->last_soa[ $term ] );
		}

		$missing = array_values( array_filter( $missing, fn ( string $term ) => ! $this->has_loaded_up_to( $term, null, require_bodies: false ) ) );

		if ( ! $missing ) {
			return;
		}

		$this->resolve_term_ids( $missing );

		$full_terms    = array();
		$summary_terms = array();

		foreach ( $missing as $term ) {
			$id = $this->term_ids[ $term ] ?? 0;

			if ( $id === 0 ) {
				$this->loaded[ $term ]       = array();
				$this->loaded_until[ $term ] = null;
				continue;
			}

			if ( ( $this->term_posts[ $term ] ?? 0 ) > self::SUMMARY_ONLY_POSTS ) {
				$summary_terms[] = $term;
			} else {
				$full_terms[] = $term;
			}
		}

		if ( $full_terms ) {
			$this->load_blocks_range( $full_terms, null );
		}

		if ( $summary_terms ) {
			$by_id = array();

			foreach ( $summary_terms as $term ) {
				$by_id[ $this->term_ids[ $term ] ] = $term;
				$this->loaded[ $term ]             = array();
				$this->loaded_until[ $term ]       = null;
				unset( $this->point_blocks[ $term ], $this->point_ids[ $term ], $this->summaries[ $term ], $this->last_soa[ $term ] );
			}

			foreach ( array_chunk( array_keys( $by_id ), 500 ) as $chunk ) {
				$rows = $this->db->rows(
					'SELECT term_id, first_post, summary FROM %i WHERE term_id IN (' . Database::marks( $chunk, '%d' ) . ') ORDER BY term_id, first_post',
					array( $this->tables->postings, ...$chunk )
				);

				foreach ( $rows as $row ) {
						$term                    = $by_id[ (int) $row['term_id'] ];
						$this->loaded[ $term ][] = array( (int) $row['first_post'], (string) $row['summary'], null );
				}
			}
		}
	}

	public function load_range( array $terms, int $min_post, int $max_post ): void {
		if ( ! $terms ) {
			return;
		}

		$unique  = array_values( array_unique( array_map( strval( ... ), $terms ) ) );
		$pairs   = array();
		$targets = array();

		foreach ( $unique as $term ) {
			if ( ! $this->has_loaded_up_to( $term, null, require_bodies: false ) ) {
				continue;
			}

			$term_id = $this->term_ids[ $term ] ?? 0;

			if ( $term_id === 0 ) {
				continue;
			}

			$summaries = $this->block_summaries( $term );

			foreach ( $this->loaded[ $term ] as $i => $block ) {
				$summary = $summaries[ $i ];

				if ( $summary->first_post > $max_post ) {
					break;
				}

				if ( $summary->last_post < $min_post || $block[2] !== null ) {
					continue;
				}

				$pairs[]                           = array( $term_id, $block[0] );
				$targets[ "$term_id:{$block[0]}" ] = array( $term, $i );
			}
		}

		if ( ! $pairs ) {
			return;
		}

		foreach ( array_chunk( $pairs, 200 ) as $chunk ) {
			$marks = implode( ',', array_fill( 0, count( $chunk ), '(%d,%d)' ) );
			$rows  = $this->db->rows(
				"SELECT term_id, first_post, postings FROM %i WHERE (term_id, first_post) IN ($marks)",
				array( $this->tables->postings, ...array_merge( ...$chunk ) )
			);

			foreach ( $rows as $row ) {
				$key = (int) $row['term_id'] . ':' . (int) $row['first_post'];

				if ( isset( $targets[ $key ] ) ) {
					[ $term, $index ]                   = $targets[ $key ];
					$this->loaded[ $term ][ $index ][2] = (string) $row['postings'];
				}
			}
		}
	}

	public function occurrences( string $term, ?array $only = null ): iterable {
		if ( $only !== null && ! $only ) {
			return;
		}

		if ( $only !== null ) {
			$post_ids = array_map( intval( ... ), array_keys( $only ) );
			$max_post = max( $post_ids );

			if ( $this->has_loaded_up_to( $term, $max_post, require_bodies: true ) ) {
				yield from self::filter_blocks( $this->loaded[ $term ], $post_ids );

				return;
			}

			if ( $this->has_point_ids( $term, $only ) ) {
				yield from self::search_sparse_blocks( $this->point_blocks[ $term ], $post_ids );

				return;
			}

			$this->load( array( $term ), $only );

			if ( $this->has_loaded_up_to( $term, $max_post, require_bodies: true ) ) {
				yield from self::filter_blocks( $this->loaded[ $term ], $post_ids );
			} elseif ( isset( $this->point_blocks[ $term ] ) ) {
				yield from self::search_sparse_blocks( $this->point_blocks[ $term ], $post_ids );
			}

			return;
		}

		if ( ! $this->has_loaded_up_to( $term, null, require_bodies: true ) ) {
			$this->load_blocks_range( array( $term ), null );
		}

		foreach ( $this->loaded[ $term ] as $block ) {
			yield PostingBlock::decode_occurrences( $block[1], $block[2] );
		}
	}

	public function block_summaries( string $term ): array {
		if ( ! $this->has_loaded_up_to( $term, null, require_bodies: false ) ) {
			$this->load_summaries( array( $term ) );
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
		if ( $min_post === 0 && $max_post === PHP_INT_MAX ) {
			if ( ! $this->has_loaded_up_to( $term, null, require_bodies: true ) ) {
				$this->load_blocks_range( array( $term ), null );
			}

			foreach ( $this->loaded[ $term ] as $i => $block ) {
				if ( isset( $this->last_soa[ $term ] ) && $this->last_soa[ $term ][0] === $i ) {
					yield $this->last_soa[ $term ][1];
					continue;
				}

				$decoded                 = PostingBlock::decode_soa_tuple( $block[1], $block[2] );
				$this->last_soa[ $term ] = array( $i, $decoded );

				yield $decoded;
			}

			return;
		}

		if ( ! $this->has_loaded_up_to( $term, null, require_bodies: false ) ) {
			$this->load_summaries( array( $term ) );
		}

		$summaries = $this->block_summaries( $term );
		$needs_io  = false;

		foreach ( $this->loaded[ $term ] as $i => $block ) {
			$summary = $summaries[ $i ];

			if ( $summary->first_post > $max_post ) {
				break;
			}

			if ( $summary->last_post >= $min_post && $block[2] === null ) {
				$needs_io = true;
				break;
			}
		}

		if ( $needs_io ) {
			$this->load_range( array( $term ), $min_post, $max_post );
		}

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

			$decoded                 = PostingBlock::decode_soa_tuple( $block[1], $block[2] );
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
		return $this->occurrences[ $code ] ??= new IndexedOccurrence(
			( $code >> 26 ) & Posting::MOST_KINDS,
			( $code >> 16 ) & Posting::MOST_FIELDS,
			( $code >> 8 ) & 255,
			Posting::length( $code & 255 )
		);
	}

	private function load_metadata(): void {
		$cached = $this->cache->get_metadata();

		if ( $cached !== null ) {
			[ $this->fields, $this->kinds ] = $cached;

			return;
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
		$this->cache->set_metadata( $fields, $kinds );
	}

	private function has_loaded_up_to( string $term, ?int $max_post, bool $require_bodies ): bool {
		if ( ! array_key_exists( $term, $this->loaded ) ) {
			return false;
		}

		$until = $this->loaded_until[ $term ];

		if ( $until !== null && ( $max_post === null || $until < $max_post ) ) {
			return false;
		}

		if ( $require_bodies ) {
			foreach ( $this->loaded[ $term ] as $block ) {
				if ( $max_post !== null && $block[0] > $max_post ) {
					break;
				}

				if ( $block[2] === null ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * @param array<int, mixed> $only
	 */
	private function has_point_ids( string $term, array $only ): bool {
		return isset( $this->point_ids[ $term ] ) && ! array_diff_key( $only, $this->point_ids[ $term ] );
	}

	/**
	 * @param list<string> $terms
	 */
	private function resolve_term_ids( array $terms ): void {
		$unknown = array_values( array_filter( $terms, fn ( string $term ) => ! isset( $this->term_ids[ $term ] ) ) );

		if ( ! $unknown ) {
			return;
		}

		foreach ( $unknown as $term ) {
			$this->term_ids[ $term ]   = 0;
			$this->term_posts[ $term ] = 0;
		}

		foreach ( array_chunk( $unknown, 500 ) as $chunk ) {
			$rows = $this->db->rows(
				'SELECT id, term, posts FROM %i WHERE term IN (' . Database::marks( $chunk, '%s' ) . ')',
				array( $this->tables->terms, ...$chunk )
			);

			foreach ( $rows as $row ) {
				$text                      = (string) $row['term'];
				$this->term_ids[ $text ]   = (int) $row['id'];
				$this->term_posts[ $text ] = (int) $row['posts'];
			}
		}
	}

	/**
	 * @param non-empty-list<string> $terms
	 * @param non-empty-list<int>    $post_ids
	 */
	private function load_point_blocks( array $terms, array $post_ids ): void {
		$this->resolve_term_ids( $terms );

		$pairs = array();
		$args  = array();
		$by_id = array();

		foreach ( $terms as $term ) {
			$this->point_blocks[ $term ] ??= array();
			$this->point_ids[ $term ]    ??= array();
			$term_id                       = $this->term_ids[ $term ] ?? 0;

			if ( $term_id === 0 ) {
				continue;
			}

			$by_id[ $term_id ] = $term;

			foreach ( $post_ids as $post_id ) {
				if ( isset( $this->point_ids[ $term ][ $post_id ] ) ) {
					continue;
				}

				$pairs[] = '(SELECT term_id, first_post, summary, postings FROM %i WHERE term_id = %d AND first_post <= %d ORDER BY first_post DESC LIMIT 1)';
				array_push( $args, $this->tables->postings, $term_id, $post_id );
			}
		}

		if ( $pairs ) {
			$sql  = count( $pairs ) === 1 ? substr( $pairs[0], 1, -1 ) : implode( ' UNION ALL ', $pairs );
			$rows = $this->db->rows( $sql, $args );

			foreach ( $rows as $row ) {
				$term = $by_id[ (int) $row['term_id'] ];
				$this->point_blocks[ $term ][ (int) $row['first_post'] ] = array( (string) $row['summary'], (string) $row['postings'] );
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
	private function load_blocks_range( array $terms, ?int $max_post ): void {
		$fresh   = array();
		$extends = array();
		$hydrate = array();

		foreach ( $terms as $term ) {
			if ( $this->has_loaded_up_to( $term, $max_post, require_bodies: true ) ) {
				continue;
			}

			if ( ! array_key_exists( $term, $this->loaded ) ) {
				$fresh[] = $term;
			} elseif ( $this->has_loaded_up_to( $term, $max_post, require_bodies: false ) ) {
				$hydrate[] = $term;
			} else {
				$extends[ (int) $this->loaded_until[ $term ] ][] = $term;
			}
		}

		if ( $hydrate ) {
			$this->load_range( $hydrate, 0, $max_post ?? PHP_INT_MAX );
		}

		if ( $fresh ) {
			// Check persistent object cache for complete hot-term block lists before querying MariaDB.
			foreach ( $this->cache->get_postings( $fresh ) as $term => $blocks ) {
				$this->loaded[ $term ]       = $blocks;
				$this->loaded_until[ $term ] = null;
				unset( $this->point_blocks[ $term ], $this->point_ids[ $term ], $this->summaries[ $term ], $this->last_soa[ $term ] );
			}

			$fresh = array_values( array_filter( $fresh, fn ( string $term ) => ! array_key_exists( $term, $this->loaded ) ) );
		}

		if ( $fresh ) {
			$this->resolve_term_ids( $fresh );
			$found       = array_fill_keys( $fresh, array() );
			$by_id       = array();
			$full_ids    = array();
			$bounded_ids = array();
			$is_complete = array();
			$to_save     = array();

			foreach ( $fresh as $term ) {
				$id = $this->term_ids[ $term ] ?? 0;

				if ( $id === 0 ) {
					$is_complete[ $term ] = true;
					continue;
				}

				$by_id[ $id ] = $term;

				if ( $max_post === null || ( isset( $this->term_posts[ $term ] ) && $this->term_posts[ $term ] <= self::SINGLE_BLOCK_POSTS ) ) {
					$full_ids[]           = $id;
					$is_complete[ $term ] = true;
				} else {
					$bounded_ids[] = $id;
				}
			}

			if ( $full_ids && $bounded_ids && count( $full_ids ) + count( $bounded_ids ) <= 500 ) {
				$sql  = 'SELECT term_id, first_post, summary, postings FROM %i WHERE term_id IN (' . Database::marks( $full_ids, '%d' ) . ')'
					. ' UNION ALL '
					. 'SELECT term_id, first_post, summary, postings FROM %i WHERE term_id IN (' . Database::marks( $bounded_ids, '%d' ) . ') AND first_post <= %d'
					. ' ORDER BY term_id, first_post';
				$args = array( $this->tables->postings, ...$full_ids, $this->tables->postings, ...$bounded_ids, $max_post );

				foreach ( $this->db->rows( $sql, $args ) as $row ) {
					$term             = $by_id[ (int) $row['term_id'] ];
					$found[ $term ][] = array( (int) $row['first_post'], (string) $row['summary'], (string) $row['postings'] );
				}
			} else {
				foreach ( array_chunk( $full_ids, 500 ) as $chunk ) {
					$sql  = 'SELECT term_id, first_post, summary, postings FROM %i WHERE term_id IN (' . Database::marks( $chunk, '%d' ) . ') ORDER BY term_id, first_post';
					$args = array( $this->tables->postings, ...$chunk );

					foreach ( $this->db->rows( $sql, $args ) as $row ) {
						$term             = $by_id[ (int) $row['term_id'] ];
						$found[ $term ][] = array( (int) $row['first_post'], (string) $row['summary'], (string) $row['postings'] );
					}
				}

				foreach ( array_chunk( $bounded_ids, 500 ) as $chunk ) {
					$sql  = 'SELECT term_id, first_post, summary, postings FROM %i WHERE term_id IN (' . Database::marks( $chunk, '%d' ) . ') AND first_post <= %d ORDER BY term_id, first_post';
					$args = array( $this->tables->postings, ...$chunk, $max_post );

					foreach ( $this->db->rows( $sql, $args ) as $row ) {
						$term             = $by_id[ (int) $row['term_id'] ];
						$found[ $term ][] = array( (int) $row['first_post'], (string) $row['summary'], (string) $row['postings'] );
					}
				}
			}

			foreach ( $found as $term => $blocks ) {
				$complete                    = isset( $is_complete[ $term ] );
				$this->loaded[ $term ]       = $blocks;
				$this->loaded_until[ $term ] = $complete ? null : $max_post;
				unset( $this->point_blocks[ $term ], $this->point_ids[ $term ], $this->summaries[ $term ], $this->last_soa[ $term ] );

				if ( $complete ) {
					$to_save[ $term ] = $blocks;
				}
			}

			if ( $to_save ) {
				$this->cache->set_postings( $to_save );
			}
		}

		foreach ( $extends as $after => $group ) {
			$this->resolve_term_ids( $group );
			$by_id   = array();
			$to_save = array();

			foreach ( $group as $term ) {
				$id = $this->term_ids[ $term ] ?? 0;

				if ( $id > 0 ) {
					$by_id[ $id ] = $term;
				}
			}

			foreach ( array_chunk( array_keys( $by_id ), 500 ) as $chunk ) {
				$sql  = 'SELECT term_id, first_post, summary, postings FROM %i WHERE term_id IN (' . Database::marks( $chunk, '%d' ) . ') AND first_post > %d';
				$args = array( $this->tables->postings, ...$chunk, $after );

				if ( $max_post !== null ) {
					$sql   .= ' AND first_post <= %d';
					$args[] = $max_post;
				}

				$sql .= ' ORDER BY term_id, first_post';

				foreach ( $this->db->rows( $sql, $args ) as $row ) {
					$term                    = $by_id[ (int) $row['term_id'] ];
					$this->loaded[ $term ][] = array( (int) $row['first_post'], (string) $row['summary'], (string) $row['postings'] );
				}
			}

			foreach ( $group as $term ) {
				$this->loaded_until[ $term ] = $max_post;
				unset( $this->point_blocks[ $term ], $this->point_ids[ $term ], $this->summaries[ $term ], $this->last_soa[ $term ] );

				if ( $max_post === null ) {
					$to_save[ $term ] = $this->loaded[ $term ];
				}
			}

			if ( $to_save ) {
				$this->cache->set_postings( $to_save );
			}
		}
	}

	/**
	 * @param list<array{int, string, ?string}> $blocks   Sorted by first_post ascending.
	 * @param non-empty-list<int>               $post_ids Candidate post IDs.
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
				PostingBlock::search( $blocks[ $b ][1], $blocks[ $b ][2], $post_ids, $t, $t_count, $matched, $index );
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

			yield PostingBlock::decode_occurrences( $blocks[ $b ][1], $blocks[ $b ][2] );
		}
	}

	/**
	 * @param array<int, array{string, string}> $blocks   [summary, postings] by first_post, sorted ascending.
	 * @param non-empty-list<int>               $post_ids Candidate post IDs.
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

		foreach ( $blocks as [ $summary, $body ] ) {
			if ( $t >= $t_count ) {
				break;
			}

			PostingBlock::search( $summary, $body, $post_ids, $t, $t_count, $matched, $index );
		}

		if ( $matched ) {
			yield $matched;
		}
	}

	/**
	 * @param list<array{int, string, string, int}> $tuples
	 *
	 * @return list<IndexedTerm>
	 */
	private function hydrate_cached_terms( array $tuples ): array {
		$out = array();

		foreach ( $tuples as [ $id, $text, $stem, $posts ] ) {
			$this->term_ids[ $text ]   = $id;
			$this->term_posts[ $text ] = $posts;
			$out[]                     = new IndexedTerm( $text, $stem, $posts );
		}

		return $out;
	}

	/**
	 * @param list<int|string> $args
	 *
	 * @return list<array<string, string|null>>
	 */
	private function term_rows( string $which, array $args ): array {
		return $this->db->rows( "SELECT id, term, stem, posts FROM %i WHERE $which", array( $this->tables->terms, ...$args ) );
	}
}
