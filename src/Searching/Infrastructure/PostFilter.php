<?php

namespace IkesFastSiteSearch\Searching\Infrastructure;

use IkesFastSiteSearch\Shared\Infrastructure\Cache;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

/**
 * Finds out which posts meet conditions in SQL.
 *
 * WordPress keeps the whole text of each post in its row, so a statement that goes through many posts has to read far
 * more than it needs. Whenever another table alone can tell, such as the one that says which posts are in a category,
 * only that one is asked.
 */
final class PostFilter {

	/** So many posts are quickly looked up one by one. For more, all posts that meet the conditions are asked for. */
	private const int FEW = 1000;

	/** Posts whose IDs follow each other are asked for as the bits of one number using power-of-two shifts and masks. */
	private const int SHIFT = PHP_INT_SIZE >= 8 ? 5 : 4;
	private const int BITS  = 1 << self::SHIFT;
	private const int MASK  = self::BITS - 1;

	/** A table that is joined by nothing but the post's ID, as WP_Query or WooCommerce writes it. */
	private const string JOIN = '~\b(LEFT|INNER)\s+JOIN\s+(\w+)(?:\s+(?:AS\s+)?(?!ON\b)(\w+))?\s+ON\s+(?|\(\s*(?|%1$s\s*=\s*(\w+)\.(\w+)|(\w+)\.(\w+)\s*=\s*%1$s)\s*\)|(?|%1$s\s*=\s*(\w+)\.(\w+)|(\w+)\.(\w+)\s*=\s*%1$s))~i';

	/** Posts that have one of some terms, and posts that have none of them, as WP_Tax_Query writes it. */
	private const string WITH_TERM    = '\w+\.term_taxonomy_id IN \([\d,\s]++\)';
	private const string WITHOUT_TERM = '%s NOT IN \(\s*SELECT object_id\s+FROM \w+\s+WHERE term_taxonomy_id IN \([\d,\s]++\)\s*\)';

	private const string TEXT = "'(?:[^'\\\\]++|\\\\.|'')*+'";

	/** Comparisons of columns with values. */
	private const string COMPARISON = '\w+\.\w+|' . self::TEXT . '|-?\d++(?:\.\d++)?|[,=<>!]|\b(?:NOT|IN|LIKE|REGEXP|BETWEEN|CAST|AS|SIGNED|UNSIGNED|CHAR|BINARY|DATE|DATETIME|TIME|DECIMAL)\b';

	/**
	 * So many lists of posts are kept in an object cache at most. A shop has one condition for all its searches, but visitors can
	 * ask for any year, author and category, and each list has one bit for every post of the site.
	 */
	private const int KEPT = 16;

	/** With a higher post ID than this a list is not kept. Memcached takes nothing above 1 MB. */
	private const int HIGHEST = 7_000_000;

	/** @var array<int, int>|null All posts that meet the conditions, as bits. */
	private ?array $all = null;

	/**
	 * @param Database    $db
	 * @param string      $id      The column that has the post's ID.
	 * @param string      $from    A table, and others that are joined.
	 * @param string      $where   Conditions, prepared.
	 * @param string|null $version What changes whenever other posts may meet the conditions, to keep them in the object cache;
	 *     null to look them up for every search.
	 */
	public function __construct(
		private readonly Database $db,
		private readonly string $id,
		private readonly string $from,
		private readonly string $where,
		private readonly ?string $version = null,
	) {}

	/**
	 * For posts that are known to exist.
	 *
	 * @param string                 $posts           The posts table.
	 * @param string                 $join            What a query joins to it.
	 * @param non-empty-list<string> $conditions      All have to be met.
	 * @param list<string>           $kind_conditions Post type/status predicates to keep when querying $posts so
	 *     composite indexes such as type_status_date can seek directly.
	 * @param string|null            $version         As for the constructor.
	 */
	public static function of( Database $db, string $posts, string $join, array $conditions, array $kind_conditions = array(), ?string $version = null ): self {
		$where   = '( ' . implode( ' ) AND ( ', $conditions ) . ' )';
		$without = self::without_posts( $db, $posts, $join, $where, $version );

		if ( $without !== null ) {
			return $without;
		}

		$all   = $kind_conditions ? array( ...$kind_conditions, ...$conditions ) : $conditions;
		$where = self::sargable_dates( '( ' . implode( ' ) AND ( ', $all ) . ' )', $posts );

		return new self( $db, "$posts.ID", "$posts $join", $where, $version );
	}

	/**
	 * Rewrites WordPress's non-sargable YEAR()/MONTH()/DAYOFMONTH() predicates on post_date into equivalent DATETIME range
	 * bounds so InnoDB can seek directly on type_status_date (post_type, post_status, post_date, ID).
	 */
	public static function sargable_dates( string $sql, string $posts ): string {
		if ( stripos( $sql, 'YEAR' ) === false ) {
			return $sql;
		}

		$col      = '(?:`?' . preg_quote( $posts, '~' ) . '`?\.)?`?post_date`?';
		$skip     = self::TEXT . '|"(?:[^"\\\\]++|\\\\.|"")*+"|/\*.*?\*/|--(?:[ \t\r]|$)[^\n]*|#[^\n]*';
		$skip_not = $skip . '|\bNOT\s+\(?\s*YEAR\s*\(';

		// YEAR + MONTH + DAYOFMONTH.
		$sql = (string) preg_replace_callback(
			'~' . $skip_not . '|\bYEAR\s*\(\s*(' . $col . ')\s*\)\s*=\s*(\d{4})\s+AND\s+MONTH\s*\(\s*\1\s*\)\s*=\s*(\d{1,2})\s+AND\s+DAYOFMONTH\s*\(\s*\1\s*\)\s*=\s*(\d{1,2})\b~is',
			static function ( array $found ): string {
				if ( ! isset( $found[2] ) || $found[2] === '' ) {
					return $found[0];
				}

				$year  = (int) $found[2];
				$month = (int) $found[3];
				$day   = (int) $found[4];

				if ( $year < 1000 || $year > 9998 || ! checkdate( $month, $day, $year ) ) {
					return $found[0];
				}

				$start = sprintf( '%04d-%02d-%02d 00:00:00', $year, $month, $day );
				$next  = gmdate( 'Y-m-d 00:00:00', (int) gmmktime( 0, 0, 0, $month, $day + 1, $year ) );

				return "( {$found[1]} >= '$start' AND {$found[1]} < '$next' )";
			},
			$sql
		);

		// YEAR + MONTH.
		$sql = (string) preg_replace_callback(
			'~' . $skip_not . '|\bYEAR\s*\(\s*(' . $col . ')\s*\)\s*=\s*(\d{4})\s+AND\s+MONTH\s*\(\s*\1\s*\)\s*=\s*(\d{1,2})\b~is',
			static function ( array $found ): string {
				if ( ! isset( $found[2] ) || $found[2] === '' ) {
					return $found[0];
				}

				$year  = (int) $found[2];
				$month = (int) $found[3];

				if ( $year < 1000 || $year > 9998 || $month < 1 || $month > 12 ) {
					return $found[0];
				}

				$next_year  = $month === 12 ? $year + 1 : $year;
				$next_month = $month === 12 ? 1 : $month + 1;
				$start      = sprintf( '%04d-%02d-01 00:00:00', $year, $month );
				$next       = sprintf( '%04d-%02d-01 00:00:00', $next_year, $next_month );

				return "( {$found[1]} >= '$start' AND {$found[1]} < '$next' )";
			},
			$sql
		);

		// Standalone YEAR.
		return (string) preg_replace_callback(
			'~' . $skip . '|\bYEAR\s*\(\s*(' . $col . ')\s*\)\s*=\s*(\d{4})\b~is',
			static function ( array $found ): string {
				if ( ! isset( $found[2] ) || $found[2] === '' ) {
					return $found[0];
				}

				$year = (int) $found[2];

				if ( $year < 1000 || $year > 9998 ) {
					return $found[0];
				}

				$start = sprintf( '%04d-01-01 00:00:00', $year );
				$next  = sprintf( '%04d-01-01 00:00:00', $year + 1 );

				return "( {$found[1]} >= '$start' AND {$found[1]} < '$next' )";
			},
			$sql
		);
	}

	/**
	 * @template T
	 *
	 * @param array<int, T> $posts By ID.
	 *
	 * @return array<int, T> Those that meet the conditions, in the same order.
	 */
	public function keep( array $posts ): array {
		if ( ! $posts ) {
			return array();
		}

		if ( $this->all === null && count( $posts ) <= self::FEW ) {
			$found = array();

			foreach ( Database::portions( array_keys( $posts ) ) as $portion ) {
				$ids    = implode( ',', $portion );
				$found += array_flip( array_filter( $this->db->column( "SELECT DISTINCT {$this->id} FROM {$this->from} WHERE ( {$this->where} ) AND {$this->id} IN ($ids)" ), is_string( ... ) ) );
			}

			return array_intersect_key( $posts, $found );
		}

		$this->all ??= $this->all();
		$kept        = array();

		foreach ( $posts as $post_id => $value ) {
			if ( ( ( $this->all[ $post_id >> self::SHIFT ] ?? 0 ) >> ( $post_id & self::MASK ) ) & 1 ) {
				$kept[ $post_id ] = $value;
			}
		}

		return $kept;
	}

	/**
	 * @return array<int, int>
	 */
	private function all(): array {
		[ $key, $is_for ] = $this->place_in_cache();
		$kept             = $key === null ? null : wp_cache_get( $key, Cache::GROUP );

		if ( is_array( $kept ) && ( $kept['for'] ?? null ) === $is_for && is_string( $kept['posts'] ?? null ) ) {
			return array_values( (array) unpack( 'V*', $kept['posts'] ) );
		}

		$place = "( {$this->id} >> " . self::SHIFT . ' )';
		$bit   = "( {$this->id} & " . self::MASK . ' )';
		$rows  = $this->db->rows( "SELECT $place AS place, BIT_OR( 1 << $bit ) AS found FROM {$this->from} WHERE {$this->where} GROUP BY $place" );
		$bits  = array_map( intval( ... ), array_column( $rows, 'found', 'place' ) );

		$places = $bits ? 1 + max( array_keys( $bits ) ) : 0;

		// pack('V*') writes 4 bytes per slot on both 32-bit and 64-bit PHP; keep below 875 KB so Memcached's 1 MB item limit is never exceeded.
		if ( $key !== null && $places * 4 <= 875_000 && $places * self::BITS <= self::HIGHEST && Cache::may_keep( (string) $this->version ) ) {
			$list = array(
				'for'   => $is_for,
				'posts' => $places ? pack( 'V*', ...array_replace( array_fill( 0, $places, 0 ), $bits ) ) : '',
			);
			wp_cache_set( $key, $list, Cache::GROUP, HOUR_IN_SECONDS );
		}

		return $bits;
	}

	/**
	 * @return array{string|null, string} One of a few keys, and what has to be there. Another list may have taken the place.
	 */
	private function place_in_cache(): array {
		if ( $this->version === null ) {
			return array( null, '' );
		}

		// WordPress writes "%" in another way in every request.
		$is_for = md5( $GLOBALS['wpdb']->remove_placeholder_escape( "{$this->id}\0{$this->from}\0{$this->where}" ) );

		return array( 'posts:' . hexdec( substr( $is_for, 0, 4 ) ) % self::KEPT, "$is_for:{$this->version}" );
	}

	/**
	 * Asks a joined table instead of the posts table.
	 *
	 * @return self|null Null when that is not possible.
	 */
	private static function without_posts( Database $db, string $posts, string $join, string $where, ?string $version ): ?self {
		preg_match_all( sprintf( self::JOIN, preg_quote( "$posts.ID", '~' ) ), $join, $tables, PREG_SET_ORDER );

		if ( ! $tables || trim( str_replace( array_column( $tables, 0 ), '', $join ) ) !== '' ) {
			return null;
		}

		$inner = array_values( array_filter( $tables, fn ( array $table ) => strtoupper( $table[1] ) === 'INNER' ) );

		[ $sql, , $table, $alias, $name, $column ] = $inner[0] ?? $tables[0];

		$id       = "$name.$column";
		$with_id  = fn ( string $sql ) => (string) preg_replace_callback( '~' . self::TEXT . '|\b' . preg_quote( "$posts.ID", '~' ) . '\b~', fn ( array $found ) => $found[0][0] === "'" ? $found[0] : $id, $sql );
		$where    = $with_id( $where );
		$is_clear = $inner ? self::only_compares( $where, $id ) : self::needs_term( $where, $id ) && count( array_unique( array_column( $tables, 2 ) ) ) === 1;

		if ( ! $is_clear || $name !== ( $alias !== '' ? $alias : $table ) || stripos( $where, "$posts." ) !== false ) {
			return null;
		}

		return new self( $db, $id, ( $alias !== '' ? "$table AS $alias" : $table ) . ' ' . $with_id( str_replace( $sql, '', $join ) ), $where, $version );
	}

	/**
	 * Whether conditions do nothing but compare columns, which are written with their table, with values.
	 */
	private static function only_compares( string $where, string $id ): bool {
		return self::consists_of( $where, 'AND|OR', self::without_term( $id ), self::COMPARISON );
	}

	/**
	 * Whether conditions are about terms, and only posts with a term can meet them. Others are not in the table of terms.
	 */
	private static function needs_term( string $where, string $id ): bool {
		if ( self::consists_of( $where, 'AND|OR', self::WITH_TERM ) ) {
			return true;
		}

		$without = self::without_term( $id );

		return self::consists_of( $where, 'AND', $without, self::WITH_TERM ) && preg_match( '~' . self::WITH_TERM . '~', (string) preg_replace( "~$without~", '', $where ) );
	}

	private static function without_term( string $id ): string {
		return sprintf( self::WITHOUT_TERM, preg_quote( $id, '~' ) );
	}

	/**
	 * @param string $words    Words that may stand between the conditions.
	 * @param string ...$parts Regular expressions of the conditions.
	 */
	private static function consists_of( string $where, string $words, string ...$parts ): bool {
		return preg_match( '~^(?:[\s()]++|' . implode( '|', $parts ) . "|\\b(?:$words)\\b)++$~i", $where ) === 1;
	}
}
