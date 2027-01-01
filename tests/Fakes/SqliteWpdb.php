<?php

namespace Tests\Fakes;

use PDO;
use Throwable;

if ( ! class_exists( 'wpdb', false ) ) {
	require_once __DIR__ . '/wpdb.php';
}

/**
 * In-memory SQLite-backed wpdb double for verifying Infrastructure SQL, schemas, storage parity, and query counts.
 */
final class SqliteWpdb extends \wpdb {

	public PDO $pdo;

	/** @var list<string> Every raw SQL statement executed (after prepare). */
	public array $log = array();

	/** @var list<object>|null As in WordPress. */
	public $last_result = null;

	/** @var string|null As in WordPress. */
	public $last_query = null;

	public function __construct() {
		if ( class_exists( \Pdo\Sqlite::class ) ) {
			$pdo = new \Pdo\Sqlite( 'sqlite::memory:' );
			$pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
			$pdo->createFunction( 'UNHEX', fn ( ?string $hex ) => $hex === null ? null : hex2bin( $hex ), 1 );
			$pdo->createFunction( 'YEAR', fn ( ?string $dt ) => $dt === null ? null : (int) substr( $dt, 0, 4 ), 1 );
			$pdo->createFunction( 'MONTH', fn ( ?string $dt ) => $dt === null ? null : (int) substr( $dt, 5, 2 ), 1 );
			$pdo->createFunction( 'DAYOFMONTH', fn ( ?string $dt ) => $dt === null ? null : (int) substr( $dt, 8, 2 ), 1 );
			$pdo->createFunction( 'CRC32', fn ( ?string $s ) => $s === null ? null : ( crc32( $s ) & 0xFFFFFFFF ), 1 );
			$pdo->createFunction( 'LEFT', fn ( ?string $s, int $n ) => $s === null ? null : mb_substr( $s, 0, $n ), 2 );
			$pdo->createFunction(
				'SUBSTRING_INDEX',
				fn ( ?string $str, ?string $delim, int $count ) => $str === null || $delim === null ? null : implode( $delim, array_slice( explode( $delim, $str ), 0, $count ) ),
				3
			);
			$pdo->createAggregate(
				'BIT_OR',
				fn ( mixed $context, int $rownumber, mixed $val ) => ( (int) $context ) | ( (int) $val ),
				fn ( mixed $context ) => (string) (int) $context,
				1
			);
			$this->pdo = $pdo;
		} else {
			$this->pdo = new PDO( 'sqlite::memory:' );
			$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
			$this->pdo->sqliteCreateFunction( 'UNHEX', fn ( ?string $hex ) => $hex === null ? null : hex2bin( $hex ), 1 );
			$this->pdo->sqliteCreateFunction( 'YEAR', fn ( ?string $dt ) => $dt === null ? null : (int) substr( $dt, 0, 4 ), 1 );
			$this->pdo->sqliteCreateFunction( 'MONTH', fn ( ?string $dt ) => $dt === null ? null : (int) substr( $dt, 5, 2 ), 1 );
			$this->pdo->sqliteCreateFunction( 'DAYOFMONTH', fn ( ?string $dt ) => $dt === null ? null : (int) substr( $dt, 8, 2 ), 1 );
			$this->pdo->sqliteCreateFunction( 'CRC32', fn ( ?string $s ) => $s === null ? null : ( crc32( $s ) & 0xFFFFFFFF ), 1 );
			$this->pdo->sqliteCreateFunction( 'LEFT', fn ( ?string $s, int $n ) => $s === null ? null : mb_substr( $s, 0, $n ), 2 );
			$this->pdo->sqliteCreateFunction(
				'SUBSTRING_INDEX',
				fn ( ?string $str, ?string $delim, int $count ) => $str === null || $delim === null ? null : implode( $delim, array_slice( explode( $delim, $str ), 0, $count ) ),
				3
			);
			$this->pdo->sqliteCreateAggregate(
				'BIT_OR',
				fn ( mixed $context, int $rownumber, mixed $val ) => ( (int) $context ) | ( (int) $val ),
				fn ( mixed $context ) => (string) (int) $context,
				1
			);
		}
	}

	public function reset_log(): void {
		$this->log = array();
	}

	public function prepare( string $query, mixed ...$args ): string {
		if ( count( $args ) === 1 && is_array( $args[0] ) ) {
			$args = array_values( $args[0] );
		}

		$index = 0;

		return (string) preg_replace_callback(
			'/%([idfs])/',
			function ( array $match ) use ( $args, &$index ): string {
				$value = $args[ $index++ ];

				return match ( $match[1] ) {
					'i' => '`' . str_replace( '`', '``', (string) $value ) . '`',
					'd' => (string) (int) $value,
					'f' => (string) (float) $value,
					's' => "'" . str_replace( "'", "''", (string) $value ) . "'",
				};
			},
			$query
		);
	}

	public function query( string $query ): int|bool {
		$this->last_error = '';
		$this->log[]      = $query;

		try {
			$trimmed = trim( $query );

			if ( strcasecmp( $trimmed, 'START TRANSACTION' ) === 0 ) {
				$this->pdo->beginTransaction();

				return true;
			}

			if ( strcasecmp( $trimmed, 'COMMIT' ) === 0 ) {
				$this->pdo->commit();

				return true;
			}

			if ( strcasecmp( $trimmed, 'ROLLBACK' ) === 0 ) {
				if ( $this->pdo->inTransaction() ) {
					$this->pdo->rollBack();
				}

				return true;
			}

			if ( preg_match( '/^CREATE\s+TABLE\s+/i', $trimmed ) ) {
				foreach ( $this->translate_create_table( $trimmed ) as $stmt ) {
					$this->pdo->exec( $stmt );
				}

				return true;
			}

			if ( preg_match( '/^ALTER\s+TABLE\s+(`?\w+`?)\s+(.+)$/is', $trimmed, $match ) ) {
				foreach ( $this->translate_alter_table( $match[1], $match[2] ) as $stmt ) {
					$this->pdo->exec( $stmt );
				}

				return true;
			}

			$sql = $this->translate( $trimmed );

			return $this->pdo->exec( $sql );
		} catch ( Throwable $error ) {
			$this->last_error = $error->getMessage();

			return false;
		}
	}

	public function get_results( string $query, string $output = ARRAY_A ): ?array {
		$this->last_error = '';
		$this->log[]      = $query;

		try {
			$sql  = $this->translate( trim( $query ) );
			$stmt = $this->pdo->query( $sql );

			if ( ! $stmt ) {
				return array();
			}

			$mode = $output === ARRAY_N ? PDO::FETCH_NUM : PDO::FETCH_ASSOC;
			$rows = $stmt->fetchAll( $mode );

			return array_map(
				static fn ( array $row ) => array_map(
					static fn ( mixed $v ) => $v === null ? null : (string) $v,
					$row
				),
				$rows
			);
		} catch ( Throwable $error ) {
			$this->last_error = $error->getMessage();

			return null;
		}
	}

	/**
	 * @return list<string>
	 */
	private function translate_create_table( string $sql ): array {
		$sql = (string) preg_replace( '/\s+ENGINE\s*=\s*\w+.*$/is', '', $sql );

		if ( ! preg_match( '/^(CREATE\s+TABLE\s+(`?\w+`?)\s*\()(.+)(\))$/is', trim( $sql ), $match ) ) {
			return array( $sql );
		}

		$table   = trim( $match[2], '`' );
		$parts   = $this->split_top_level( $match[3] );
		$defs    = array();
		$indexes = array();

		foreach ( $parts as $part ) {
			$part = trim( $part );

			if ( preg_match( '/^(UNIQUE\s+)?(?:KEY|INDEX)\s+`?(\w+)`?\s*(\(.+\))$/i', $part, $idx ) ) {
				$unique    = trim( $idx[1] ) !== '' ? 'UNIQUE ' : '';
				$indexes[] = "CREATE {$unique}INDEX `idx_{$table}_{$idx[2]}` ON `$table` {$idx[3]}";
				continue;
			}

			$clean = (string) preg_replace( '/\bUNSIGNED\b/i', '', $part );
			$clean = (string) preg_replace( '/\bAUTO_INCREMENT\b/i', 'AUTOINCREMENT', $clean );
			$clean = (string) preg_replace( '/\b(?:BIGINT|MEDIUMINT|SMALLINT|TINYINT|INT)\b/i', 'INTEGER', $clean );
			// SQLite doesn't know this type and would compare "11" in it as a number.
			$clean = (string) preg_replace( '/\bVARBINARY\b/i', 'TEXT', $clean );

			if ( stripos( $clean, 'AUTOINCREMENT' ) !== false && stripos( $clean, 'PRIMARY KEY' ) === false ) {
				$clean = str_ireplace( 'AUTOINCREMENT', 'PRIMARY KEY AUTOINCREMENT', $clean );
			}

			$defs[] = $clean;
		}

		// If an AUTOINCREMENT column already declared PRIMARY KEY inline, drop duplicate PRIMARY KEY (col).
		$has_inline_pk = (bool) array_filter( $defs, fn ( string $d ) => stripos( $d, 'PRIMARY KEY AUTOINCREMENT' ) !== false );

		if ( $has_inline_pk ) {
			$defs = array_values( array_filter( $defs, fn ( string $d ) => ! preg_match( '/^PRIMARY\s+KEY\s*\(/i', $d ) ) );
		}

		return array( "CREATE TABLE `$table` (" . implode( ', ', $defs ) . ')', ...$indexes );
	}

	/**
	 * @return list<string>
	 */
	private function translate_alter_table( string $table_raw, string $clauses ): array {
		$table   = trim( $table_raw, '`' );
		$stmts   = array();

		foreach ( $this->split_top_level( $clauses ) as $clause ) {
			$clause = trim( $clause );

			if ( preg_match( '/^ADD\s+(UNIQUE\s+)?(?:KEY|INDEX)\s+`?(\w+)`?\s*(\(.+\))$/i', $clause, $idx ) ) {
				$unique  = trim( $idx[1] ) !== '' ? 'UNIQUE ' : '';
				$stmts[] = "CREATE {$unique}INDEX `idx_{$table}_{$idx[2]}` ON `$table` {$idx[3]}";
			}
		}

		return $stmts;
	}

	private function translate( string $sql ): string {
		if ( stripos( $sql, 'SELECT @@max_allowed_packet' ) === 0 ) {
			return 'SELECT 67108864';
		}

		if ( preg_match( '/^TRUNCATE\s+TABLE\s+(.+)$/i', $sql, $match ) ) {
			return 'DELETE FROM ' . $match[1];
		}

		if ( preg_match( "/^SHOW\s+TABLES\s+LIKE\s+'(.+)'$/i", $sql, $match ) ) {
			return "SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE '{$match[1]}' ESCAPE '\\'";
		}

		if ( preg_match( '/^SHOW\s+INDEX\s+FROM\s+`?(\w+)`?$/i', $sql, $match ) ) {
			$table  = $match[1];
			$prefix = 'idx_' . $table . '_';

			return "SELECT REPLACE(name, '$prefix', '') AS Key_name FROM sqlite_master WHERE type = 'index' AND tbl_name = '$table'";
		}

		$sql = (string) preg_replace( '/\b(?:FORCE|IGNORE|USE)\s+INDEX\s*\([^)]+\)/i', '', $sql );
		$sql = (string) preg_replace( '/\bDIV\b/i', '/', $sql );
		$sql = (string) preg_replace( '/\bMOD\b/i', '%', $sql );
		$sql = (string) preg_replace( '/\bINSERT\s+IGNORE\s+INTO\b/i', 'INSERT OR IGNORE INTO', $sql );
		$sql = (string) preg_replace( '/\bCAST\s*\(\s*([^)]+)\s+AS\s+BINARY\s*\)/i', 'CAST($1 AS BLOB)', $sql );

		// BIT_OR() is a function in PHP here. Before PHP 8.5, a number loses all but its last 32 bits on the way there and back, so
		// both ways it goes as text.
		$sql = (string) preg_replace( '/\bBIT_OR\s*(\((?:[^()]++|(?1))*+\))/i', 'BIT_OR( CAST( $1 AS TEXT ) )', $sql );

		// MySQL row-value IN ((a,b),(c,d)) -> SQLite IN (VALUES (a,b),(c,d)).
		$sql = (string) preg_replace( '/\)\s+IN\s*\(\s*\(/i', ') IN (VALUES (', $sql );

		// MySQL GROUP_CONCAT(DISTINCT expr SEPARATOR sep) -> SQLite GROUP_CONCAT(expr, sep).
		$sql = (string) preg_replace( '/\bGROUP_CONCAT\s*\(\s*DISTINCT\s+(.+?)\s+SEPARATOR\s+(\'[^\']*\')\s*\)/is', 'GROUP_CONCAT($1, $2)', $sql );

		// MySQL LIMIT offset, count -> SQLite LIMIT count OFFSET offset.
		$sql = (string) preg_replace( '/\bLIMIT\s+(\d+)\s*,\s*(\d+)/i', 'LIMIT $2 OFFSET $1', $sql );

		// Parenthesized SELECT ... LIMIT N, alone or inside UNION ALL (supporting nested parens in WHERE) -> SELECT * FROM (SELECT ... LIMIT N).
		if ( $sql[0] === '(' || stripos( $sql, 'UNION ALL' ) !== false ) {
			$sql = self::wrap_union_branches( $sql );
		}

		// MySQL ON DUPLICATE KEY UPDATE -> SQLite ON CONFLICT DO UPDATE SET.
		if ( preg_match( '/^(.+?)\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\s+(.+)$/is', $sql, $match ) ) {
			$updates = (string) preg_replace( '/VALUES\s*\(\s*`?(\w+)`?\s*\)/i', 'excluded.`$1`', $match[2] );
			$sql     = $match[1] . ' ON CONFLICT DO UPDATE SET ' . $updates;
		}

		return $sql;
	}

	private static function wrap_union_branches( string $sql ): string {
		$len = strlen( $sql );
		$out = '';
		$i   = 0;

		while ( $i < $len ) {
			if ( $sql[ $i ] === '(' && preg_match( '/^\(\s*SELECT\b/i', substr( $sql, $i ) ) ) {
				$depth = 0;
				$end   = $i;

				for ( ; $end < $len; $end++ ) {
					$c = $sql[ $end ];

					if ( $c === "'" ) {
						++$end;
						while ( $end < $len ) {
							if ( $sql[ $end ] === "'" && ( $sql[ $end + 1 ] ?? '' ) === "'" ) {
								$end += 2;
								continue;
							}
							if ( $sql[ $end ] === "'" ) {
								break;
							}
							++$end;
						}
						continue;
					}

					if ( $c === '(' ) {
						++$depth;
					} elseif ( $c === ')' ) {
						--$depth;
						if ( $depth === 0 ) {
							break;
						}
					}
				}

				$group = substr( $sql, $i, $end - $i + 1 );

				if ( preg_match( '/\bLIMIT\s+\d+\s*\)$/i', $group ) ) {
					$out .= 'SELECT * FROM ' . $group;
				} else {
					$out .= $group;
				}

				$i = $end + 1;
				continue;
			}

			$out .= $sql[ $i ];
			++$i;
		}

		return $out;
	}

	/**
	 * @return list<string>
	 */
	private function split_top_level( string $input ): array {
		$parts = array();
		$depth = 0;
		$start = 0;
		$len   = strlen( $input );

		for ( $i = 0; $i < $len; $i++ ) {
			$c = $input[ $i ];

			if ( $c === '(' ) {
				++$depth;
			} elseif ( $c === ')' ) {
				--$depth;
			} elseif ( $c === ',' && $depth === 0 ) {
				$parts[] = substr( $input, $start, $i - $start );
				$start   = $i + 1;
			}
		}

		$parts[] = substr( $input, $start );

		return $parts;
	}
}
