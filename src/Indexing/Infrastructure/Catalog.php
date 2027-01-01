<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Shared\Infrastructure\Database;
use RuntimeException;

/**
 * The numbers that stand for fields and kinds of post inside postings, and how much of each the index has. It is read
 * before posts are added or removed, and saved in the same transaction as they are.
 */
final class Catalog {

	/**
	 * This row of the table with fields is none. Its length is a random number that is another one after every change of the
	 * index. It changes in the same transaction, so whoever has read it knows which index that is, whatever became of the
	 * object cache meanwhile. Its number of posts is the highest number that a term has got.
	 */
	public const int REVISION = 0;

	/**
	 * Stands for every kind of post that came after all numbers were taken.
	 */
	private const int OTHER_KIND = 0;

	private int $terms = 0;

	/**
	 * @var array<int, array{string, int, int}> Name, posts and total length, by number.
	 */
	private array $fields = array();

	/**
	 * @var array<int, array{string, string, int}> Type, status and posts, by number.
	 */
	private array $kinds = array();

	/**
	 * @var array<string, int>
	 */
	private array $field_numbers = array();

	/**
	 * @var array<string, int> By type and status.
	 */
	private array $kind_numbers = array();

	/**
	 * @var array<int, true> Fields created or modified since the last save().
	 */
	private array $dirty_fields = array();

	/**
	 * @var array<int, true> Kinds created or modified since the last save().
	 */
	private array $dirty_kinds = array();

	public function __construct(
		private readonly Database $db,
		private readonly Tables $tables,
	) {
		$rows = $db->rows(
			"SELECT 'f' AS kind, id, name AS a, '' AS b, posts, length FROM %i
			UNION ALL
			SELECT 'k' AS kind, id, post_type AS a, post_status AS b, posts, 0 AS length FROM %i",
			array( $tables->fields, $tables->kinds )
		);

		foreach ( $rows as $row ) {
			if ( $row['kind'] === 'f' ) {
				if ( (int) $row['id'] === self::REVISION ) {
					$this->terms = (int) $row['posts'];
					continue;
				}

				$this->add_field( (int) $row['id'], (string) $row['a'], (int) $row['posts'], (int) $row['length'] );
			} else {
				$this->add_kind( (int) $row['id'], (string) $row['a'], (string) $row['b'], (int) $row['posts'] );
			}
		}
	}

	public function field( string $name ): int {
		if ( ! isset( $this->field_numbers[ $name ] ) ) {
			$number = count( $this->fields ) + 1;

			if ( $number > Posting::MOST_FIELDS || mb_strlen( $name ) > 300 ) {
				throw new RuntimeException( 'The post has a field with a very long name, or the site has more than 1,023 different fields.' );
			}

			$this->add_field( $number, $name, 0, 0 );
			$this->dirty_fields[ $number ] = true;
		}

		return $this->field_numbers[ $name ];
	}

	public function kind( string $type, string $status ): int {
		if ( isset( $this->kind_numbers[ "$type $status" ] ) ) {
			return $this->kind_numbers[ "$type $status" ];
		}

		$number = 1 + count( array_diff_key( $this->kinds, array( self::OTHER_KIND => true ) ) );

		if ( $number <= Posting::MOST_KINDS ) {
			$this->add_kind( $number, $type, $status, 0 );
			$this->dirty_kinds[ $number ] = true;

			return $number;
		}

		if ( ! isset( $this->kinds[ self::OTHER_KIND ] ) ) {
			$this->kinds[ self::OTHER_KIND ]       = array( '', '', 0 );
			$this->dirty_kinds[ self::OTHER_KIND ] = true;
		}

		return self::OTHER_KIND;
	}

	/**
	 * @return int A number for a new term, which no other one has or had.
	 */
	public function new_term(): int {
		return ++$this->terms;
	}

	/**
	 * Counts a post, or no longer counts it. One without any words is not counted, because no search finds it.
	 *
	 * @param array<int, int> $lengths By field number.
	 * @param int             $times   1 or -1.
	 */
	public function count( int $kind, array $lengths, int $times ): void {
		if ( ! $lengths ) {
			return;
		}

		$this->kinds[ $kind ][2]   += $times;
		$this->dirty_kinds[ $kind ] = true;

		foreach ( $lengths as $field => $length ) {
			$this->fields[ $field ][1]   += $times;
			$this->fields[ $field ][2]   += $times * $length;
			$this->dirty_fields[ $field ] = true;
		}
	}

	public function save(): void {
		$fields = array( array( self::REVISION, '', $this->terms, random_int( 1, PHP_INT_MAX ) ) );
		$kinds  = array();

		foreach ( array_keys( $this->dirty_fields ) as $number ) {
			[ $name, $posts, $length ] = $this->fields[ $number ];
			$fields[]                  = array( $number, $name, $posts, $length );
		}

		foreach ( array_keys( $this->dirty_kinds ) as $number ) {
			[ $type, $status, $posts ] = $this->kinds[ $number ];
			$kinds[]                   = array( $number, $type, $status, $posts );
		}

		$this->db->insert(
			'INSERT INTO %i (id, name, posts, length)',
			array( $this->tables->fields ),
			'(%d,%s,%d,%d)',
			$fields,
			'ON DUPLICATE KEY UPDATE posts = VALUES( posts ), length = VALUES( length )'
		);
		$this->dirty_fields = array();

		if ( $kinds ) {
			$this->db->insert(
				'INSERT INTO %i (id, post_type, post_status, posts)',
				array( $this->tables->kinds ),
				'(%d,%s,%s,%d)',
				$kinds,
				'ON DUPLICATE KEY UPDATE posts = VALUES( posts )'
			);
			$this->dirty_kinds = array();
		}
	}

	private function add_field( int $number, string $name, int $posts, int $length ): void {
		$this->fields[ $number ]      = array( $name, $posts, $length );
		$this->field_numbers[ $name ] = $number;
	}

	private function add_kind( int $number, string $type, string $status, int $posts ): void {
		$this->kinds[ $number ]                = array( $type, $status, $posts );
		$this->kind_numbers[ "$type $status" ] = $number;
	}
}
