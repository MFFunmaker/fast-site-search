<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Application\Contracts\IndexedField;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexedKind;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexedOccurrence;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexedTerm;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexReader;
use IkesFastSiteSearch\Indexing\Domain\Blueprint;
use IkesFastSiteSearch\Indexing\Domain\Posting;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

final class WpdbIndexReader implements IndexReader {

	private readonly IndexCache $cache;

	private readonly PostingReader $postings;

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
		bool $retain_postings = true,
		?IndexCache $cache = null,
	) {
		$this->cache    = $cache ?? new IndexCache( $tables->terms );
		$this->postings = new PostingReader( $db, $tables->postings, $this->cache, $retain_postings );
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

	public function parts( array $terms, int $most ): array {
		return $this->postings->parts( $this->known( $terms ), $most );
	}

	public function load( array $terms, ?array $only = null, int $first = 0, int $last = PHP_INT_MAX ): void {
		$this->postings->load( $this->known( $terms ), $only, $first, $last );
	}

	public function occurrences( array $terms, ?array $only = null, int $first = 0, int $last = PHP_INT_MAX ): iterable {
		return $this->postings->of( $this->known( $terms ), $only, $first, $last );
	}

	public function release(): void {
		$this->postings->release();
	}

	public function occurrence( int $code ): IndexedOccurrence {
		$posting = Posting::from( $code );

		return new IndexedOccurrence( $posting->kind, $posting->field, $posting->frequency, $posting->length );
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

	/**
	 * @param list<string> $terms
	 *
	 * @return array<int|string, array{int, int}> Those that the index has: the number of each, and how many posts it is in.
	 */
	private function known( array $terms ): array {
		$unknown = array_values( array_filter( $terms, fn ( string $term ) => ! isset( $this->term_ids[ $term ] ) ) );

		foreach ( array_chunk( $unknown, 500 ) as $chunk ) {
			$rows              = $this->term_rows( 'term IN (' . Database::marks( $chunk, '%s' ) . ')', $chunk );
			$this->term_ids   += array_fill_keys( $chunk, 0 );
			$this->term_posts += array_fill_keys( $chunk, 0 );

			foreach ( $rows as $row ) {
				$this->term_ids[ (string) $row['term'] ]   = (int) $row['id'];
				$this->term_posts[ (string) $row['term'] ] = (int) $row['posts'];
			}
		}

		$known = array();

		foreach ( $terms as $term ) {
			if ( $this->term_ids[ $term ] > 0 ) {
				$known[ $term ] = array( $this->term_ids[ $term ], $this->term_posts[ $term ] );
			}
		}

		return $known;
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
