<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use FastSiteSearch\Core\Infrastructure\Database;
use FastSiteSearch\Indexing\Domain\Entry;
use FastSiteSearch\Indexing\Domain\Index;
use FastSiteSearch\Language\Domain\Stemmer;
use FastSiteSearch\Language\Domain\Trigrams;
use Throwable;

final class WpdbIndex implements Index {

	/** How many rows one INSERT writes. */
	private const int ROWS = 2000;

	/** The largest number a SMALLINT column holds. */
	private const int MOST = 65535;

	/** How many term ids to remember between batches: a build meets the same words again and again. */
	private const int REMEMBERED = 100_000;

	/** @var array<int|string, int> Ids by term. */
	private array $term_ids = array();

	public function __construct(
		private readonly Database $db,
		private readonly Tables $tables,
		private readonly Stemmer $stemmer,
	) {}

	public function put( array $entries ): void {
		if ( ! $entries ) {
			return;
		}

		try {
			$this->db->transaction(
				function () use ( $entries ) {
					$this->forget( array_map( fn ( Entry $entry ) => $entry->post_id, $entries ) );
					$this->write( $entries );
				}
			);
		} catch ( Throwable $error ) {
			// The ids of terms this batch added went with it.
			$this->term_ids = array();
			throw $error;
		}
	}

	public function remove( array $post_ids ): void {
		if ( $post_ids ) {
			$this->db->transaction( fn () => $this->forget( $post_ids ) );
		}
	}

	public function settle(): void {
		$this->db->run(
			"UPDATE {$this->tables->terms} t
			LEFT JOIN ( SELECT term_id, COUNT(DISTINCT post_id) AS posts FROM {$this->tables->postings} GROUP BY term_id ) c ON c.term_id = t.id
			SET t.posts = COALESCE( c.posts, 0 )"
		);
		$this->db->rows( "ANALYZE TABLE {$this->tables->terms}, {$this->tables->trigrams}, {$this->tables->postings}, {$this->tables->entries}" );

		update_option( Tables::READY_OPTION, '1', true );
	}

	/**
	 * @param list<int> $post_ids
	 */
	private function forget( array $post_ids ): void {
		$ids = $this->db->column( "SELECT post_id FROM {$this->tables->entries} WHERE post_id IN ({$this->db->ids( $post_ids )})" );

		if ( ! $ids ) {
			return;
		}

		$ids = $this->db->ids( $ids );

		$this->db->run(
			"UPDATE {$this->tables->fields} f
			JOIN (
				SELECT field_id, COUNT(*) AS posts, SUM( length ) AS length
				FROM ( SELECT field_id, post_id, MAX( length ) AS length FROM {$this->tables->postings} WHERE post_id IN ($ids) GROUP BY field_id, post_id ) AS one
				GROUP BY field_id
			) AS gone ON gone.field_id = f.id
			SET f.posts = f.posts - gone.posts, f.length = f.length - gone.length"
		);
		$this->db->run( "DELETE FROM {$this->tables->postings} WHERE post_id IN ($ids)" );
		$this->db->run( "DELETE FROM {$this->tables->entries} WHERE post_id IN ($ids)" );
	}

	/**
	 * @param non-empty-list<Entry> $entries
	 */
	private function write( array $entries ): void {
		$term_ids  = $this->term_ids( $entries );
		$field_ids = $this->field_ids( $entries );
		$postings  = array();
		$totals    = array();

		foreach ( $entries as $entry ) {
			foreach ( $entry->counts as $field => $counts ) {
				$field_id = $field_ids[ $field ];
				$length   = min( self::MOST, array_sum( $counts ) );

				$totals[ $field_id ]['posts']  = ( $totals[ $field_id ]['posts'] ?? 0 ) + 1;
				$totals[ $field_id ]['length'] = ( $totals[ $field_id ]['length'] ?? 0 ) + $length;

				foreach ( $counts as $term => $count ) {
					$postings[] = array( $term_ids[ $term ], $entry->post_id, $field_id, min( self::MOST, $count ), $length );
				}
			}
		}

		// InnoDB writes rows fastest in primary key order.
		sort( $postings );

		$this->insert( $this->tables->entries, 'post_id, post_type', array_map( fn ( Entry $entry ) => $entry->post_id . ',' . $this->db->string( $entry->post_type ), $entries ) );
		$this->insert( $this->tables->postings, 'term_id, post_id, field_id, frequency, length', array_map( fn ( array $row ) => implode( ',', $row ), $postings ) );

		foreach ( $totals as $field_id => $total ) {
			$this->db->run( "UPDATE {$this->tables->fields} SET posts = posts + {$total['posts']}, length = length + {$total['length']} WHERE id = $field_id" );
		}
	}

	/**
	 * The ids of all terms in the entries, adding those that are new to the site.
	 *
	 * @param non-empty-list<Entry> $entries
	 *
	 * @return array<int|string, int>
	 */
	private function term_ids( array $entries ): array {
		$terms = array();

		foreach ( $entries as $entry ) {
			foreach ( $entry->counts as $counts ) {
				$terms += $counts;
			}
		}

		if ( count( $this->term_ids ) > self::REMEMBERED ) {
			$this->term_ids = array();
		}

		$this->remember( array_keys( array_diff_key( $terms, $this->term_ids ) ) );

		$new = array_keys( array_diff_key( $terms, $this->term_ids ) );

		if ( $new ) {
			$this->insert(
				$this->tables->terms,
				'term, stem',
				array_map( fn ( int|string $term ) => $this->db->string( $term ) . ',' . $this->db->string( $this->stemmer->stem( (string) $term ) ), $new ),
			);
			$this->remember( $new );

			$trigrams = array();

			foreach ( $new as $term ) {
				$length = mb_strlen( (string) $term );

				foreach ( Trigrams::of( (string) $term ) as $trigram ) {
					$trigrams[] = $this->db->string( $trigram ) . ",$length," . $this->term_ids[ $term ];
				}
			}

			sort( $trigrams );
			$this->insert( $this->tables->trigrams, 'trigram, length, term_id', $trigrams );
		}

		// A search skips terms without posts, so one that is used again must not wait for settle().
		$this->db->run( "UPDATE {$this->tables->terms} SET posts = 1 WHERE posts = 0 AND id IN ({$this->db->ids( array_intersect_key( $this->term_ids, $terms ) )})" );

		return $this->term_ids;
	}

	/**
	 * @param list<int|string> $terms
	 */
	private function remember( array $terms ): void {
		foreach ( array_chunk( $terms, self::ROWS ) as $chunk ) {
			foreach ( $this->db->rows( "SELECT id, term FROM {$this->tables->terms} WHERE term IN ({$this->db->strings( $chunk )})" ) as $row ) {
				$this->term_ids[ $row['term'] ] = (int) $row['id'];
			}
		}
	}

	/**
	 * @param non-empty-list<Entry> $entries
	 *
	 * @return array<string, int>
	 */
	private function field_ids( array $entries ): array {
		$names = array_keys( array_merge( ...array_map( fn ( Entry $entry ) => $entry->counts, $entries ) ) );
		$sql   = "SELECT id, name FROM {$this->tables->fields} WHERE name IN ({$this->db->strings( $names )})";
		$ids   = array_column( $this->db->rows( $sql ), 'id', 'name' );
		$new   = array_diff( $names, array_keys( $ids ) );

		if ( $new ) {
			$this->insert( $this->tables->fields, 'name', array_map( $this->db->string( ... ), $new ) );
			$ids = array_column( $this->db->rows( $sql ), 'id', 'name' );
		}

		return array_map( intval( ... ), $ids );
	}

	/**
	 * @param array<string> $rows Each row's values, ready for SQL.
	 */
	private function insert( string $table, string $columns, array $rows ): void {
		foreach ( array_chunk( $rows, self::ROWS ) as $chunk ) {
			$this->db->run( "INSERT INTO $table ($columns) VALUES (" . implode( '),(', $chunk ) . ')' );
		}
	}
}
