<?php

namespace IkesFastSiteSearch\Shared\Infrastructure;

use Closure;
use LogicException;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use stdClass;
use Throwable;
use wpdb;

/**
 * WordPress's database connection, where every failure is an exception.
 *
 * WordPress itself gives an empty result both for "nothing found" and for "the query failed". An index that can't tell
 * those apart deletes posts because a connection was lost.
 */
final class Database {

	/**
	 * So many bytes a SELECT may have everywhere. WP Engine throws away those with more than 16,384, and WordPress or another
	 * plugin may add something.
	 */
	private const int SHORT = 14_000;

	/** So many of them may be a list of values, because the rest of the statement needs room too. */
	private const int LONGEST_LIST = 12_000;

	/** What the server says when it has ended a connection, as some do after 20 seconds without a statement. */
	private const array IS_GONE = array( 2006, 2013 );

	/** After so many seconds without a statement the connection may be gone. */
	private const int IDLE = 5;

	/** When the native driver was last used. */
	private static float $last_used = 0.0;

	/** The connection that the transaction started on; null outside a transaction. */
	private ?int $transaction = null;

	/** The server's max_allowed_packet, once asked. */
	private ?int $max_packet = null;

	/** Whether longer SELECTs get to the database, once tried. */
	private ?bool $takes_long_ones = null;

	/** Whether the underlying server supports JSON_TABLE() (MySQL 8.0.4+ or MariaDB 10.6+). */
	private ?bool $json_table = null;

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
		if ( $this->can_use_native_driver() ) {
			return $this->native_read( $sql, $args, MYSQLI_ASSOC );
		}

		return $this->select( $sql, $args, ARRAY_A );
	}

	/**
	 * @param list<int|float|string> $args
	 *
	 * @return list<string|null>
	 */
	public function column( string $sql, array $args = array() ): array {
		if ( $this->can_use_native_driver() ) {
			$rows = $this->native_read( $sql, $args, MYSQLI_NUM );
			$out  = array();

			foreach ( $rows as $row ) {
				$value = $row[0] ?? null;
				$out[] = $value === null ? null : (string) $value;
			}

			return $out;
		}

		// WordPress's get_col() and get_var() give null for an empty text as well.
		return array_column( $this->select( $sql, $args, ARRAY_N ), 0 );
	}

	/**
	 * Whether the connected database server supports SQL JSON_TABLE() (MySQL 8.0.4+ or MariaDB 10.6+).
	 */
	public function supports_json_table(): bool {
		if ( $this->json_table !== null ) {
			return $this->json_table;
		}

		if ( ! ( ( $this->wpdb->dbh ?? null ) instanceof mysqli ) ) {
			$this->json_table = false;

			return false;
		}

		$info = (string) $this->wpdb->dbh->server_info;

		if ( stripos( $info, 'mariadb' ) !== false ) {
			$this->json_table = preg_match( '/(\d+\.\d+\.\d+)-MariaDB/i', $info, $match ) === 1
				&& version_compare( $match[1], '10.6.0', '>=' );

			return $this->json_table;
		}

		$this->json_table = preg_match( '/^(\d+\.\d+\.\d+)/', $info, $match ) === 1
			&& version_compare( $match[1], '8.0.4', '>=' );

		return $this->json_table;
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
			throw new LogicException( "Ike's Fast Site Search: a transaction is already open" );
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
			throw new DatabaseError( "Ike's Fast Site Search: the database connection was lost at the end of a transaction" );
		}
	}

	/**
	 * Whether a SELECT is short enough. The usual limits of servers are 4 MB and more, but some hosts throw away what is much
	 * shorter.
	 */
	public function accepts( string $sql ): bool {
		if ( strlen( $sql ) <= self::SHORT ) {
			return true;
		}

		if ( ! $this->takes_long_ones() ) {
			return false;
		}

		if ( strlen( $sql ) < 500_000 ) {
			return true;
		}

		$this->max_packet ??= (int) $this->value( 'SELECT @@max_allowed_packet' );

		return strlen( $sql ) < 0.9 * $this->max_packet;
	}

	/**
	 * Cuts a list of values, so that a SELECT with one part of it is short enough everywhere.
	 *
	 * @template T of int|string|list<int|string>
	 *
	 * @param array<T> $values
	 * @param int      $around How many bytes the statement needs for each of them beside the value itself and two quotes.
	 *
	 * @return list<non-empty-list<T>>
	 */
	public static function portions( array $values, int $around = 0 ): array {
		$portions = array();
		$portion  = array();
		$size     = 0;

		foreach ( $values as $value ) {
			// A quote or a backslash gets another one in front of it.
			$bytes = $around + 3 + strlen( is_int( $value ) ? (string) $value : addslashes( is_array( $value ) ? implode( ',', $value ) : $value ) );

			if ( $portion && ( $size + $bytes > self::LONGEST_LIST || count( $portion ) >= 1000 ) ) {
				$portions[] = $portion;
				$portion    = array();
				$size       = 0;
			}

			$portion[] = $value;
			$size     += $bytes;
		}

		if ( $portion ) {
			$portions[] = $portion;
		}

		return $portions;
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

		if ( $cols > 0 && $this->can_use_native_driver() ) {
			$this->insert_native( $into, $args, $row, $matches[0], (bool) $binary_cols, $rows, $after );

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
	 * Streams bulk inserts directly over mysqli: small single-flush batches use 1-RTT COM_QUERY with native escaping and
	 * _binary'...' literals (avoiding 3-RTT prepare/execute/close), while large or repeated batches use mysqli's binary
	 * prepared-statement protocol with power-of-two batch quantization for statement reuse.
	 *
	 * @param list<int|float|string>           $args
	 * @param non-empty-list<string>           $placeholders Parsed placeholder tokens (%d, %f, %s, %b).
	 * @param iterable<list<int|float|string>> $rows
	 */
	private function insert_native( string $into, array $args, string $row, array $placeholders, bool $has_binary, iterable $rows, string $after ): void {
		// What is read is asked for again, but a statement that writes may have been done.
		if ( $this->transaction === null && hrtime( true ) / 1e9 - self::$last_used > self::IDLE ) {
			$this->value( 'SELECT 1' );
		}

		/** @var mysqli $mysqli */
		$mysqli          = $this->wpdb->dbh;
		$cols            = count( $placeholders );
		$prefix          = $this->wpdb->remove_placeholder_escape( $this->prepared( $into, $args ) );
		$q_row           = (string) preg_replace( '/%[dfsb]/', '?', $row );
		$tail            = $after === '' ? '' : " $after";
		$simple_row      = preg_match( '/^\((?:%[dfsb],)*%[dfsb]\)$/', str_replace( ' ', '', $row ) ) === 1;
		$safe_binary_cmd = ! $has_binary || in_array( strtolower( (string) $mysqli->character_set_name() ), array( 'utf8mb4', 'utf8', 'utf8mb3', 'latin1', 'ascii' ), true );
		$can_one_rtt     = $simple_row && $safe_binary_cmd;
		$limit           = 400_000;
		$sized           = false;
		$values          = array();
		$row_sizes       = array();
		$count           = 0;
		$size            = 0;
		$stmts           = array();

		$run_one_rtt = function ( int $batch_rows, array $batch_values ) use ( $mysqli, $prefix, $placeholders, $cols, $tail ): void {
			$tuples = array();
			$offset = 0;

			for ( $r = 0; $r < $batch_rows; $r++ ) {
				$parts = array();

				for ( $c = 0; $c < $cols; $c++ ) {
					$val = $batch_values[ $offset++ ];

					$parts[] = match ( $placeholders[ $c ] ) {
						'%d'    => (string) (int) $val,
						'%f'    => (string) (float) $val,
						'%b'    => "_binary'" . $mysqli->real_escape_string( (string) $val ) . "'",
						default => "'" . $mysqli->real_escape_string( (string) $val ) . "'",
					};
				}

				$tuples[] = '(' . implode( ',', $parts ) . ')';
			}

			$sql = "$prefix VALUES " . implode( ',', $tuples ) . $tail;

			try {
				$ok = $mysqli->query( $sql );
			} catch ( mysqli_sql_exception $error ) {
				$this->fail_native( $error->getMessage() );
			}

			if ( ! $ok ) {
				$this->fail_native( $mysqli->error );
			}

			if ( $this->transaction !== null && $this->transaction !== $this->connection() ) {
				throw new LostTransaction( "Ike's Fast Site Search: the database connection was lost during a transaction" );
			}
		};

		$run_batch = function ( int $batch_rows, array $batch_values, int $batch_bytes ) use ( &$stmts, $mysqli, $prefix, $q_row, $tail, $can_one_rtt, $run_one_rtt ): void {
			if ( $can_one_rtt && ! isset( $stmts[ $batch_rows ] ) && $batch_rows <= 64 && $batch_bytes <= 262_144 ) {
				$run_one_rtt( $batch_rows, $batch_values );

				return;
			}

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
				throw new LostTransaction( "Ike's Fast Site Search: the database connection was lost during a transaction" );
			}
		};

		$flush = function ( bool $quantize ) use ( &$values, &$row_sizes, &$count, &$size, $cols, $run_batch ): void {
			if ( ! $count ) {
				return;
			}

			if ( ! $quantize || $count === 1000 ) {
				$run_batch( $count, $values, $size );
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
				$run_batch( $count, $values, $size );
				$values    = array();
				$row_sizes = array();
				$count     = 0;
				$size      = 0;

				return;
			}

			$take_values = array_slice( $values, 0, $take * $cols );
			$take_bytes  = array_sum( array_slice( $row_sizes, 0, $take ) );
			$run_batch( $take, $take_values, $take_bytes );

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
			self::$last_used = hrtime( true ) / 1e9;

			foreach ( $stmts as $stmt ) {
				$stmt->close();
			}
		}
	}

	/**
	 * Executes a SELECT directly over mysqli::query() + fetch_all() without wpdb's stdClass row construction and double
	 * array conversion, restoring WordPress placeholder escapes before executing.
	 *
	 * @param list<int|float|string> $args
	 *
	 * @return list<array<int|string, string|null>>
	 */
	private function native_read( string $sql, array $args, int $mode ): array {
		/** @var mysqli $mysqli */
		$mysqli = $this->wpdb->dbh;
		$query  = $this->wpdb->remove_placeholder_escape( $this->prepared( $sql, $args ) );

		try {
			$result = $mysqli->query( $query );
		} catch ( mysqli_sql_exception ) {
			$result = false;
		}

		if ( $result === false && $this->transaction === null && in_array( $mysqli->errno, self::IS_GONE, true ) && $this->wpdb->check_connection( false ) ) {
			// WordPress has made a new connection, as it does for its own statements.
			$mysqli = $this->wpdb->dbh;

			try {
				$result = $mysqli instanceof mysqli ? $mysqli->query( $query ) : false;
			} catch ( mysqli_sql_exception ) {
				$result = false;
			}
		}

		if ( $result === false ) {
			$this->fail_native( $mysqli instanceof mysqli ? $mysqli->error : '' );
		}

		self::$last_used = hrtime( true ) / 1e9;
		$rows            = array();

		if ( $result instanceof mysqli_result ) {
			$rows = $result->fetch_all( $mode );
			$result->free();
		}

		if ( $this->transaction !== null && $this->transaction !== $this->connection() ) {
			throw new LostTransaction( "Ike's Fast Site Search: the database connection was lost during a transaction" );
		}

		return $rows;
	}

	/**
	 * Reads through WordPress.
	 *
	 * @param list<int|float|string> $args
	 *
	 * @return list<array<int|string, string|null>>
	 */
	private function select( string $sql, array $args, string $output ): array {
		$rows = $this->ask(
			function () use ( $sql, $args, $output ) {
				$prepared = $this->prepared( $sql, $args );

				// When somebody throws a statement away, WordPress gives the rows of the one before. This row is from no table.
				$this->wpdb->last_result = array( new stdClass() );

				return $this->wpdb->get_results( $prepared, $output ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- By prepared().
			}
		) ?? array();

		// Of a statement that was thrown away, a remark that another plugin has added may be left. MariaDB finds nothing for that.
		if ( $rows === array( array() ) || ( ! $rows && preg_match( '~^(?:\s|/\*.*?\*/)+$~s', (string) $this->wpdb->last_query ) ) ) {
			throw new DatabaseError( "Ike's Fast Site Search: another plugin or the host has kept a statement from the database" );
		}

		return $rows;
	}

	private function fail_native( string $error ): never {
		if ( $this->transaction !== null && $this->transaction !== $this->connection() ) {
			throw new LostTransaction( "Ike's Fast Site Search: the database connection was lost during a transaction" );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output: it is logged, or escaped where it is shown.
		throw new DatabaseError( "Ike's Fast Site Search: " . ( $error !== '' ? $error : 'the database did not answer' ) );
	}

	private function can_use_native_driver(): bool {
		if ( get_class( $this->wpdb ) !== wpdb::class ) {
			return false;
		}

		if ( ! ( ( $this->wpdb->dbh ?? null ) instanceof mysqli ) ) {
			return false;
		}

		if ( defined( 'SAVEQUERIES' ) && SAVEQUERIES ) {
			return false;
		}

		if ( method_exists( $this->wpdb, 'send_reads_to_masters' ) ) {
			return false;
		}

		// Whoever listens to WordPress's statements shall see these too.
		return ! self::is_listened_to();
	}

	/**
	 * Whether another plugin or the host sees every statement before the database does, and may change it.
	 *
	 * WordPress itself always listens, once for every connection that a plugin has, but only to put back the percent signs that
	 * it has hidden, and here it hides none. Passive query observers (such as RuleWatcher) also never need to see index table
	 * bulk inserts.
	 */
	private static function is_listened_to(): bool {
		foreach ( $GLOBALS['wp_filter']['query']->callbacks ?? array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$listener = $callback['function'];

				if ( ! is_array( $listener ) ) {
					return true;
				}

				$is_wpdb_unescape = $listener[0] instanceof wpdb && $listener[1] === 'remove_placeholder_escape';
				$is_passive       = $listener[0] instanceof PassiveQueryFilter;

				if ( ! $is_wpdb_unescape && ! $is_passive ) {
					return true;
				}
			}
		}

		return false;
	}

	private function takes_long_ones(): bool {
		if ( ! self::is_listened_to() ) {
			return true;
		}

		if ( $this->takes_long_ones === null ) {
			try {
				$this->takes_long_ones = $this->value( 'SELECT 1 /*' . str_repeat( ' ', 17_000 ) . '*/' ) === '1';
			} catch ( DatabaseError ) {
				$this->takes_long_ones = false;
			}
		}

		return $this->takes_long_ones;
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
			throw new DatabaseError( "Ike's Fast Site Search: " . ( $this->wpdb->last_error !== '' ? $this->wpdb->last_error : 'the database did not answer' ) );
		}

		if ( $this->transaction !== null && $this->transaction !== $this->connection() ) {
			throw new LostTransaction( "Ike's Fast Site Search: the database connection was lost during a transaction" );
		}

		return $result;
	}

	private function connection(): int {
		// Another database class may have no such connection.
		$connection = $this->wpdb->dbh ?? null;

		return $connection instanceof mysqli ? $connection->thread_id : 0;
	}
}
