<?php

namespace FastSiteSearch\Administration\Infrastructure;

use FastSiteSearch\Administration\Domain\CustomField;
use FastSiteSearch\Shared\Infrastructure\Database;

/**
 * The custom fields that the site's posts have.
 */
final class CustomFields {

	/** Of names together with post types. */
	private const int MOST = 400;

	/** So many posts of a type show which fields it has. Asking all of them takes seconds on a large site. */
	private const int NEWEST = 300;

	private const int SAMPLES = 4;

	/** A sample is only to give an idea, and a value can be a whole page. */
	private const int LONGEST_SAMPLE = 80;

	/** Between samples. No text has it. */
	private const string SEPARATOR = "\x1F";

	/** @var array<string, array<int, string>> Cached newest post_type by post ID, keyed by types list. */
	private array $newest_cache = array();

	/**
	 * @param string $posts    The site's table.
	 * @param string $postmeta The same.
	 */
	public function __construct(
		private readonly Database $db,
		private readonly string $posts,
		private readonly string $postmeta,
	) {}

	/**
	 * @param list<string> $types Post types.
	 *
	 * @return list<CustomField> Those that their newest posts have something in, without those that WordPress hides because
	 *     plugins use them for themselves.
	 */
	public function all( array $types ): array {
		$newest = $this->newest_posts( $types );

		if ( ! $newest ) {
			return array();
		}

		$ids  = array_keys( $newest );
		$rows = $this->db->rows(
			"SELECT m.meta_key, p.post_type, COUNT( DISTINCT p.ID ) AS posts, MAX( p.ID ) AS newest,
				SUBSTRING_INDEX( GROUP_CONCAT( DISTINCT LEFT( m.meta_value, %d ) SEPARATOR '" . self::SEPARATOR . "' ), '" . self::SEPARATOR . "', %d ) AS samples
			FROM %i p JOIN %i m ON m.post_id = p.ID
			WHERE p.ID IN (" . Database::marks( $ids, '%d' ) . ") AND m.meta_key > '' AND LEFT( m.meta_key, 1 ) <> '_' AND m.meta_value > ''
			GROUP BY m.meta_key, p.post_type ORDER BY posts DESC, m.meta_key LIMIT %d",
			array( self::LONGEST_SAMPLE, self::SAMPLES, $this->posts, $this->postmeta, ...$ids, self::MOST )
		);

		$of_field = array();

		foreach ( $rows as $row ) {
			$of_field[ $row['meta_key'] ][] = $row;
		}

		$values = $this->values( array_map( fn ( array $its ) => (int) $its[0]['newest'], $of_field ) );
		$fields = array();

		foreach ( $of_field as $name => $its ) {
			$samples  = explode( self::SEPARATOR, implode( self::SEPARATOR, array_column( $its, 'samples' ) ) );
			$value    = $values[ $name ] ?? '';
			$example  = trim( $value ) !== '' ? (int) $its[0]['newest'] : null;
			$fields[] = new CustomField(
				(string) $name,
				array_slice( array_values( array_unique( array_filter( array( $value, ...$samples ), fn ( string $sample ) => trim( $sample ) !== '' ) ) ), 0, self::SAMPLES ),
				array_map( intval( ... ), array_column( $its, 'posts', 'post_type' ) ),
				$example
			);
		}

		return $fields;
	}

	/**
	 * How many posts of each type were looked at.
	 *
	 * @param list<string> $types
	 *
	 * @return array<string, int>
	 */
	public function posts( array $types ): array {
		return array_count_values( $this->newest_posts( $types ) );
	}

	/**
	 * @param array<int|string, int> $posts By field: a post that has it.
	 *
	 * @return array<int|string, string> By field: what that post has in it.
	 */
	private function values( array $posts ): array {
		if ( ! $posts ) {
			return array();
		}

		$ids    = array_values( array_unique( $posts ) );
		$keys   = array_map( strval( ... ), array_keys( $posts ) );
		$rows   = $this->db->rows(
			'SELECT meta_key, post_id, LEFT( meta_value, %d ) AS value FROM %i WHERE post_id IN (' . Database::marks( $ids, '%d' ) . ') AND meta_key IN (' . Database::marks( $keys, '%s' ) . ") AND meta_value > '' ORDER BY meta_id DESC",
			array( self::LONGEST_SAMPLE, $this->postmeta, ...$ids, ...$keys )
		);
		$values = array();

		foreach ( $rows as $row ) {
			$key = $row['meta_key'];

			if ( ! isset( $values[ $key ] ) && ( $posts[ $key ] ?? null ) === (int) $row['post_id'] ) {
				$values[ $key ] = $row['value'];
			}
		}

		return $values;
	}

	/**
	 * @param list<string> $types
	 *
	 * @return array<int, string> Post type by ID.
	 */
	private function newest_posts( array $types ): array {
		if ( ! $types ) {
			return array();
		}

		$cache_key = implode( "\0", $types );

		if ( isset( $this->newest_cache[ $cache_key ] ) ) {
			return $this->newest_cache[ $cache_key ];
		}

		$sql  = implode( ' UNION ALL ', array_fill( 0, count( $types ), "( SELECT ID, post_type FROM %i WHERE post_type = %s AND post_status = 'publish' AND post_password = '' ORDER BY post_date DESC LIMIT %d )" ) );
		$args = array_merge( ...array_map( fn ( string $type ) => array( $this->posts, $type, self::NEWEST ), $types ) );
		$rows = $this->db->rows( $sql, $args );

		$this->newest_cache[ $cache_key ] = array_column( $rows, 'post_type', 'ID' );

		return $this->newest_cache[ $cache_key ];
	}
}
