<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Language\Domain\Typos;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use RuntimeException;

/**
 * All words that a misspelled one may have been meant to be, by how many letters they have and then by the alphabet, a few
 * hundred in a row.
 *
 * A search reads all words that are about as long as the misspelled one, and one regular expression finds those that are spelled
 * like it. Even for 250,000 words that takes one to three milliseconds. A table in which similar words are filed in the same place
 * is no faster then, and was 12 times as large.
 */
final class WordLists {

	/** Bytes of words in a row, so that two rows fill a page of the database. */
	private const int FULL = 7_400;

	/** The row of this length has no words of that length, but the common ones. See CommonWords. */
	private const int COMMON = 0;

	/** @var array<int, list<string>> The rows that were read, by length. */
	private array $rows = array();

	public function __construct(
		private readonly Database $db,
		private readonly string $table,
	) {}

	/**
	 * @return int How many letters it has, or 0 for a word that is never meant by a misspelled one.
	 */
	public static function length( string $word ): int {
		return Typos::indexed_for( $word ) > 0 ? mb_strlen( $word ) : 0;
	}

	public function common(): ?CommonWords {
		$packed = $this->db->value( 'SELECT words FROM %i WHERE length = %d', array( $this->table, self::COMMON ) );

		return $packed === null ? null : CommonWords::from( $packed );
	}

	public function save_common( CommonWords $words ): void {
		$this->save( array( array( self::COMMON, '', $words->packed() ) ) );
	}

	/**
	 * Writes the words of one length, when none are there yet.
	 *
	 * @param list<string> $words In the order of the alphabet.
	 */
	public function add( int $length, array $words ): void {
		$this->save( self::cut( $length, '', $words ) );
	}

	/**
	 * @param list<string> $added   Words that are not there yet.
	 * @param list<string> $removed Words that are there.
	 */
	public function change( array $added, array $removed ): void {
		$changes = array();

		foreach ( array( array( $added, true ), array( $removed, false ) ) as [ $words, $is_there ] ) {
			foreach ( $words as $word ) {
				$length = self::length( $word );

				if ( $length > 0 ) {
					$changes[ $length ][ $word ] = $is_there;
				}
			}
		}

		if ( ! $changes ) {
			return;
		}

		$of_row = $this->by_row( $changes );
		$new    = array();
		$empty  = array();

		foreach ( Database::portions( $this->keys( $of_row ), 8 ) as $keys ) {
			$before = array();

			foreach ( $this->db->rows( "SELECT length, first, words FROM %i WHERE {$this->is_one_of( $keys )}", array( $this->table, ...array_merge( ...$keys ) ) ) as $row ) {
				$before[ (int) $row['length'] ][ (string) $row['first'] ] = (string) $row['words'];
			}

			foreach ( $keys as [ $length, $first ] ) {
				$words = array_fill_keys( explode( "\n", $before[ $length ][ $first ] ?? '' ), true );
				unset( $words[''] );

				foreach ( $of_row[ $length ][ $first ] as $word => $is_there ) {
					if ( $is_there ) {
						$words[ $word ] = true;
					} else {
						unset( $words[ $word ] );
					}
				}

				if ( $words ) {
					ksort( $words, SORT_STRING );
					array_push( $new, ...self::cut( $length, $first, array_keys( $words ) ) );
				} else {
					$empty[] = array( $length, $first );
				}
			}
		}

		$this->save( $new );

		foreach ( Database::portions( $empty, 8 ) as $keys ) {
			$this->db->run( "DELETE FROM %i WHERE {$this->is_one_of( $keys )}", array( $this->table, ...array_merge( ...$keys ) ) );
		}

		$this->rows = array();
	}

	/**
	 * @return list<string> All words with so many spelling mistakes at most, and hardly any other.
	 */
	public function near( string $word, int $edits ): array {
		$length  = mb_strlen( $word );
		$letters = array_map( static fn ( string $letter ) => preg_quote( $letter, '/' ), mb_str_split( $word ) );
		$exactly = self::pattern( $letters, $edits );
		$found   = array();

		// With two mistakes that is a long pattern, so a short one goes first. It lets everything through where one half is right.
		$roughly = $edits > 1 ? self::pattern( $letters, $edits, is_rough: true ) : $exactly;

		foreach ( $this->rows( max( 1, $length - $edits ), $length + $edits ) as $words ) {
			array_push( $found, ...self::matches( $roughly, $words ) );
		}

		return $edits > 1 ? self::matches( $exactly, implode( "\n", $found ) ) : $found;
	}

	/**
	 * Matches every word with so many mistakes at most. They are either in one half of the word or in both, or the two letters in the
	 * middle are swapped and the others are somewhere else. (Two swapped letters are one mistake.) The same is true for each half.
	 *
	 * @param list<string> $letters  Quoted.
	 * @param bool         $is_rough Whether it may match more, as long as it is quick.
	 */
	private static function pattern( array $letters, int $edits, bool $is_rough = false ): string {
		$count = count( $letters );

		if ( $edits === 0 ) {
			return implode( '', $letters );
		}

		if ( $count < 2 ) {
			return '.{0,' . ( $count + $edits ) . '}';
		}

		$first  = array_slice( $letters, 0, intdiv( $count, 2 ) );
		$second = array_slice( $letters, intdiv( $count, 2 ) );
		$ways   = array();

		for ( $i = 0; $i <= $edits; $i++ ) {
			$ways[] = ( $is_rough && $i === $edits ? '.*' : self::pattern( $first, $i ) ) . ( $is_rough && $i === 0 ? '.*' : self::pattern( $second, $edits - $i ) );
		}

		$swapped = $second[0] . array_pop( $first );
		$second  = array_slice( $second, 1 );

		for ( $i = 0; $i < $edits; $i++ ) {
			$ways[] = self::pattern( $first, $i ) . $swapped . self::pattern( $second, $edits - 1 - $i );
		}

		return '(?:' . implode( '|', $ways ) . ')';
	}

	/**
	 * @return list<string> The lines that match.
	 */
	private static function matches( string $pattern, string $lines ): array {
		if ( preg_match_all( "/^$pattern$/mu", $lines, $matches ) === false ) {
			throw new RuntimeException( 'Looking for words that are spelled alike failed: ' . preg_last_error_msg() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output: it is logged, or escaped where it is shown.
		}

		return $matches[0];
	}

	/**
	 * @return list<string> All rows with words that have from so many to so many letters.
	 */
	private function rows( int $shortest, int $longest ): array {
		$missing = array_diff( range( $shortest, $longest ), array_keys( $this->rows ) );

		if ( $missing ) {
			$this->rows += array_fill_keys( $missing, array() );

			foreach ( $this->db->rows( 'SELECT length, words FROM %i WHERE length IN (' . Database::marks( $missing, '%d' ) . ')', array( $this->table, ...$missing ) ) as $row ) {
				$this->rows[ (int) $row['length'] ][] = (string) $row['words'];
			}
		}

		return array_merge( ...array_map( fn ( int $length ) => $this->rows[ $length ], range( $shortest, $longest ) ) );
	}

	/**
	 * Finds the row that each word belongs in.
	 *
	 * @param non-empty-array<int, array<string, bool>> $changes By length and word.
	 *
	 * @return array<int, array<string, array<string, bool>>> By length, first word of the row, and word.
	 */
	private function by_row( array $changes ): array {
		$firsts = array_fill_keys( array_keys( $changes ), array() );
		$found  = array();

		foreach ( $this->db->rows( 'SELECT length, first FROM %i WHERE length IN (' . Database::marks( $changes, '%d' ) . ') ORDER BY length, first', array( $this->table, ...array_keys( $changes ) ) ) as $row ) {
			$firsts[ (int) $row['length'] ][] = (string) $row['first'];
		}

		foreach ( $changes as $length => $words ) {
			ksort( $words, SORT_STRING );
			$row = 0;

			foreach ( $words as $word => $is_there ) {
				while ( isset( $firsts[ $length ][ $row + 1 ] ) && strcmp( $firsts[ $length ][ $row + 1 ], $word ) <= 0 ) {
					++$row;
				}

				$first = $firsts[ $length ][ $row ] ?? '';

				// The first rows may have lost all their words.
				$found[ $length ][ strcmp( $first, $word ) <= 0 ? $first : '' ][ $word ] = $is_there;
			}
		}

		return $found;
	}

	/**
	 * @param array<int, array<string, mixed>> $rows By length and first word.
	 *
	 * @return list<array{int, string}>
	 */
	private function keys( array $rows ): array {
		$keys = array();

		foreach ( $rows as $length => $of_length ) {
			foreach ( array_keys( $of_length ) as $first ) {
				$keys[] = array( $length, $first );
			}
		}

		return $keys;
	}

	/**
	 * @param list<array{int, string}> $keys
	 */
	private function is_one_of( array $keys ): string {
		return '(length, first) IN (' . implode( ',', array_fill( 0, count( $keys ), '(%d,%s)' ) ) . ')';
	}

	/**
	 * @param string       $first Of the row that they come from.
	 * @param list<string> $words In the order of the alphabet.
	 *
	 * @return list<array{int, string, string}> Rows that are about equally full.
	 */
	private static function cut( int $length, string $first, array $words ): array {
		$size   = strlen( implode( "\n", $words ) );
		$of_row = (int) ceil( count( $words ) / max( 1, ceil( $size / self::FULL ) ) );
		$rows   = array();

		foreach ( array_chunk( $words, max( 1, $of_row ) ) as $i => $some ) {
			$rows[] = array( $length, $i === 0 ? $first : $some[0], implode( "\n", $some ) );
		}

		return $rows;
	}

	/**
	 * @param list<array{int, string, string}> $rows
	 */
	private function save( array $rows ): void {
		$this->db->insert( 'INSERT INTO %i (length, first, words)', array( $this->table ), '(%d,%s,%b)', $rows, 'ON DUPLICATE KEY UPDATE words = VALUES( words )' );
	}
}
