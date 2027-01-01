<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use Closure;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

/**
 * All terms of an index, in pages. A page is known by a term that no one on it comes before, and ends where the next one begins.
 * The database finds the page, and the page finds the term.
 */
final class TermPages {

	/** @var array<string, TermPage> The pages that were read, by their first term. */
	private array $pages = array();

	/** @var array<int|string, string|null> The page that each term is on, or would be, as far as somebody has asked. */
	private array $page_of = array();

	/** @var array<int|string, list<string>> The pages with the terms that begin so, as far as somebody has asked. */
	private array $pages_of = array();

	public function __construct(
		private readonly Database $db,
		private readonly string $table,
	) {}

	/**
	 * Reads what some terms and beginnings need, all at once.
	 *
	 * @param list<string> $terms
	 * @param list<string> $beginnings
	 */
	public function read( array $terms, array $beginnings = array() ): void {
		$asked = array();

		foreach ( $beginnings as $beginning ) {
			if ( ! isset( $this->pages_of[ $beginning ] ) ) {
				$terms[] = $beginning;
				$asked[] = $beginning;
			}
		}

		$missing = array();

		foreach ( array_unique( $terms ) as $term ) {
			if ( ! array_key_exists( $term, $this->page_of ) && ! $this->is_on_a_page( $term ) ) {
				$missing[] = $term;
			}
		}

		$statements = array();

		foreach ( $missing as $term ) {
			[ $mark, $value ] = self::literal( $term );
			$statements[]     = array( "SELECT first, terms FROM %i WHERE first = (SELECT MAX( first ) FROM %i WHERE first <= $mark)", $this->table, $this->table, $value );
		}

		foreach ( $asked as $beginning ) {
			[ $mark, $value ] = self::literal( $beginning );
			$after            = self::after_prefix( $beginning );

			if ( $after === null ) {
				$statements[] = array( "SELECT first, terms FROM %i WHERE first > $mark", $this->table, $value );
			} else {
				[ $after_mark, $after_value ] = self::literal( $after );
				$statements[]                 = array( "SELECT first, terms FROM %i WHERE first > $mark AND first < $after_mark", $this->table, $value, $after_value );
			}
		}

		foreach ( Database::portions( $statements, strlen( ' UNION ALL ' ) ) as $portion ) {
			$rows = $this->db->rows( implode( ' UNION ALL ', array_column( $portion, 0 ) ), array_merge( ...array_map( fn ( array $statement ) => array_slice( $statement, 1 ), $portion ) ) );

			foreach ( $rows as $row ) {
				$this->pages[ (string) $row['first'] ] ??= TermPage::unpack( (string) $row['terms'] );
			}
		}

		$firsts = array_map( strval( ... ), array_keys( $this->pages ) );
		sort( $firsts, SORT_STRING );

		foreach ( $missing as $term ) {
			$this->page_of[ $term ] = self::last_before( $firsts, $term );
		}

		foreach ( $asked as $beginning ) {
			$this->pages_of[ $beginning ] = array_values(
				array_filter( $firsts, fn ( string $first ) => $first === $this->page_of[ $beginning ] || ( $first !== $beginning && str_starts_with( $first, $beginning ) ) )
			);
		}
	}

	/**
	 * @param list<string> $terms
	 *
	 * @return array<int|string, StoredTerm> Those that are there, by term.
	 */
	public function find( array $terms ): array {
		$this->read( $terms );
		$found = array();

		foreach ( $terms as $term ) {
			$page     = $this->page_of[ $term ] === null ? null : $this->pages[ $this->page_of[ $term ] ];
			$position = $page?->position( $term );

			if ( $position !== null ) {
				$found[ $term ] = $page->at( $position );
			}
		}

		return $found;
	}

	/**
	 * @return array<int|string, int> All terms that begin so, in the order of the alphabet, with the number of posts that each is in.
	 */
	public function beginning_with( string $beginning ): array {
		$this->read( array(), array( $beginning ) );
		$found = array();

		foreach ( $this->pages_of[ $beginning ] as $first ) {
			$page = $this->pages[ $first ];

			foreach ( $page->terms as $i => $term ) {
				// A stem of other terms can be there although no post has it.
				if ( $page->posts[ $i ] > 0 && str_starts_with( $term, $beginning ) ) {
					$found[ $term ] = $page->posts[ $i ];
				}
			}
		}

		return $found;
	}

	/**
	 * Writes terms that come before or after all others that are there.
	 *
	 * @param iterable<int|string, StoredTerm> $terms In the order of the alphabet.
	 */
	public function add( iterable $terms ): void {
		$rows = function () use ( $terms ) {
			foreach ( TermPage::pages( $terms ) as $first => $page ) {
				yield array( $first, $page );
			}
		};

		$this->save( $rows() );
	}

	/**
	 * @param list<string>                            $terms
	 * @param Closure(string, StoredTerm): StoredTerm $change Gets each term and what is there of it, and gives what should be there.
	 *     When that is the same object, nothing is written.
	 */
	public function change( array $terms, Closure $change ): void {
		sort( $terms, SORT_STRING );

		foreach ( $this->by_page( $terms ) as $of_pages ) {
			$rows = array();

			foreach ( Database::portions( self::sized_literals( array_map( strval( ... ), array_keys( $of_pages ) ) ), 8 ) as $portion ) {
				[ $marks, $values ] = self::in_literals( $portion );

				foreach ( $this->db->rows( "SELECT first, terms FROM %i WHERE first IN ($marks)", array( $this->table, ...$values ) ) as $row ) {
					$rows[ (string) $row['first'] ] = (string) $row['terms'];
				}
			}

			$new  = array();
			$gone = array();

			foreach ( $of_pages as $first => $some ) {
				$all        = isset( $rows[ $first ] ) ? TermPage::unpack( (string) $rows[ $first ] )->all() : array();
				$is_new     = false;
				$is_changed = false;

				foreach ( $some as $term ) {
					$before = $all[ $term ] ?? new StoredTerm();
					$after  = $change( $term, $before );

					if ( $after === $before ) {
						continue;
					}

					$is_changed = true;

					if ( $after->posts > 0 || $after->forms ) {
						$is_new       = $is_new || ! isset( $all[ $term ] );
						$all[ $term ] = $after;
					} else {
						unset( $all[ $term ] );
					}
				}

				if ( ! $is_changed ) {
					continue;
				}

				if ( $is_new ) {
					ksort( $all, SORT_STRING );
				}

				if ( ! $all ) {
					$gone[] = (string) $first;
				}

				$is_first = true;

				foreach ( TermPage::again( $all ) as $term => $page ) {
					$new[]    = array( $is_first ? (string) $first : $term, $page );
					$is_first = false;
				}
			}

			$this->save( $new );

			foreach ( Database::portions( self::sized_literals( $gone ), 8 ) as $portion ) {
				[ $marks, $values ] = self::in_literals( $portion );
				$this->db->run( "DELETE FROM %i WHERE first IN ($marks)", array( $this->table, ...$values ) );
			}
		}
	}

	/**
	 * Finds the page that each term belongs on.
	 *
	 * @param list<string> $terms In the order of the alphabet.
	 *
	 * @return iterable<array<int|string, list<string>>> The terms of some pages, by the first term of the page.
	 */
	private function by_page( array $terms ): iterable {
		$some = array();

		foreach ( Database::portions( self::sized_literals( $terms ), strlen( " UNION ALL SELECT 1000 AS number, MAX( first ) AS first FROM `$this->table` WHERE first <= UNHEX()" ) ) as $portion ) {
			$branches = array();
			$args     = array();

			foreach ( $portion as $number => [ $term, $mark, $value ] ) {
				$branches[] = "SELECT %d AS number, MAX( first ) AS first FROM %i WHERE first <= $mark";
				array_push( $args, $number, $this->table, $value );
			}

			$rows = $this->db->rows( implode( ' UNION ALL ', $branches ), $args );

			$firsts = array_column( $rows, 'first', 'number' );
			ksort( $firsts, SORT_NUMERIC );

			foreach ( $firsts as $number => $first ) {
				$first = (string) $first;

				// The last page goes on with the next portion, and must not be changed twice at once.
				if ( count( $some ) >= 100 && ! isset( $some[ $first ] ) ) {
					yield $some;
					$some = array();
				}

				$some[ $first ][] = $portion[ $number ][0];
			}
		}

		if ( $some ) {
			yield $some;
		}
	}

	/**
	 * Whether a page that was read surely has the term if there is one. Only where a page ends isn't known.
	 */
	private function is_on_a_page( string $term ): bool {
		foreach ( $this->pages as $first => $page ) {
			if ( strcmp( (string) $first, $term ) <= 0 && $page->terms && strcmp( $page->terms[ count( $page->terms ) - 1 ], $term ) >= 0 ) {
				$this->page_of[ $term ] = (string) $first;

				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<string> $firsts In the order of the alphabet.
	 */
	private static function last_before( array $firsts, string $term ): ?string {
		$low  = 0;
		$high = count( $firsts );

		while ( $low < $high ) {
			$middle = ( $low + $high ) >> 1;

			if ( strcmp( $firsts[ $middle ], $term ) <= 0 ) {
				$low = $middle + 1;
			} else {
				$high = $middle;
			}
		}

		return $low > 0 ? $firsts[ $low - 1 ] : null;
	}

	/**
	 * @param iterable<array{string, string}> $rows
	 */
	private function save( iterable $rows ): void {
		$this->db->insert( 'INSERT INTO %i (first, terms)', array( $this->table ), '(%b,%b)', $rows, 'ON DUPLICATE KEY UPDATE terms = VALUES( terms )' );
	}

	/**
	 * Encodes VARBINARY keys consistently via UNHEX() so MySQL utf8mb3/latin1 and SQLite BLOB storage compare byte-for-byte.
	 *
	 * @return array{string, string} Placeholder expression and prepared argument.
	 */
	private static function literal( string $bytes ): array {
		return array( 'UNHEX(%s)', bin2hex( $bytes ) );
	}

	/**
	 * @param list<string> $values
	 *
	 * @return list<array{string, string, string}> Raw term, SQL placeholder, and prepared argument (for accurate byte portioning).
	 */
	private static function sized_literals( array $values ): array {
		return array_map(
			static function ( string $bytes ): array {
				[ $mark, $value ] = self::literal( $bytes );

				return array( $bytes, $mark, $value );
			},
			$values
		);
	}

	/**
	 * @param non-empty-list<array{string, string, string}> $portion
	 *
	 * @return array{string, list<string>} Comma-separated placeholders and arguments.
	 */
	private static function in_literals( array $portion ): array {
		return array( implode( ',', array_column( $portion, 1 ) ), array_column( $portion, 2 ) );
	}

	/**
	 * Exclusive upper-bound byte string immediately after all strings beginning with $prefix, or null if unbounded.
	 */
	private static function after_prefix( string $prefix ): ?string {
		for ( $i = strlen( $prefix ) - 1; $i >= 0; $i-- ) {
			$byte = ord( $prefix[ $i ] );

			if ( $byte < 255 ) {
				return substr( $prefix, 0, $i ) . chr( $byte + 1 );
			}
		}

		return null;
	}
}
