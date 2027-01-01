<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Domain\Deletions;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use RuntimeException;

/**
 * The terms, filed under what is left of them when letters are taken out, so that a misspelled word leads to those that
 * may have been meant. What is left becomes a number. Each entry packs a 26-bit term ID and 6-bit character length (1..64)
 * into four bytes so buckets stay compact and length filtering needs no mb_strlen() at search time.
 */
final readonly class NearbyWords {

	/** Eighteen hash bits (262,144 buckets): cuts sparse InnoDB row overhead while the 6-bit length filter bounds candidates. */
	public const int BITS   = 18;
	public const int PLACES = 1 << self::BITS;

	/** Highest term ID that fits in 26 bits (67,108,863 unique terms). */
	public const int MAX_TERM_ID = 0x3FFFFFF;

	public function __construct(
		private Database $db,
		private string $table,
	) {}

	/**
	 * Packs a term ID (1..67,108,863) and character length (1..64) into one 32-bit unsigned integer.
	 */
	public static function encode( int $term_id, string $term ): int {
		if ( $term_id < 1 || $term_id > self::MAX_TERM_ID ) {
			throw new RuntimeException( 'Too many unique terms to pack into the typo index.' );
		}

		$length = min( 64, max( 1, mb_strlen( $term ) ) );

		return ( $term_id << 6 ) | ( $length - 1 );
	}

	/**
	 * @return list<int> Where the term is filed.
	 */
	public static function places( string $term ): array {
		$edits = Deletions::edits_for( $term );

		return $edits ? self::places_within( $term, $edits ) : array();
	}

	/**
	 * @param array<string, int> $added   New terms by text => term ID.
	 * @param array<string, int> $removed Removed terms by text => term ID.
	 */
	public function change( array $added, array $removed ): void {
		$added_places   = self::by_place( $added );
		$removed_places = self::by_place( $removed );

		foreach ( array_chunk( $added_places + $removed_places, 1000, true ) as $chunk ) {
			$before = array_column( $this->rows( array_keys( $chunk ) ), 'entries', 'place' );
			$rows   = array();
			$empty  = array();

			foreach ( array_keys( $chunk ) as $place ) {
				$entries = isset( $before[ $place ] ) && $before[ $place ] !== ''
					? array_fill_keys( array_values( unpack( 'V*', $before[ $place ] ) ), true )
					: array();

				foreach ( $removed_places[ $place ] ?? array() as $packed ) {
					unset( $entries[ $packed ] );
				}

				foreach ( $added_places[ $place ] ?? array() as $packed ) {
					$entries[ $packed ] = true;
				}

				if ( $entries ) {
					$rows[ $place ] = pack( 'V*', ...array_keys( $entries ) );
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
	 * Writes fresh binary buckets during bulk index build.
	 *
	 * @param array<int, string> $places Packed uint32 entry blobs by place.
	 */
	public function add( array $places ): void {
		$this->db->insert( 'INSERT INTO %i (place, entries)', array( $this->table ), '(%d,%b)', array_map( null, array_keys( $places ), array_values( $places ) ) );
	}

	/**
	 * @param array<int, string> $places Packed uint32 entry blobs by place.
	 */
	public function save( array $places ): void {
		$this->db->insert(
			'INSERT INTO %i (place, entries)',
			array( $this->table ),
			'(%d,%b)',
			array_map( null, array_keys( $places ), array_values( $places ) ),
			'ON DUPLICATE KEY UPDATE entries = VALUES( entries )'
		);
	}

	/**
	 * @return list<int> IDs of all terms within so many edits, and some others.
	 */
	public function near_ids( string $term, int $edits ): array {
		$length  = mb_strlen( $term );
		$min_len = max( 1, $length - $edits );
		$max_len = min( 64, $length + $edits );
		$ids     = array();

		foreach ( $this->rows( self::places_within( $term, $edits ) ) as $row ) {
			if ( $row['entries'] === '' ) {
				continue;
			}

			foreach ( unpack( 'V*', $row['entries'] ) as $packed ) {
				$entry_len = ( $packed & 63 ) + 1;

				if ( $entry_len >= $min_len && $entry_len <= $max_len ) {
					$ids[ $packed >> 6 ] = true;
				}
			}
		}

		return array_keys( $ids );
	}

	/**
	 * @param non-empty-list<int> $places
	 *
	 * @return list<array<string, string>>
	 */
	private function rows( array $places ): array {
		return array_merge(
			...array_map(
				fn ( array $portion ) => $this->db->rows( 'SELECT place, entries FROM %i WHERE place IN (' . Database::marks( $portion, '%d' ) . ')', array( $this->table, ...$portion ) ),
				Database::portions( $places )
			)
		);
	}

	/**
	 * @param array<string, int> $terms By text => term ID.
	 *
	 * @return array<int, list<int>> Packed uint32 entries by place.
	 */
	private static function by_place( array $terms ): array {
		$places = array();

		foreach ( $terms as $term => $term_id ) {
			$word   = (string) $term;
			$bucket = self::places( $word );

			if ( ! $bucket ) {
				continue;
			}

			$packed = self::encode( $term_id, $word );

			foreach ( $bucket as $place ) {
				$places[ $place ][] = $packed;
			}
		}

		return $places;
	}

	/**
	 * @return non-empty-list<int>
	 */
	private static function places_within( string $term, int $edits ): array {
		return array_values( array_unique( array_map( fn ( string $left ) => crc32( $left ) & ( self::PLACES - 1 ), Deletions::of( $term, $edits ) ) ) );
	}
}
