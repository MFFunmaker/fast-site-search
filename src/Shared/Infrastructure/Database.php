<?php

namespace IkesFastSiteSearch\Shared\Infrastructure;

use Closure;
use LogicException;
use mysqli;
use mysqli_sql_exception;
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

	/** The server's max_allowed_packet, once asked. */
	private ?int $max_packet = null;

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
		if ( $this->transaction !== null ) {
			throw new LogicException( 'Fast Site Search: a transaction is already open' );
		}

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
		if ( strlen( $sql ) < 500_000 ) {
			return true;
		}

		$this->max_packet ??= (int) $this->value( 'SELECT @@max_allowed_packet' );

		return strlen( $sql ) < 0.9 * $this->max_packet;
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
	 * Uses native mysqli prepared statements directly when no query hooks or custom drop-in interceptors are active
	 * (avoiding wpdb::prepare regex parsing and bin2hex/UNHEX overhead on binary "%b" columns), falling back to wpdb::prepare
	 * with UNHEX(%s) otherwise.
	 *
	 * @param string                           $into  The statement up to VALUES.
	 * @param list<int|float|string>           $args  Its values, such as the table.
	 * @param string                           $row   The placeholders of one row: "(%d,%s)" or "(%d,%b)".
	 * @param iterable<list<int|float|string>> $rows
	 * @param string                           $after What follows the rows.
	 */
	public function insert( string $into, array $args, string $row, iterable $rows, string $after = '' ): void {
		preg_match_all( '/%[dfsb]/', $row, $matches );
		$cols        = count( $matches[0] );
		$binary_cols = array();

		foreach ( $matches[0] as $i => $placeholder ) {
			if ( $placeholder === '%b' ) {
				$binary_cols[] = $i;
			}
		}

		if ( $cols > 0 && $this->can_use_native_insert() ) {
			$this->insert_native( $into, $args, $row, $cols, (bool) $binary_cols, $rows, $after );

			return;
		}

		$sql_row = $binary_cols ? str_replace( '%b', 'UNHEX(%s)', $row ) : $row;
		$limit   = 400_000;
		$sized   = false;
		$values  = array();
		$count   = 0;
		$size    = 0;
		$write   = function () use ( &$values, &$count, &$size, $into, $args, $sql_row, $after ): void {
			if ( $count ) {
				$this->run( "$into VALUES " . implode( ',', array_fill( 0, $count, $sql_row ) ) . " $after", array( ...$args, ...$values ) );
			}

			$values = array();
			$count  = 0;
			$size   = 0;
		};

		foreach ( $rows as $values_of_row ) {
			if ( $binary_cols ) {
				foreach ( $binary_cols as $col ) {
					$values_of_row[ $col ] = bin2hex( (string) $values_of_row[ $col ] );
				}
			}

			$row_size = 0;

			foreach ( $values_of_row as $value ) {
				$row_size += strlen( (string) $value );
			}

			if ( ! $sized && $size + $row_size >= 400_000 ) {
				$sized = true;
				$limit = $this->insert_byte_limit( false );
			}

			if ( $count > 0 && ( $count >= 1000 || $size + $row_size >= $limit ) ) {
				$write();
			}

			array_push( $values, ...$values_of_row );
			++$count;
			$size += $row_size;
		}

		$write();
	}

	/**
	 * Streams bulk inserts directly over mysqli's prepared-statement protocol (1x wire transfer for blobs, zero
	 * bin2hex/UNHEX/wpdb regexes), quantizing mid-stream flushes to power-of-two batch sizes so server-side prepared
	 * statements are reused even when row BLOB sizes vary widely.
	 *
	 * @param list<int|float|string>           $args
	 * @param iterable<list<int|float|string>> $rows
	 */
	private function insert_native( string $into, array $args, string $row, int $cols, bool $has_binary, iterable $rows, string $after ): void {
		/** @var mysqli $mysqli */
		$mysqli    = $this->wpdb->dbh;
		$prefix    = $this->prepared( $into, $args );
		$q_row     = (string) preg_replace( '/%[dfsb]/', '?', $row );
		$tail      = $after === '' ? '' : " $after";
		$limit     = 400_000;
		$sized     = false;
		$values    = array();
		$row_sizes = array();
		$count     = 0;
		$size      = 0;
		$stmts     = array();

		$run_batch = function ( int $batch_rows, array $batch_values ) use ( &$stmts, $mysqli, $prefix, $q_row, $tail ): void {
			$stmt = $stmts[ $batch_rows ] ?? null;

			try {
				if ( ! $stmt ) {
					$sql  = "$prefix VALUES " . implode( ',', array_fill( 0, $batch_rows, $q_row ) ) . $tail;
					$stmt = $mysqli->prepare( $sql );

					if ( ! $stmt ) {
						$this->fail_native( $mysqli->error );
					}

					if ( count( $stmts ) < 12 ) {
						$stmts[ $batch_rows ] = $stmt;
					}
				}

				$ok = $stmt->execute( $batch_values );
			} catch ( mysqli_sql_exception $error ) {
				if ( $stmt && ! isset( $stmts[ $batch_rows ] ) ) {
					$stmt->close();
				}

				$this->fail_native( $error->getMessage() );
			}

			if ( ! $ok ) {
				$error = $stmt->error !== '' ? $stmt->error : $mysqli->error;

				if ( ! isset( $stmts[ $batch_rows ] ) ) {
					$stmt->close();
				}

				$this->fail_native( $error );
			}

			if ( ! isset( $stmts[ $batch_rows ] ) ) {
				$stmt->close();
			}

			if ( $this->transaction !== null && $this->transaction !== $this->connection() ) {
				throw new LostTransaction( 'Fast Site Search: the database connection was lost during a transaction' );
			}
		};

		$flush = function ( bool $quantize ) use ( &$values, &$row_sizes, &$count, &$size, $cols, $run_batch ): void {
			if ( ! $count ) {
				return;
			}

			if ( ! $quantize || $count === 1000 ) {
				$run_batch( $count, $values );
				$values    = array();
				$row_sizes = array();
				$count     = 0;
				$size      = 0;

				return;
			}

			// Largest power of two <= $count so variable-length BLOB flushes reuse a small fixed set of statements.
			$take = 512;

			while ( $take > $count ) {
				$take >>= 1;
			}

			if ( $take === $count ) {
				$run_batch( $count, $values );
				$values    = array();
				$row_sizes = array();
				$count     = 0;
				$size      = 0;

				return;
			}

			$take_values = array_slice( $values, 0, $take * $cols );
			$run_batch( $take, $take_values );

			$values    = array_slice( $values, $take * $cols );
			$row_sizes = array_slice( $row_sizes, $take );
			$count    -= $take;
			$size      = array_sum( $row_sizes );
		};

		try {
			foreach ( $rows as $values_of_row ) {
				$row_size = 0;

				foreach ( $values_of_row as $value ) {
					$row_size += strlen( (string) $value );
				}

				if ( ! $sized && $size + $row_size >= 400_000 ) {
					$sized = true;
					$limit = $this->insert_byte_limit( $has_binary );
				}

				while ( $count > 0 && ( $count >= 1000 || $size + $row_size >= $limit ) ) {
					$flush( true );
				}

				array_push( $values, ...$values_of_row );
				$row_sizes[] = $row_size;
				++$count;
				$size += $row_size;
			}

			$flush( false );
		} finally {
			foreach ( $stmts as $stmt ) {
				$stmt->close();
			}
		}
	}

	private function fail_native( string $error ): never {
		if ( $this->transaction !== null && $this->transaction !== $this->connection() ) {
			throw new LostTransaction( 'Fast Site Search: the database connection was lost during a transaction' );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output: it is logged, or escaped where it is shown.
		throw new DatabaseError( 'Fast Site Search: ' . ( $error !== '' ? $error : 'the database did not answer' ) );
	}

	private function can_use_native_insert(): bool {
		if ( ! ( ( $this->wpdb->dbh ?? null ) instanceof mysqli ) ) {
			return false;
		}

		if ( defined( 'SAVEQUERIES' ) && SAVEQUERIES ) {
			return false;
		}

		if ( method_exists( $this->wpdb, 'send_reads_to_masters' ) ) {
			return false;
		}

		// Whoever listens to WordPress's statements shall see these too. WordPress itself always listens, once for every connection
		// that a plugin has, but only to put back the percent signs that it has hidden, and here it hides none.
		foreach ( $GLOBALS['wp_filter']['query']->callbacks ?? array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$listener = $callback['function'];

				if ( ! is_array( $listener ) || ! $listener[0] instanceof wpdb || $listener[1] !== 'remove_placeholder_escape' ) {
					return false;
				}
			}
		}

		return true;
	}

	private function insert_byte_limit( bool $is_binary ): int {
		$this->max_packet ??= (int) $this->value( 'SELECT @@max_allowed_packet' );
		$cap                = $is_binary ? 2_000_000 : 1_000_000;

		return max( 400_000, min( $cap, (int) ( $this->max_packet * ( $is_binary ? 0.25 : 0.15 ) ) ) );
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
