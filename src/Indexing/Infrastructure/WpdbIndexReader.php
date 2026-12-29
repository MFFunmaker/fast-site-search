<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use FastSiteSearch\Core\Infrastructure\Database;
use FastSiteSearch\Indexing\Application\Contracts\IndexedField;
use FastSiteSearch\Indexing\Application\Contracts\IndexedTerm;
use FastSiteSearch\Indexing\Application\Contracts\IndexReader;
use FastSiteSearch\Language\Domain\Trigrams;

final class WpdbIndexReader implements IndexReader {

	/** @var list<array<string, string|null>>|null A few rows, read once per search. */
	private ?array $field_rows = null;

	public function __construct(
		private readonly Database $db,
		private readonly Tables $tables,
		private readonly SearchablePosts $searchable,
	) {}

	public function is_ready(): bool {
		return (bool) get_option( Tables::READY_OPTION );
	}

	public function post_types(): array {
		return $this->searchable->types();
	}

	/**
	 * As many as have the field that most have. Counting the posts would take longer on a larger site.
	 */
	public function posts(): int {
		return max( array( 0, ...array_map( intval( ... ), array_column( $this->field_rows(), 'posts' ) ) ) );
	}

	public function fields(): array {
		return array_map(
			fn ( array $row ) => new IndexedField( (int) $row['id'], $row['name'], $row['length'] / $row['posts'] ),
			$this->field_rows(),
		);
	}

	public function terms_with_stems( array $stems ): array {
		return $this->terms( "SELECT id, term, stem, posts FROM {$this->tables->terms} WHERE stem IN ({$this->db->strings( $stems )}) AND posts > 0" );
	}

	public function terms_starting_with( string $beginning, int $limit ): array {
		return $this->terms(
			"SELECT id, term, stem, posts FROM {$this->tables->terms}
			WHERE term LIKE {$this->db->string( addcslashes( $beginning, '%_\\' ) . '%' )} AND posts > 0
			ORDER BY posts DESC LIMIT $limit"
		);
	}

	/**
	 * Swapping two letters changes four trigrams, and any other edit at most three. So a term within reach has all but
	 * that many of the word's trigrams (after Gravano et al., Approximate string joins in a database (almost) for free,
	 * VLDB 2001), and no other term is read from the terms table.
	 */
	public function terms_resembling( string $term, int $edits, int $limit ): array {
		$trigrams = Trigrams::of( $term );
		$count    = count( $trigrams );
		$shared   = max( 1, $count - 4 * $edits );
		$shortest = mb_strlen( $term ) - $edits;
		$longest  = mb_strlen( $term ) + $edits;

		return $this->terms(
			"SELECT t.id, t.term, t.stem, t.posts
			FROM (
				SELECT term_id, COUNT(*) / ( $count + length + 1 - COUNT(*) ) AS likeness
				FROM {$this->tables->trigrams}
				WHERE trigram IN ({$this->db->strings( $trigrams )}) AND length BETWEEN $shortest AND $longest
				GROUP BY term_id, length HAVING COUNT(*) >= $shared
				ORDER BY likeness DESC LIMIT $limit
			) near
			JOIN {$this->tables->terms} t ON t.id = near.term_id
			WHERE t.posts > 0"
		);
	}

	public function has_post_with( array $term_groups, array $field_ids, array $post_types ): bool {
		$fields = $this->db->ids( $field_ids );
		$groups = array_map( $this->db->ids( ... ), $term_groups );
		$first  = array_shift( $groups );
		$where  = array( "p.term_id IN ($first) AND p.field_id IN ($fields)" );

		foreach ( $groups as $ids ) {
			$where[] = "EXISTS ( SELECT 1 FROM {$this->tables->postings} o WHERE o.term_id IN ($ids) AND o.post_id = p.post_id AND o.field_id IN ($fields) )";
		}

		if ( $post_types ) {
			$where[] = "EXISTS ( SELECT 1 FROM {$this->tables->entries} e WHERE e.post_id = p.post_id AND e.post_type IN ({$this->db->strings( $post_types )}) )";
		}

		return $this->db->number( "SELECT 1 FROM {$this->tables->postings} p WHERE " . implode( ' AND ', $where ) . ' LIMIT 1' ) === 1;
	}

	public function postings(): string {
		return $this->tables->postings;
	}

	/**
	 * @return list<IndexedTerm>
	 */
	private function terms( string $sql ): array {
		return array_map(
			fn ( array $row ) => new IndexedTerm( (int) $row['id'], $row['term'], $row['stem'], (int) $row['posts'] ),
			$this->db->rows( $sql ),
		);
	}

	/**
	 * @return list<array<string, string|null>>
	 */
	private function field_rows(): array {
		return $this->field_rows ??= $this->db->rows( "SELECT id, name, posts, length FROM {$this->tables->fields} WHERE posts > 0 AND length > 0" );
	}
}
