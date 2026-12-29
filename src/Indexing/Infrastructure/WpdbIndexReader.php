<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use FastSiteSearch\Indexing\Application\Contracts\IndexedField;
use FastSiteSearch\Indexing\Application\Contracts\IndexedKind;
use FastSiteSearch\Indexing\Application\Contracts\IndexedOccurrence;
use FastSiteSearch\Indexing\Application\Contracts\IndexedTerm;
use FastSiteSearch\Indexing\Application\Contracts\IndexReader;
use FastSiteSearch\Indexing\Domain\Blueprint;
use FastSiteSearch\Indexing\Domain\Posting;
use FastSiteSearch\Shared\Infrastructure\Database;

final class WpdbIndexReader implements IndexReader {

	/** @var array<int, IndexedField>|null */
	private ?array $fields = null;

	/** @var array<int, IndexedKind>|null */
	private ?array $kinds = null;

	/** @var array<int|string, list<string>> Packed postings by term. */
	private array $loaded = array();

	/** @var array<int, IndexedOccurrence> */
	private array $occurrences = array();

	public function __construct(
		private readonly Database $db,
		private readonly Tables $tables,
		private readonly Blueprint $blueprint,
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
		return $this->fields ??= array_map(
			fn ( array $row ) => new IndexedField( $row['name'], $row['length'] / $row['posts'] ),
			array_column( $this->db->rows( 'SELECT id, name, posts, length FROM %i WHERE posts > 0', array( $this->tables->fields ) ), null, 'id' )
		);
	}

	public function kinds(): array {
		return $this->kinds ??= array_map(
			fn ( array $row ) => new IndexedKind( $row['post_type'], $row['post_status'], (int) $row['posts'] ),
			array_column( $this->db->rows( 'SELECT id, post_type, post_status, posts FROM %i WHERE posts > 0', array( $this->tables->kinds ) ), null, 'id' )
		);
	}

	public function terms_with_stems( array $stems ): array {
		return $stems ? $this->terms( 'stem IN (' . Database::marks( $stems, '%s' ) . ')', $stems ) : array();
	}

	public function terms_starting_with( string $beginning, int $limit ): array {
		return $this->terms( 'term LIKE %s ORDER BY posts DESC, term LIMIT %d', array( addcslashes( $beginning, '%_\\' ) . '%', $limit ) );
	}

	public function terms_near( string $term, int $edits ): array {
		$near = ( new NearbyWords( $this->db, $this->tables->nearby ) )->near( $term, $edits );

		return $near ? $this->terms( 'term IN (' . Database::marks( $near, '%s' ) . ')', $near ) : array();
	}

	public function load( array $terms ): void {
		$missing = array_values( array_diff( array_unique( $terms ), array_map( strval( ... ), array_keys( $this->loaded ) ) ) );

		if ( ! $missing ) {
			return;
		}

		$this->loaded += array_fill_keys( $missing, array() );

		foreach ( $this->db->rows(
			'SELECT term, postings FROM %i WHERE term IN (' . Database::marks( $missing, '%s' ) . ') ORDER BY term, first_post',
			array( $this->tables->postings, ...$missing )
		) as $row ) {
			$this->loaded[ $row['term'] ][] = $row['postings'];
		}
	}

	public function occurrences( string $term ): iterable {
		$this->load( array( $term ) );

		foreach ( $this->loaded[ $term ] as $postings ) {
			yield unpack( 'V*', $postings );
		}
	}

	public function occurrence( int $code ): IndexedOccurrence {
		if ( ! isset( $this->occurrences[ $code ] ) ) {
			$posting                    = Posting::from( $code );
			$this->occurrences[ $code ] = new IndexedOccurrence( $posting->kind, $posting->field, $posting->frequency, $posting->length );
		}

		return $this->occurrences[ $code ];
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
