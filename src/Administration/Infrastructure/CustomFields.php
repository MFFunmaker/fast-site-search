<?php

namespace IkesFastSiteSearch\Administration\Infrastructure;

use IkesFastSiteSearch\Administration\Domain\CustomField;
use IkesFastSiteSearch\Shared\Infrastructure\Cache;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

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
		if ( ! $types ) {
			return array();
		}

		$cache_key = $this->cache_key( 'custom-fields', $types );
		$cached    = $cache_key !== null ? wp_cache_get( $cache_key, Cache::GROUP ) : false;

		if ( is_array( $cached ) ) {
			return array_map(
				static fn ( array $item ) => new CustomField( $item['name'], $item['samples'], $item['posts'], $item['example'] ),
				$cached
			);
		}

		$newest = $this->newest_posts( $types );

		if ( ! $newest ) {
			return array();
		}

		// Group sampled IDs by post_type so wp_postmeta is queried directly without joining wp_posts.
		$by_type = array();

		foreach ( $newest as $post_id => $post_type ) {
			$by_type[ $post_type ][] = (int) $post_id;
		}

		$branches = array();
		$args     = array();
		$bytes    = 0;
		$rows     = array();

		foreach ( $by_type as $post_type => $ids ) {
			$branch = "SELECT m.meta_key, %s AS post_type, COUNT( DISTINCT m.post_id ) AS posts, MAX( m.post_id ) AS newest,
				SUBSTRING_INDEX( GROUP_CONCAT( DISTINCT LEFT( m.meta_value, %d ) SEPARATOR '" . self::SEPARATOR . "' ), '" . self::SEPARATOR . "', %d ) AS samples
			FROM %i m
			WHERE m.post_id IN (" . Database::marks( $ids, '%d' ) . ") AND m.meta_key > '' AND LEFT( m.meta_key, 1 ) <> '_' AND m.meta_value > ''
			GROUP BY m.meta_key";
			$size   = strlen( $branch ) + strlen( $post_type ) + strlen( $this->postmeta ) + strlen( implode( ',', $ids ) ) + 32;

			// Some hosts throw away SELECTs longer than 16 KB, so flush before approaching that ceiling.
			if ( $branches && $bytes + $size > 12_000 ) {
				array_push( $rows, ...$this->db->rows( implode( ' UNION ALL ', $branches ), $args ) );
				$branches = array();
				$args     = array();
				$bytes    = 0;
			}

			$branches[] = $branch;
			$bytes     += $size;
			array_push( $args, $post_type, self::LONGEST_SAMPLE, self::SAMPLES, $this->postmeta, ...$ids );
		}

		if ( $branches ) {
			array_push( $rows, ...$this->db->rows( implode( ' UNION ALL ', $branches ), $args ) );
		}

		usort(
			$rows,
			static function ( array $a, array $b ): int {
				$by_posts = (int) $b['posts'] <=> (int) $a['posts'];

				return $by_posts !== 0 ? $by_posts : strcmp( (string) $a['meta_key'], (string) $b['meta_key'] );
			}
		);

		$rows     = array_slice( $rows, 0, self::MOST );
		$of_field = array();

		foreach ( $rows as $row ) {
			// The choice is kept without the spaces around it, and that can be the name of another field.
			if ( trim( $row['meta_key'] ) === $row['meta_key'] ) {
				$of_field[ $row['meta_key'] ][] = $row;
			}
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

		if ( $cache_key !== null && function_exists( 'wp_cache_set' ) ) {
			wp_cache_set(
				$cache_key,
				array_map(
					static fn ( CustomField $field ) => array(
						'name'    => $field->name,
						'samples' => $field->samples,
						'posts'   => $field->posts,
						'example' => $field->example,
					),
					$fields
				),
				Cache::GROUP,
				5 * ( defined( 'MINUTE_IN_SECONDS' ) ? MINUTE_IN_SECONDS : 60 )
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
		if ( ! $types ) {
			return array();
		}

		$cache_key = $this->cache_key( 'custom-field-posts', $types );
		$cached    = $cache_key !== null ? wp_cache_get( $cache_key, Cache::GROUP ) : false;

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$counts = array_count_values( $this->newest_posts( $types ) );

		if ( $cache_key !== null && function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( $cache_key, $counts, Cache::GROUP, 5 * ( defined( 'MINUTE_IN_SECONDS' ) ? MINUTE_IN_SECONDS : 60 ) );
		}

		return $counts;
	}

	/**
	 * @param list<string> $types
	 */
	private function cache_key( string $prefix, array $types ): ?string {
		if ( ! function_exists( 'wp_cache_get' ) || ! function_exists( 'wp_cache_get_last_changed' ) ) {
			return null;
		}

		$sorted = $types;
		sort( $sorted );

		// Hash the full key so microtime() spaces in last_changed values never reach strict Memcached drop-ins.
		return $prefix . ':' . md5( $this->postmeta . "\0" . implode( "\0", $sorted ) . "\0" . Cache::results_version() . "\0" . wp_cache_get_last_changed( 'posts' ) );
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

		$values = array();

		// A field and its post are in one statement together.
		foreach ( Database::portions( array_map( fn ( int|string $key, int $post_id ) => array( (string) $key, $post_id ), array_keys( $posts ), $posts ), 4 ) as $portion ) {
			$keys = array_column( $portion, 0 );
			$ids  = array_values( array_unique( array_column( $portion, 1 ) ) );
			$rows = $this->db->rows(
				'SELECT meta_key, post_id, LEFT( meta_value, %d ) AS value FROM %i WHERE post_id IN (' . Database::marks( $ids, '%d' ) . ') AND meta_key IN (' . Database::marks( $keys, '%s' ) . ") AND meta_value > '' ORDER BY meta_id DESC",
				array( self::LONGEST_SAMPLE, $this->postmeta, ...$ids, ...$keys )
			);

			foreach ( $rows as $row ) {
				$key = $row['meta_key'];

				if ( ! isset( $values[ $key ] ) && ( $posts[ $key ] ?? null ) === (int) $row['post_id'] ) {
					$values[ $key ] = $row['value'];
				}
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

		$branch = "SELECT ID, post_type FROM %i WHERE post_type = %s AND post_status = 'publish' AND post_password = '' ORDER BY post_date DESC LIMIT %d";
		$sql    = count( $types ) === 1
			? $branch
			: implode( ' UNION ALL ', array_fill( 0, count( $types ), "( $branch )" ) );
		$args   = array_merge( ...array_map( fn ( string $type ) => array( $this->posts, $type, self::NEWEST ), $types ) );
		$rows   = $this->db->rows( $sql, $args );

		$this->newest_cache[ $cache_key ] = array_column( $rows, 'post_type', 'ID' );

		return $this->newest_cache[ $cache_key ];
	}
}
