<?php

namespace FastSiteSearch\Searching\Infrastructure;

use FastSiteSearch\Shared\Infrastructure\Database;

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

	/** Posts whose IDs follow each other are asked for as the bits of one number, which takes a fraction of the memory. */
	private const int BITS = 60;

	/** A table that is joined by nothing but the post's ID, as WP_Query writes it. */
	private const string JOIN = '~\b(LEFT|INNER) JOIN (\w+)(?: AS (\w+))? ON \(\s*%s = (\w+)\.(\w+)\s*\)~';

	/** Posts that have one of some terms, and posts that have none of them, as WP_Tax_Query writes it. */
	private const string WITH_TERM    = '\w+\.term_taxonomy_id IN \([\d,\s]++\)';
	private const string WITHOUT_TERM = '%s NOT IN \(\s*SELECT object_id\s+FROM \w+\s+WHERE term_taxonomy_id IN \([\d,\s]++\)\s*\)';

	private const string TEXT = "'(?:[^'\\\\]++|\\\\.|'')*+'";

	/** Comparisons of columns with values. */
	private const string COMPARISON = '\w+\.\w+|' . self::TEXT . '|-?\d++(?:\.\d++)?|[,=<>!]|\b(?:NOT|IN|LIKE|REGEXP|BETWEEN|CAST|AS|SIGNED|UNSIGNED|CHAR|BINARY|DATE|DATETIME|TIME|DECIMAL)\b';

	/** @var array<int, int>|null All posts that meet the conditions, as bits. */
	private ?array $all = null;

	/**
	 * @param string $id    The column that has the post's ID.
	 * @param string $from  A table, and others that are joined.
	 * @param string $where Conditions, prepared.
	 */
	public function __construct(
		private readonly Database $db,
		private readonly string $id,
		private readonly string $from,
		private readonly string $where,
	) {}

	/**
	 * For posts that are known to exist.
	 *
	 * @param string                 $posts      The posts table.
	 * @param string                 $join       What a query joins to it.
	 * @param non-empty-list<string> $conditions All have to be met.
	 */
	public static function of( Database $db, string $posts, string $join, array $conditions ): self {
		$where = '( ' . implode( ' ) AND ( ', $conditions ) . ' )';

		return self::without_posts( $db, $posts, $join, $where ) ?? new self( $db, "$posts.ID", "$posts $join", $where );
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
			$ids = implode( ',', array_keys( $posts ) );

			return array_intersect_key( $posts, array_flip( $this->db->column( "SELECT DISTINCT {$this->id} FROM {$this->from} WHERE {$this->where} AND {$this->id} IN ($ids)" ) ) );
		}

		$this->all ??= $this->all();
		$kept        = array();

		foreach ( $posts as $post_id => $value ) {
			if ( ( ( $this->all[ intdiv( $post_id, self::BITS ) ] ?? 0 ) >> ( $post_id % self::BITS ) ) & 1 ) {
				$kept[ $post_id ] = $value;
			}
		}

		return $kept;
	}

	/**
	 * @return array<int, int>
	 */
	private function all(): array {
		$place = "{$this->id} DIV " . self::BITS;
		$bit   = "{$this->id} MOD " . self::BITS;
		$rows  = $this->db->rows( "SELECT $place AS place, BIT_OR( 1 << ( $bit ) ) AS found FROM {$this->from} WHERE {$this->where} GROUP BY $place" );

		return array_map( intval( ... ), array_column( $rows, 'found', 'place' ) );
	}

	/**
	 * Asks a joined table instead of the posts table.
	 *
	 * @return self|null Null when that is not possible.
	 */
	private static function without_posts( Database $db, string $posts, string $join, string $where ): ?self {
		preg_match_all( sprintf( self::JOIN, preg_quote( "$posts.ID", '~' ) ), $join, $tables, PREG_SET_ORDER );

		if ( ! $tables || trim( str_replace( array_column( $tables, 0 ), '', $join ) ) !== '' ) {
			return null;
		}

		$inner = array_values( array_filter( $tables, fn ( array $table ) => $table[1] === 'INNER' ) );

		[ $sql, , $table, $alias, $name, $column ] = $inner[0] ?? $tables[0];

		$id       = "$name.$column";
		$with_id  = fn ( string $sql ) => (string) preg_replace_callback( '~' . self::TEXT . '|\b' . preg_quote( "$posts.ID", '~' ) . '\b~', fn ( array $found ) => $found[0][0] === "'" ? $found[0] : $id, $sql );
		$where    = $with_id( $where );
		$is_clear = $inner ? self::only_compares( $where, $id ) : self::needs_term( $where, $id ) && count( array_unique( array_column( $tables, 2 ) ) ) === 1;

		if ( ! $is_clear || $name !== ( $alias !== '' ? $alias : $table ) || str_contains( $where, "$posts." ) ) {
			return null;
		}

		return new self( $db, $id, ( $alias !== '' ? "$table AS $alias" : $table ) . ' ' . $with_id( str_replace( $sql, '', $join ) ), $where );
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
