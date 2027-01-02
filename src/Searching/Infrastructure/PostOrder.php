<?php

namespace IkesFastSiteSearch\Searching\Infrastructure;

use IkesFastSiteSearch\Shared\Infrastructure\Database;

/**
 * Puts posts in the order that a query of WordPress asks for, such as the newest first.
 */
final readonly class PostOrder {

	/** With more posts than this, it may be quicker to look at the first ones of all posts. */
	private const int MANY = 1000;

	/**
	 * For so many posts the rows, which have the posts' whole text in them, are not worth reading one by one. An index of
	 * the table often has all that the order needs.
	 */
	private const int VERY_MANY = 5000;

	/** Maximum page depth ($skipped + $count) for covering-index cursor pull before falling back to IN (...). */
	private const int MAX_PULL_NEED = 2000;

	/**
	 * @param Database $db
	 * @param string   $posts   The posts table.
	 * @param string   $join    Other tables of the query, as WP_Query has them.
	 * @param string   $where   Its conditions, starting with "AND".
	 * @param string   $groupby Its groups, which are single posts, or an empty string.
	 * @param string   $orderby Its order, or an empty string when it asks for none.
	 */
	public function __construct(
		private Database $db,
		private string $posts,
		private string $join,
		private string $where,
		private string $groupby,
		private string $orderby,
	) {}

	/**
	 * @param list<int> $post_ids
	 * @param int       $skipped How many to leave out from the start.
	 * @param int|null  $count   How many to give, or null for all others.
	 *
	 * @return list<int>|null Null when there are more posts than the database takes in one statement.
	 */
	public function slice( array $post_ids, int $skipped, ?int $count ): ?array {
		$skipped = max( 0, $skipped );

		if ( ! $post_ids || $count === 0 || $skipped >= count( $post_ids ) ) {
			return array();
		}

		$list = self::list_in( $this->orderby, $this->posts );

		if ( $list ) {
			return array_slice( self::as_listed( $post_ids, ...$list ), $skipped, $count );
		}

		if ( $count !== null && count( $post_ids ) > self::MANY && $skipped + $count <= self::MAX_PULL_NEED ) {
			$pulled = $this->pull_by_date( $post_ids, $skipped, $count );

			if ( $pulled !== null ) {
				return $pulled;
			}
		}

		return $this->sorted( $post_ids, $skipped, $count ) ?? ( $count === null ? null : $this->slice_of_parts( $post_ids, $skipped, $count ) );
	}

	/**
	 * A list of thousands of products can be too long for a statement, and only few of them have to be put in order.
	 *
	 * @param list<int> $post_ids
	 *
	 * @return string The same order, but for no others than these posts.
	 */
	public static function of_only( array $post_ids, string $orderby, string $posts ): string {
		$list = self::list_in( $orderby, $posts );

		if ( ! $list ) {
			return $orderby;
		}

		return $post_ids ? "FIELD( $posts.ID, " . implode( ',', self::as_listed( $post_ids, ...$list ) ) . ' )' : '';
	}

	/**
	 * @return array{list<int>, bool}|null The posts that the order lists, as "post__in" does, and whether the last one comes first.
	 */
	private static function list_in( string $orderby, string $posts ): ?array {
		return preg_match( '~^\s*FIELD\(\s*' . preg_quote( "$posts.ID", '~' ) . '\s*,([\d,\s]++)\)\s*(ASC|DESC)?\s*$~i', $orderby, $found )
			? array( array_map( intval( ... ), explode( ',', $found[1] ) ), strtoupper( $found[2] ?? '' ) === 'DESC' )
			: null;
	}

	/**
	 * @param list<int> $post_ids
	 * @param list<int> $of_order The posts that the order lists.
	 *
	 * @return list<int> As the database would sort them: what isn't on the list comes before its first one.
	 */
	private static function as_listed( array $post_ids, array $of_order, bool $is_reversed ): array {
		$posts  = array_fill_keys( $post_ids, true );
		$places = array_fill_keys( $of_order, true );
		$listed = array_keys( array_intersect_key( $places, $posts ) );
		$others = array_keys( array_diff_key( $posts, $places ) );
		rsort( $others );

		return $is_reversed ? array( ...array_reverse( $listed ), ...$others ) : array( ...$others, ...$listed );
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 *
	 * @return list<int>|null Null when there are more posts than the database takes in one statement.
	 */
	private function sorted( array $post_ids, int $skipped, ?int $count ): ?array {
		$where    = PostFilter::sargable_dates( $this->where, $this->posts );
		$id       = "{$this->posts}.ID";
		$group    = trim( $this->groupby ) === '' ? '' : "GROUP BY {$this->groupby}";
		$order    = trim( $this->orderby ) === '' ? $id : "{$this->orderby}, $id DESC";
		$limit    = $count === null && $skipped === 0 ? '' : "LIMIT $skipped, " . ( $count ?? PHP_INT_MAX );
		$by_index = count( $post_ids ) > self::VERY_MANY
			&& trim( $this->join ) === ''
			&& trim( $this->groupby ) === ''
			&& $this->uses_date_index()
			&& count( KindCondition::of( "1 = 1 $where", $this->posts )->pairs( 2 ) ?? array() ) === 1;

		if ( ! $by_index && count( $post_ids ) > self::MANY && $this->db->supports_json_table() ) {
			// Without the primary key the database would compare each of these posts with all others, for minutes. The posts table
			// has to come first here, because WordPress and HyperDB take the first name for the table that a statement is about.
			$json = '[' . implode( ',', array_map( intval( ... ), $post_ids ) ) . ']';
			$sql  = "SELECT $id FROM {$this->posts} INNER JOIN JSON_TABLE( '$json', '\$[*]' COLUMNS ( id BIGINT UNSIGNED PATH '\$' ) ) AS fss_ids ON fss_ids.id = $id {$this->join} WHERE ( 1 = 1 $where ) $group ORDER BY $order $limit";
		} else {
			$hint = $by_index ? 'IGNORE INDEX (PRIMARY)' : '';
			$sql  = "SELECT $id FROM {$this->posts} $hint {$this->join} WHERE ( 1 = 1 $where ) AND $id IN (" . implode( ',', $post_ids ) . ") $group ORDER BY $order $limit";
		}

		return $this->db->accepts( $sql ) ? array_map( intval( ... ), $this->db->column( $sql ) ) : null;
	}

	/**
	 * With short statements. The first posts of all are among the first ones of each part.
	 *
	 * @param list<int> $post_ids
	 *
	 * @return list<int>|null Null when that is not possible, or not worth it.
	 */
	private function slice_of_parts( array $post_ids, int $skipped, int $count ): ?array {
		$parts = Database::portions( $post_ids );
		$first = array();

		if ( count( $parts ) === 1 || 2 * ( $skipped + $count ) * count( $parts ) > count( $post_ids ) ) {
			return null;
		}

		foreach ( $parts as $part ) {
			$of_part = $this->sorted( $part, 0, $skipped + $count );

			if ( $of_part === null ) {
				return null;
			}

			array_push( $first, ...$of_part );
		}

		return $this->slice( $first, $skipped, $count );
	}

	/**
	 * Pulls rows in covering-index order without sending a huge IN (...) list, falling back when matches are sparse.
	 *
	 * @param list<int> $post_ids
	 *
	 * @return list<int>|null Null to fall back to IN (...).
	 */
	private function pull_by_date( array $post_ids, int $skipped, int $count ): ?array {
		$direction = $this->simple_date_direction();

		if ( $direction === null || trim( $this->join ) !== '' || trim( $this->groupby ) !== '' ) {
			return null;
		}

		$where   = PostFilter::sargable_dates( $this->where, $this->posts );
		$kind    = KindCondition::of( "1 = 1 $where", $this->posts );
		$pairs   = $kind->pairs();
		$extra   = $kind->others() ? ' AND ( ' . implode( ' ) AND ( ', $kind->others() ) . ' )' : '';
		$need    = $skipped + $count;
		$wanted  = array_flip( $post_ids );
		$matched = array();
		$batch   = max( 250, min( 2000, $need * 4 ) );
		$compare = $direction === 'DESC' ? '<' : '>';
		$cursor  = null;
		$id_col  = "{$this->posts}.ID";
		$date    = "{$this->posts}.post_date";

		// Another plugin's condition may have a percent sign in it, which is no placeholder.
		[ $where, $extra ] = str_replace( '%', '%%', array( $where, $extra ) );

		for ( $round = 0; $round < 3; $round++ ) {
			if ( $pairs !== null && count( $pairs ) > 1 ) {
				// Per-(post_type, post_status) UNION ALL keeps every branch on type_status_date (type=ref, Using index, zero filesort).
				$branches = array();
				$args     = array();

				foreach ( $pairs as [ $type, $status ] ) {
					if ( $cursor === null ) {
						$branches[] = "(SELECT $id_col AS id, $date AS post_date FROM {$this->posts} WHERE {$this->posts}.post_type = %s AND {$this->posts}.post_status = %s $extra ORDER BY {$this->orderby}, $id_col DESC LIMIT %d)";
						array_push( $args, $type, $status, $batch );
					} else {
						$branches[] = "(SELECT $id_col AS id, $date AS post_date FROM {$this->posts} WHERE {$this->posts}.post_type = %s AND {$this->posts}.post_status = %s $extra AND ( $date $compare %s OR ( $date = %s AND $id_col < %d ) ) ORDER BY {$this->orderby}, $id_col DESC LIMIT %d)";
						array_push( $args, $type, $status, $cursor[0], $cursor[0], $cursor[1], $batch );
					}
				}

				$args[] = $batch;
				$sql    = implode( ' UNION ALL ', $branches ) . " ORDER BY post_date $direction, id DESC LIMIT %d";

				if ( ! $this->db->accepts( $sql . implode( '', array_map( strval( ... ), $args ) ) ) ) {
					return null;
				}

				$rows = $this->db->rows( $sql, $args );
			} elseif ( $cursor === null ) {
				$sql = "SELECT $id_col AS id, $date AS post_date FROM {$this->posts} WHERE ( 1 = 1 $where ) ORDER BY {$this->orderby}, $id_col DESC LIMIT %d";

				if ( ! $this->db->accepts( $sql . $batch ) ) {
					return null;
				}

				$rows = $this->db->rows( $sql, array( $batch ) );
			} else {
				$sql  = "SELECT $id_col AS id, $date AS post_date FROM {$this->posts} WHERE ( 1 = 1 $where ) AND ( $date $compare %s OR ( $date = %s AND $id_col < %d ) ) ORDER BY {$this->orderby}, $id_col DESC LIMIT %d";
				$args = array( $cursor[0], $cursor[0], $cursor[1], $batch );

				if ( ! $this->db->accepts( $sql . implode( '', array_map( strval( ... ), $args ) ) ) ) {
					return null;
				}

				$rows = $this->db->rows( $sql, $args );
			}

			foreach ( $rows as $row ) {
				$post_id = (int) $row['id'];

				if ( isset( $wanted[ $post_id ] ) ) {
					$matched[] = $post_id;

					if ( count( $matched ) >= $need ) {
						return array_slice( $matched, $skipped, $count );
					}
				}
			}

			if ( count( $rows ) < $batch ) {
				return array_slice( $matched, $skipped, $count );
			}

			$last   = end( $rows );
			$cursor = array( (string) $last['post_date'], (int) $last['id'] );
			$batch  = min( 4000, $batch * 2 );
		}

		return null;
	}

	/**
	 * Whether the order is strictly on post_date (ASC or DESC), so keyset cursor pagination matches ORDER BY exactly.
	 */
	private function simple_date_direction(): ?string {
		if ( ! preg_match( '/^\s*(?:`?' . preg_quote( $this->posts, '/' ) . '`?\.)?`?post_date`?(?:\s+(ASC|DESC))?\s*$/i', $this->orderby, $match ) ) {
			return null;
		}

		return strtoupper( $match[1] ?? 'ASC' );
	}

	/**
	 * Whether the order starts with post_date, where WordPress's type_status_date index covers it.
	 */
	private function uses_date_index(): bool {
		return (bool) preg_match( '/^\s*(?:`?' . preg_quote( $this->posts, '/' ) . '`?\.)?`?post_date`?\b/i', $this->orderby );
	}

	/**
	 * Whether the posts come in another order each time.
	 */
	public function is_random(): bool {
		return stripos( $this->orderby, 'rand(' ) !== false;
	}

	/**
	 * The order, to tell one query from another.
	 */
	public function sql(): string {
		return $this->orderby;
	}
}
