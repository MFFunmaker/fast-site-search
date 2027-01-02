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

	private readonly PostingReader $postings;

	private readonly TermPages $pages;

	private readonly WordLists $words;

	/**
	 * @var array<int, IndexedField>|null
	 */
	private ?array $fields = null;

	/**
	 * @var array<int, IndexedKind>|null
	 */
	private ?array $kinds = null;

	private ?string $revision = null;

	/**
	 * @var array<int|string, array{int, int}> By term: its number, and in how many posts it is. A term with few postings has a
	 *     number below 0, which only says where they are in $lists, and one that isn't there has 0.
	 */
	private array $known = array();

	/**
	 * @var array<int, array{int, array<int, int>, null, array<int, int>}> Where terms occur that are in few posts.
	 */
	private array $lists = array();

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

	public function __construct(
		private readonly Database $db,
		private readonly Tables $tables,
		private readonly Blueprint $blueprint,
		bool $retain_postings = true,
	) {
		$this->postings = new PostingReader( $db, $tables->postings, $retain_postings );
		$this->pages    = new TermPages( $db, $tables->terms );
		$this->words    = new WordLists( $db, $tables->words );
	}

	public function revision(): string {
		if ( $this->revision === null ) {
			$this->load_catalog();
		}

		return $this->revision;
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
		$post_ids = $this->db->column( 'SELECT post_id FROM %i WHERE hidden IN (%d,%d) ORDER BY post_id', array( $this->tables->posts, Tables::MEMBERS_ONLY, Tables::MEMBERS_ONLY | Tables::KEPT_OUT ) );

		// Of a post that waits to be read nobody has asked yet.
		if ( MembersOnly::is_active() ) {
			array_push( $post_ids, ...$this->db->column( 'SELECT post_id FROM %i', array( $this->tables->changes ) ) );
		}

		return array_values( array_unique( array_map( intval( ... ), $post_ids ) ) );
	}

	public function is_members_only( int $post_id ): bool {
		if ( ! isset( $this->members_only_map[ $post_id ] ) ) {
			$hidden = $this->db->value( 'SELECT hidden FROM %i WHERE post_id = %d', array( $this->tables->posts, $post_id ) );

			// Of a post that isn't in the index, or waits to be read, nobody has asked yet.
			$this->members_only_map[ $post_id ] = (int) $hidden & Tables::MEMBERS_ONLY
				|| ( MembersOnly::is_active() && ( $hidden === null || $this->db->value( 'SELECT post_id FROM %i WHERE post_id = %d', array( $this->tables->changes, $post_id ) ) ) );
		}

		return $this->members_only_map[ $post_id ];
	}

	public function kept_out(): ?string {
		$kept_out = "SELECT post_id FROM {$this->tables->posts} WHERE hidden >= " . Tables::KEPT_OUT;

		// WordPress keeps what a statement has found until a post changes. With this it also notices when the index changes.
		return $this->db->value( "$kept_out LIMIT 1" ) === null ? null : "$kept_out /* {$this->revision()} */";
	}

	public function fields(): array {
		if ( $this->fields === null ) {
			$this->load_catalog();
		}

		return $this->fields;
	}

	public function kinds(): array {
		if ( $this->kinds === null ) {
			$this->load_catalog();
		}

		return $this->kinds;
	}

	public function prefetch_terms( array $stems, array $beginnings, int $limit ): void {
		$this->pages->read( $stems, $beginnings );
	}

	public function terms_with_stems( array $stems ): array {
		$stems   = array_values( array_unique( $stems ) );
		$missing = array_values( array_filter( $stems, fn ( string $stem ) => ! isset( $this->by_stem[ $stem ] ) ) );

		if ( $missing ) {
			$forms = array_map( fn ( StoredTerm $stem ) => $stem->forms, $this->pages->find( $missing ) );

			foreach ( $forms as $stem => $of_stem ) {
				$forms[ $stem ] = array_map( fn ( string $form ) => StoredTerm::from_form( $form, (string) $stem ), $of_stem );
			}

			// Mostly they are on the same page as their stem.
			$found = $this->pages->find( array_merge( ...array_values( $forms ) ) );

			foreach ( $missing as $stem ) {
				$stem_terms = array();

				foreach ( $forms[ $stem ] ?? array() as $term ) {
					// A concurrent write may have deleted or emptied a form on another page between the two reads.
					if ( isset( $found[ $term ] ) && $found[ $term ]->posts > 0 ) {
						$stem_terms[] = new IndexedTerm( $term, $stem, $found[ $term ]->posts );
					}
				}

				$this->by_stem[ $stem ] = $stem_terms;
			}
		}

		return array_merge( ...array_map( fn ( string $stem ) => $this->by_stem[ $stem ], $stems ) );
	}

	public function terms_starting_with( string $beginning, int $limit ): array {
		$key = "$beginning\0$limit";

		if ( ! isset( $this->by_beginning[ $key ] ) ) {
			$posts = $this->pages->beginning_with( $beginning );

			if ( mb_strlen( $beginning ) === 2 ) {
				$posts = array_reverse( $posts, true );
			}

			arsort( $posts, SORT_NUMERIC );
			$posts = array_slice( $posts, 0, $limit, true );

			$this->by_beginning[ $key ] = array_map( fn ( int|string $term, int $of_term ) => new IndexedTerm( (string) $term, '', $of_term ), array_keys( $posts ), $posts );
		}

		return $this->by_beginning[ $key ];
	}

	public function terms_near( string $term, int $edits ): array {
		$key = "$term\0$edits";

		if ( ! isset( $this->by_near[ $key ] ) ) {
			$found = $this->pages->find( $this->words->near( $term, $edits ) );
			$near  = array();

			foreach ( $found as $word => $stored ) {
				// Stem-only entries have no posts of their own and must not suppress valid typo corrections.
				if ( $stored->posts > 0 ) {
					$near[] = new IndexedTerm( (string) $word, '', $stored->posts );
				}
			}

			$this->by_near[ $key ] = $near;
		}

		return $this->by_near[ $key ];
	}

	public function parts( array $terms, int $most ): array {
		return $this->postings->parts( $this->known( $terms ), $most );
	}

	public function load( array $terms, ?array $only = null, int $first = 0, int $last = PHP_INT_MAX ): void {
		$this->postings->load( array_filter( $this->known( $terms ), fn ( array $term ) => $term[0] > 0 ), $only, $first, $last );
	}

	public function occurrences( array $terms, ?array $only = null, int $first = 0, int $last = PHP_INT_MAX ): iterable {
		$this->load( $terms, $only, $first, $last );
		$in_blocks = array();

		foreach ( $this->known( $terms ) as $term => $known ) {
			if ( $known[0] > 0 ) {
				$in_blocks[ $term ] = $known;
				continue;
			}

			if ( $in_blocks ) {
				yield from $this->postings->of( $in_blocks, $only, $first, $last );
				$in_blocks = array();
			}

			yield $term => $first > 0 || $last < PHP_INT_MAX ? PostingReader::cut( $this->lists[ $known[0] ], $first, $last ) : $this->lists[ $known[0] ];
		}

		if ( $in_blocks ) {
			yield from $this->postings->of( $in_blocks, $only, $first, $last );
		}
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

	/**
	 * Reads what Catalog has written, all in one statement, so that the revision is that of the numbers.
	 */
	private function load_catalog(): void {
		$rows     = $this->db->rows(
			"SELECT 'f' AS kind, id, name AS a, '' AS b, posts, length FROM %i WHERE posts > 0 OR id = %d
			UNION ALL
			SELECT 'k' AS kind, id, post_type AS a, post_status AS b, posts, 0 AS length FROM %i WHERE posts > 0",
			array( $this->tables->fields, Catalog::REVISION, $this->tables->kinds )
		);
		$fields   = array();
		$kinds    = array();
		$revision = '0';

		foreach ( $rows as $row ) {
			$id    = (int) $row['id'];
			$posts = (int) $row['posts'];

			if ( $row['kind'] === 'k' ) {
				$kinds[ $id ] = new IndexedKind( (string) $row['a'], (string) $row['b'], $posts );
			} elseif ( $id === Catalog::REVISION ) {
				$revision = (string) $row['length'];
			} else {
				$fields[ $id ] = new IndexedField( (string) $row['a'], (float) $row['length'] / $posts );
			}
		}

		$this->fields   = $fields;
		$this->kinds    = $kinds;
		$this->revision = "{$this->tables->fields}:$revision";
	}

	/**
	 * @param list<string> $terms
	 *
	 * @return array<int|string, array{int, int}> Those that the index has: the number of each, and how many posts it is in.
	 */
	private function known( array $terms ): array {
		$unknown = array_values( array_filter( $terms, fn ( string $term ) => ! isset( $this->known[ $term ] ) ) );

		if ( $unknown ) {
			$found = $this->pages->find( $unknown );

			foreach ( $unknown as $term ) {
				$stored = $found[ $term ] ?? new StoredTerm();
				$number = $stored->id;

				if ( $stored->postings !== '' ) {
					$number                 = -1 - count( $this->lists );
					$this->lists[ $number ] = PostingBlock::list( $stored->postings );
				}

				$this->known[ $term ] = array( $number, $stored->posts );
			}
		}

		$known = array();

		foreach ( $terms as $term ) {
			if ( $this->known[ $term ][0] !== 0 ) {
				$known[ $term ] = $this->known[ $term ];
			}
		}

		return $known;
	}
}
