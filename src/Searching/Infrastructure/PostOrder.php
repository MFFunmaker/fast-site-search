<?php

namespace FastSiteSearch\Searching\Infrastructure;

use FastSiteSearch\Shared\Infrastructure\Database;

/**
 * Puts posts in the order that a query of WordPress asks for, such as the newest first.
 */
final readonly class PostOrder {

	/**
	 * For so many posts the rows, which have the posts' whole text in them, are not worth reading one by one. An index of
	 * the table often has all that the order needs.
	 */
	private const int MANY = 1000;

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
		if ( ! $post_ids ) {
			return array();
		}

		$id    = "{$this->posts}.ID";
		$hint  = count( $post_ids ) > self::MANY ? 'IGNORE INDEX (PRIMARY)' : '';
		$group = trim( $this->groupby ) === '' ? '' : "GROUP BY {$this->groupby}";
		$order = trim( $this->orderby ) === '' ? $id : "{$this->orderby}, $id DESC";
		$limit = $count === null && $skipped === 0 ? '' : "LIMIT $skipped, " . ( $count ?? PHP_INT_MAX );
		$sql   = "SELECT $id FROM {$this->posts} $hint {$this->join} WHERE ( 1 = 1 {$this->where} ) AND $id IN (" . implode( ',', $post_ids ) . ") $group ORDER BY $order $limit";

		return $this->db->accepts( $sql ) ? array_map( intval( ... ), $this->db->column( $sql ) ) : null;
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
