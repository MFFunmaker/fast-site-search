<?php

namespace FastSiteSearch\Core\Infrastructure;

use Closure;
use RuntimeException;
use Throwable;
use wpdb;

/**
 * WordPress's database connection, with errors as exceptions and lists of values written safely.
 *
 * Every value in a query passes through ids() or strings(). wpdb::prepare() is not used, because it parses the whole
 * query again for each call, which is slow for the thousands of rows that indexing writes at once.
 */
final readonly class Database {

	public function __construct(
		private wpdb $wpdb,
	) {}

	// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- See above.

	/**
	 * @return int How many rows changed.
	 */
	public function run( string $sql ): int {
		$result = $this->wpdb->query( $sql );

		if ( $result === false ) {
			throw new RuntimeException( esc_html( 'Fast Site Search: ' . $this->wpdb->last_error ) );
		}

		return (int) $result;
	}

	/**
	 * @return list<array<string, string|null>>
	 */
	public function rows( string $sql ): array {
		return $this->wpdb->get_results( $sql, ARRAY_A ) ?? array();
	}

	/**
	 * @return list<string|null>
	 */
	public function column( string $sql ): array {
		return $this->wpdb->get_col( $sql );
	}

	public function number( string $sql ): int {
		return (int) $this->wpdb->get_var( $sql );
	}

	// phpcs:enable

	/**
	 * Does all of the work or none of it.
	 *
	 * @param Closure(): void $work
	 */
	public function transaction( Closure $work ): void {
		$this->run( 'START TRANSACTION' );

		try {
			$work();
			$this->run( 'COMMIT' );
		} catch ( Throwable $error ) {
			$this->run( 'ROLLBACK' );
			throw $error;
		}
	}

	/**
	 * @param array<int|string> $ids
	 *
	 * @return string The list for IN ( … ); 0, which is no id, when it is empty.
	 */
	public static function ids( array $ids ): string {
		return $ids ? implode( ',', array_map( intval( ... ), $ids ) ) : '0';
	}

	/**
	 * @param array<int|string> $strings
	 *
	 * @return string The quoted list for IN ( … ); an empty string when there are none.
	 */
	public function strings( array $strings ): string {
		return $strings ? implode( ',', array_map( $this->string( ... ), $strings ) ) : "''";
	}

	public function string( int|string $value ): string {
		return "'" . esc_sql( (string) $value ) . "'";
	}
}
