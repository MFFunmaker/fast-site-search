<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Application\Contracts\IndexedField;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexedKind;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexedOccurrence;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexedTerm;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexReader;
use IkesFastSiteSearch\Indexing\Domain\Blueprint;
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

	/**
	 * @var array<int, bool> Request-local memoization for per-post members-only checks.
	 */
	private array $members_only_map = array();

	/**
	 * @var array{r: string, f?: array<int|string, array{string, float|int}>, k?: array<int|string, array{string, string, int}>}|null
	 */
	private readonly ?array $snapshot;

	public function __construct(
		private readonly Database $db,
		private readonly Tables $tables,
		private readonly Blueprint $blueprint,
		bool $retain_postings = true,
		?IndexCache $cache = null,
	) {
		$this->snapshot = Catalog::read_snapshot( $tables->terms );
		$this->cache    = $cache ?? new IndexCache( $tables->terms, null, $this->snapshot['r'] ?? '' );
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
		return $this->members_only_map[ $post_id ] ??= (bool) $this->db->value( 'SELECT members_only FROM %i WHERE post_id = %d', array( $this->tables->posts, $post_id ) );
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
			if ( ! isset( $this->by_beginning[ "$beginning\0$limit" ] ) ) {
				$missing_beginnings[] = $beginning;
			}
		}

		if ( $missing_beginnings ) {
			foreach ( $this->cache->get_beginnings( $missing_beginnings, $limit ) as $beginning => $tuples ) {
				$this->by_beginning[ "$beginning\0$limit" ] = $this->hydrate_cached_terms( $tuples );
			}

			$missing_beginnings = array_values( array_filter( $missing_beginnings, fn ( string $beginning ) => ! isset( $this->by_beginning[ "$beginning\0$limit" ] ) ) );
		}

		if ( ( ! $missing_stems && ! $missing_beginnings ) || count( $missing_stems ) > 500 ) {
			return;
		}

		$args = array();

		if ( $missing_stems && ! $missing_beginnings ) {
			$sql = 'SELECT 0 AS grp, t.id, t.term, t.stem, t.posts, p.first_post, p.postings FROM %i t LEFT JOIN %i p ON p.term_id = t.id AND t.posts <= %d WHERE t.stem IN (' . Database::marks( $missing_stems, '%s' ) . ')';
			array_push( $args, $this->tables->terms, $this->tables->postings, Blocks::MOST_POSTINGS, ...$missing_stems );
		} elseif ( ! $missing_stems && count( $missing_beginnings ) === 1 ) {
			$beginning = $missing_beginnings[0];

			if ( mb_strlen( $beginning ) === 2 ) {
				$sql = "SELECT 1 AS grp, d.id, d.term, '' AS stem, d.posts, p.first_post, p.postings FROM (SELECT id, term, posts FROM %i WHERE prefix = %s ORDER BY posts DESC, term DESC LIMIT %d) d LEFT JOIN %i p ON p.term_id = d.id AND d.posts <= %d";
				array_push( $args, $this->tables->terms, $beginning, $limit, $this->tables->postings, Blocks::MOST_POSTINGS );
			} else {
				$sql = 'SELECT 1 AS grp, d.id, d.term, d.stem, d.posts, p.first_post, p.postings FROM (SELECT id, term, stem, posts FROM %i WHERE term LIKE %s ORDER BY posts DESC, term LIMIT %d) d LEFT JOIN %i p ON p.term_id = d.id AND d.posts <= %d';
				array_push( $args, $this->tables->terms, addcslashes( $beginning, '%_\\' ) . '%', $limit, $this->tables->postings, Blocks::MOST_POSTINGS );
			}
		} else {
			$branches = array();

			if ( $missing_stems ) {
				// Branch 0 has no LIMIT so omitting outer parens keeps UNION ALL portable across MariaDB, MySQL, and SQLite.
				$branches[] = 'SELECT 0 AS grp, id, term, stem, posts FROM %i WHERE stem IN (' . Database::marks( $missing_stems, '%s' ) . ')';
				array_push( $args, $this->tables->terms, ...$missing_stems );
			}

			foreach ( $missing_beginnings as $index => $beginning ) {
				$grp = $index + 1;

				if ( mb_strlen( $beginning ) === 2 ) {
					$branches[] = "SELECT * FROM (SELECT %d AS grp, id, term, '' AS stem, posts FROM %i WHERE prefix = %s ORDER BY posts DESC, term DESC LIMIT %d) b$grp";
					array_push( $args, $grp, $this->tables->terms, $beginning, $limit );
				} else {
					$branches[] = "SELECT * FROM (SELECT %d AS grp, id, term, stem, posts FROM %i WHERE term LIKE %s ORDER BY posts DESC, term LIMIT %d) b$grp";
					array_push( $args, $grp, $this->tables->terms, addcslashes( $beginning, '%_\\' ) . '%', $limit );
				}
			}

			$sql = 'SELECT d.grp, d.id, d.term, d.stem, d.posts, p.first_post, p.postings FROM ( ' . implode( ' UNION ALL ', $branches ) . ' ) d LEFT JOIN %i p ON p.term_id = d.id AND d.posts <= %d';
			array_push( $args, $this->tables->postings, Blocks::MOST_POSTINGS );
		}

		$found_stems      = array_fill_keys( $missing_stems, array() );
		$save_stems       = array_fill_keys( $missing_stems, array() );
		$found_beginnings = array_fill( 0, count( $missing_beginnings ), array() );
		$save_beginnings  = array_fill( 0, count( $missing_beginnings ), array() );
		$seen_in_grp      = array();
		$primed_blocks    = array();

		foreach ( $this->db->rows( $sql, $args ) as $row ) {
			$grp   = (int) $row['grp'];
			$id    = (int) $row['id'];
			$posts = (int) $row['posts'];

			if ( $posts <= Blocks::MOST_POSTINGS && $row['first_post'] !== null && $row['postings'] !== null ) {
				$primed_blocks[ $id ][ (int) $row['first_post'] ] = (string) $row['postings'];
			}

			if ( isset( $seen_in_grp[ $grp ][ $id ] ) ) {
				continue;
			}

			$seen_in_grp[ $grp ][ $id ] = true;
			$text                       = (string) $row['term'];
			$stem                       = (string) $row['stem'];
			$this->term_ids[ $text ]    = $id;
			$this->term_posts[ $text ]  = $posts;
			$term                       = new IndexedTerm( $text, $stem, $posts );
			$tuple                      = array( $id, $text, $stem, $posts );

			if ( $grp === 0 ) {
				$found_stems[ $stem ][] = $term;
				$save_stems[ $stem ][]  = $tuple;
			} else {
				$index                        = $grp - 1;
				$found_beginnings[ $index ][] = $term;
				$save_beginnings[ $index ][]  = $tuple;
			}
		}

		if ( $primed_blocks ) {
			$this->postings->prime_many( $primed_blocks );
		}

		if ( $missing_stems ) {
			$this->by_stem += $found_stems;
			$this->cache->set_stems( $save_stems );
		}

		if ( $missing_beginnings ) {
			$to_save_beginnings = array();

			foreach ( $missing_beginnings as $index => $beginning ) {
				$is_two = mb_strlen( $beginning ) === 2;

				usort(
					$found_beginnings[ $index ],
					static function ( IndexedTerm $a, IndexedTerm $b ) use ( $is_two ): int {
						$by_posts = $b->posts <=> $a->posts;

						return $by_posts !== 0 ? $by_posts : ( $is_two ? strcmp( $b->text, $a->text ) : strcmp( $a->text, $b->text ) );
					}
				);
				usort(
					$save_beginnings[ $index ],
					static function ( array $a, array $b ) use ( $is_two ): int {
						$by_posts = $b[3] <=> $a[3];

						return $by_posts !== 0 ? $by_posts : ( $is_two ? strcmp( $b[1], $a[1] ) : strcmp( $a[1], $b[1] ) );
					}
				);

				$this->by_beginning[ "$beginning\0$limit" ] = $found_beginnings[ $index ];
				$to_save_beginnings[ $beginning ]           = $save_beginnings[ $index ];
			}

			$this->cache->set_beginnings( $to_save_beginnings, $limit );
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

	public function score_codes( array $codes, array $allowed_kinds, array $field_weight, array $field_base, array $field_slope ): array {
		$out = array();

		if ( PHP_INT_SIZE >= 8 ) {
			$kind_mask = 0;

			foreach ( $allowed_kinds as $kind_id => $allowed ) {
				if ( $allowed && $kind_id >= 0 && $kind_id <= Posting::MOST_KINDS ) {
					$kind_mask |= ( 1 << $kind_id );
				}
			}

			foreach ( $codes as $code ) {
				$kind = ( $code >> 26 ) & Posting::MOST_KINDS;

				if ( ! ( ( $kind_mask >> $kind ) & 1 ) ) {
					$out[ $code ] = 0.0;
					continue;
				}

				$field = ( $code >> 16 ) & Posting::MOST_FIELDS;

				if ( ! isset( $field_weight[ $field ] ) ) {
					$out[ $code ] = 0.0;
					continue;
				}

				$freq         = ( $code >> 8 ) & 255;
				$out[ $code ] = $field_weight[ $field ] * $freq / ( $field_base[ $field ] + $field_slope[ $field ] * Posting::LENGTHS[ $code & 255 ] );
			}

			return $out;
		}

		foreach ( $codes as $code ) {
			$kind = ( $code >> 26 ) & Posting::MOST_KINDS;

			if ( empty( $allowed_kinds[ $kind ] ) ) {
				$out[ $code ] = 0.0;
				continue;
			}

			$field = ( $code >> 16 ) & Posting::MOST_FIELDS;

			if ( ! isset( $field_weight[ $field ] ) ) {
				$out[ $code ] = 0.0;
				continue;
			}

			$freq         = ( $code >> 8 ) & 255;
			$out[ $code ] = $field_weight[ $field ] * $freq / ( $field_base[ $field ] + $field_slope[ $field ] * Posting::LENGTHS[ $code & 255 ] );
		}

		return $out;
	}

	private function load_metadata(): void {
		if ( isset( $this->snapshot['f'], $this->snapshot['k'] ) && is_array( $this->snapshot['f'] ) && is_array( $this->snapshot['k'] ) ) {
			$fields = array();
			$kinds  = array();

			foreach ( $this->snapshot['f'] as $id => $entry ) {
				if ( is_array( $entry ) && isset( $entry[0], $entry[1] ) ) {
					$fields[ (int) $id ] = new IndexedField( (string) $entry[0], (float) $entry[1] );
				}
			}

			foreach ( $this->snapshot['k'] as $id => $entry ) {
				if ( is_array( $entry ) && isset( $entry[0], $entry[1], $entry[2] ) ) {
					$kinds[ (int) $id ] = new IndexedKind( (string) $entry[0], (string) $entry[1], (int) $entry[2] );
				}
			}

			$this->fields = $fields;
			$this->kinds  = $kinds;

			return;
		}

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
