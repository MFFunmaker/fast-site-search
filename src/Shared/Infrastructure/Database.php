<?php

namespace FastSiteSearch\Shared\Infrastructure;

use Closure;
use mysqli;
use Throwable;
use wpdb;

/**
 * WordPress's database connection, where every failure is an exception.
 *
 * WordPress itself gives an empty result both for "nothing found" and for "the query failed". An index that can't tell
 * those apart deletes posts because a connection was lost.
 */
final class Database {

	/** The connection that the transaction started on; null outside a transaction. */
	private ?int $transaction = null;

	public function __construct(
		private readonly wpdb $wpdb,
	) {}

	/**
	 * For work that writes. Where WordPress reads from copies of the database, those can be a moment behind, and whoever
	 * writes what follows from what it has read has to read the original.
	 */
	public static function for_writing( wpdb $wpdb ): self {
		// HyperDB and LudicrousDB, which WordPress can have in place of its own class.
		if ( method_exists( $wpdb, 'send_reads_to_masters' ) ) {
			$wpdb->send_reads_to_masters();
		}

		return new self( $wpdb );
	}

	/**
	 * @param string                 $sql  With the placeholders of wpdb::prepare().
	 * @param list<int|float|string> $args
	 *
	 * @return int How many rows changed.
	 */
	public function run( string $sql, array $args = array() ): int {
		return (int) $this->ask( fn () => $this->wpdb->query( $this->prepared( $sql, $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- By prepared().
	}

	/**
	 * @param list<int|float|string> $args
	 *
	 * @return list<array<string, string|null>>
	 */
	public function rows( string $sql, array $args = array() ): array {
		return $this->ask( fn () => $this->wpdb->get_results( $this->prepared( $sql, $args ), ARRAY_A ) ) ?? array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- By prepared().
	}

	/**
	 * @param list<int|float|string> $args
	 *
	 * @return list<string|null>
	 */
	public function column( string $sql, array $args = array() ): array {
		// WordPress's get_col() and get_var() give null for an empty text as well.
		return array_column( $this->ask( fn () => $this->wpdb->get_results( $this->prepared( $sql, $args ), ARRAY_N ) ) ?? array(), 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- By prepared().
	}

	/**
	 * @param list<int|float|string> $args
	 *
	 * @return string|null Null when there is no row, or NULL in it.
	 */
	public function value( string $sql, array $args = array() ): ?string {
		return $this->column( $sql, $args )[0] ?? null;
	}

	/**
	 * Does all of the work or none of it.
	 *
	 * @param Closure(): void $work
	 *
	 * @throws LostTransaction When a small part of the work may have been done.
	 */
	public function transaction( Closure $work ): void {
		$this->run( 'START TRANSACTION' );
		$connection        = $this->connection();
		$this->transaction = $connection;

		try {
			$work();
			$this->transaction = null;
			$this->run( 'COMMIT' );
		} catch ( Throwable $error ) {
			$this->transaction = null;

			try {
				$this->run( 'ROLLBACK' );
			} catch ( DatabaseError ) {
				// The connection is gone, and the transaction with it. The first error says more.
				throw $error;
			}

			throw $error;
		}

		if ( $connection !== $this->connection() ) {
			throw new DatabaseError( 'Fast Site Search: the database connection was lost at the end of a transaction' );
		}
	}

	/**
	 * Whether a statement is short enough for the server. The usual limits are 4 MB and more.
	 */
	public function accepts( string $sql ): bool {
		return strlen( $sql ) < 500_000 || strlen( $sql ) < 0.9 * (int) $this->value( 'SELECT @@max_allowed_packet' );
	}

	/**
	 * The placeholders for a list of values: "%d,%d,%d".
	 *
	 * @param array<mixed> $values
	 */
	public static function marks( array $values, string $mark ): string {
		return implode( ',', array_fill( 0, count( $values ), $mark ) );
	}

	/**
	 * Writes many rows, in statements small enough for any server.
	 *
	 * @param string                       $into   The statement up to VALUES.
	 * @param list<int|float|string>       $args   Its values, such as the table.
	 * @param string                       $row    The placeholders of one row: "(%d,%s)".
	 * @param iterable<list<int|float|string>> $rows
	 * @param string                       $after  What follows the rows.
	 */
	public function insert( string $into, array $args, string $row, iterable $rows, string $after = '' ): void {
		$values = array();
		$count  = 0;
		$size   = 0;
		$write  = function () use ( &$values, &$count, &$size, $into, $args, $row, $after ): void {
			if ( $count ) {
				$this->run( "$into VALUES " . implode( ',', array_fill( 0, $count, $row ) ) . " $after", array( ...$args, ...$values ) );
			}

			$values = array();
			$count  = 0;
			$size   = 0;
		};

		foreach ( $rows as $values_of_row ) {
			array_push( $values, ...$values_of_row );
			++$count;
			$size += array_sum( array_map( fn ( $value ) => strlen( (string) $value ), $values_of_row ) );

			if ( $count >= 1000 || $size >= 400_000 ) {
				$write();
			}
		}

		$write();
	}

	/**
	 * @param list<int|float|string> $args
	 */
	private function prepared( string $sql, array $args ): string {
		return $args ? $this->wpdb->prepare( $sql, $args ) : $sql; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- This is where it happens.
	}

	/**
	 * @template T
	 *
	 * @param Closure(): T $query
	 *
	 * @return T
	 */
	private function ask( Closure $query ): mixed {
		// It becomes an exception, so WordPress doesn't have to print it into the page as well.
		$were_suppressed = $this->wpdb->suppress_errors();

		try {
			$result = $query();
		} finally {
			$this->wpdb->suppress_errors( $were_suppressed );
		}

		if ( $this->wpdb->last_error !== '' || $result === false ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output: it is logged, or escaped where it is shown.
			throw new DatabaseError( 'Fast Site Search: ' . ( $this->wpdb->last_error !== '' ? $this->wpdb->last_error : 'the database did not answer' ) );
		}

		if ( $this->transaction !== null && $this->transaction !== $this->connection() ) {
			throw new LostTransaction( 'Fast Site Search: the database connection was lost during a transaction' );
		}

		return $result;
	}

	private function connection(): int {
		// Another database class may have no such connection.
		$connection = $this->wpdb->dbh ?? null;

		return $connection instanceof mysqli ? $connection->thread_id : 0;
	}
}
