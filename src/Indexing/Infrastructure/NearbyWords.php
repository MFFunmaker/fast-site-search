<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use FastSiteSearch\Indexing\Domain\Deletions;
use FastSiteSearch\Shared\Infrastructure\Database;

/**
 * The terms, filed under what is left of them when letters are taken out, so that a misspelled word leads to those that
 * may have been meant. What is left becomes a number. A few others have the same one, but whoever looks for a word has
 * to compare what comes back in any case.
 */
final readonly class NearbyWords {

	/** The numbers have twenty bits. */
	public const int PLACES = 1 << 20;

	public function __construct(
		private Database $db,
		private string $table,
	) {}

	/**
	 * @return list<int> Where the term is filed.
	 */
	public static function places( string $term ): array {
		$edits = Deletions::edits_for( $term );

		return $edits ? self::places_within( $term, $edits ) : array();
	}

	/**
	 * @param list<string> $added   Terms that the index did not have.
	 * @param list<string> $removed Terms that it no longer has.
	 */
	public function change( array $added, array $removed ): void {
		$added   = self::by_place( $added );
		$removed = self::by_place( $removed );

		foreach ( array_chunk( $added + $removed, 1000, true ) as $chunk ) {
			$before = array_column( $this->rows( array_keys( $chunk ) ), 'terms', 'place' );
			$rows   = array();
			$empty  = array();

			foreach ( array_keys( $chunk ) as $place ) {
				$terms = isset( $before[ $place ] ) ? explode( ' ', $before[ $place ] ) : array();
				$terms = array_unique( array( ...array_diff( $terms, $removed[ $place ] ?? array() ), ...$added[ $place ] ?? array() ) );

				if ( $terms ) {
					$rows[ $place ] = implode( ' ', $terms );
				} else {
					$empty[] = $place;
				}
			}

			$this->save( $rows );

			if ( $empty ) {
				$this->db->run( 'DELETE FROM %i WHERE place IN (' . Database::marks( $empty, '%d' ) . ')', array( $this->table, ...$empty ) );
			}
		}
	}

	/**
	 * @param array<int, string> $places Terms with spaces between them, by place.
	 */
	public function save( array $places ): void {
		$this->db->insert( 'REPLACE INTO %i (place, terms)', array( $this->table ), '(%d,%s)', array_map( null, array_keys( $places ), array_values( $places ) ) );
	}

	/**
	 * @return list<string> All terms within so many edits, and some others.
	 */
	public function near( string $term, int $edits ): array {
		$length = mb_strlen( $term );
		$terms  = array();

		foreach ( $this->rows( self::places_within( $term, $edits ) ) as $row ) {
			foreach ( explode( ' ', $row['terms'] ) as $near ) {
				if ( abs( mb_strlen( $near ) - $length ) <= $edits ) {
					$terms[ $near ] = $near;
				}
			}
		}

		return array_values( $terms );
	}

	/**
	 * @param non-empty-list<int> $places
	 *
	 * @return list<array<string, string>>
	 */
	private function rows( array $places ): array {
		return $this->db->rows( 'SELECT place, terms FROM %i WHERE place IN (' . Database::marks( $places, '%d' ) . ')', array( $this->table, ...$places ) );
	}

	/**
	 * @param list<string> $terms
	 *
	 * @return array<int, list<string>>
	 */
	private static function by_place( array $terms ): array {
		$places = array();

		foreach ( $terms as $term ) {
			foreach ( self::places( $term ) as $place ) {
				$places[ $place ][] = $term;
			}
		}

		return $places;
	}

	/**
	 * @return non-empty-list<int>
	 */
	private static function places_within( string $term, int $edits ): array {
		return array_values( array_unique( array_map( fn ( string $left ) => crc32( $left ) % self::PLACES, Deletions::of( $term, $edits ) ) ) );
	}
}
