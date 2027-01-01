<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Domain\Changes;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use wpdb;

final readonly class WpdbChanges implements Changes {

	public function __construct(
		private Database $db,
		private wpdb $wpdb,
		private Tables $tables,
		private SearchablePosts $searchable,
	) {}

	public function next( int $limit, int $skip = 0 ): array {
		$next = self::revisions( $this->db->rows( 'SELECT post_id, revision FROM %i WHERE is_failed = 0 ORDER BY revision DESC, post_id DESC LIMIT %d OFFSET %d', array( $this->tables->changes, $limit, $skip ) ) );
		ksort( $next );

		return $next;
	}

	public function among( array $post_ids ): array {
		return $post_ids ? self::revisions(
			$this->db->rows(
				'SELECT post_id, revision FROM %i WHERE is_failed = 0 AND post_id IN (' . Database::marks( $post_ids, '%d' ) . ') ORDER BY post_id',
				array( $this->tables->changes, ...$post_ids )
			)
		) : array();
	}

	public function set_aside( int $post_id, int $revision, string $reason ): void {
		$this->db->run(
			'UPDATE %i SET is_failed = 1, failure = %s WHERE post_id = %d AND revision = %d',
			array( $this->tables->changes, self::shortened( $reason ), $post_id, $revision )
		);
	}

	public function postpone( int $post_id ): void {
		$this->db->run( 'INSERT INTO %i (post_id) VALUES (%d) ON DUPLICATE KEY UPDATE revision = revision', array( $this->tables->changes, $post_id ) );
	}

	public function add_failure( int $post_id, string $reason ): void {
		// If the post has changed meanwhile, it is read again anyway.
		$this->db->run(
			'INSERT INTO %i (post_id, is_failed, failure) VALUES (%d, 1, %s) ON DUPLICATE KEY UPDATE revision = revision',
			array( $this->tables->changes, $post_id, self::shortened( $reason ) )
		);
	}

	public function retry(): void {
		$this->db->run( "UPDATE %i SET is_failed = 0, failure = '' WHERE is_failed = 1", array( $this->tables->changes ) );
	}

	public function add_unnoticed(): void {
		// A post without words may be one that another plugin has kept out of the index until now.
		$unnoticed = $this->db->column(
			"SELECT p.ID FROM %i p LEFT JOIN %i x ON x.post_id = p.ID LEFT JOIN %i k ON k.id = x.kind_id
			WHERE {$this->searchable->condition}
				AND ( x.post_id IS NULL OR x.entry = '' OR x.modified <> p.post_modified OR ( k.post_type <> '' AND ( CAST( k.post_type AS BINARY ) <> CAST( p.post_type AS BINARY ) OR CAST( k.post_status AS BINARY ) <> CAST( p.post_status AS BINARY ) ) ) )",
			array( $this->wpdb->posts, $this->tables->posts, $this->tables->kinds, ...$this->searchable->values )
		);
		$gone      = $this->db->column(
			"SELECT x.post_id FROM %i x LEFT JOIN %i p ON p.ID = x.post_id AND {$this->searchable->condition} WHERE p.ID IS NULL",
			array( $this->tables->posts, $this->wpdb->posts, ...$this->searchable->values )
		);

		$this->db->insert(
			'INSERT INTO %i (post_id)',
			array( $this->tables->changes ),
			'(%d)',
			array_map( fn ( string $post_id ) => array( (int) $post_id ), array( ...$unnoticed, ...$gone ) ),
			'ON DUPLICATE KEY UPDATE revision = revision'
		);
	}

	public function count(): int {
		return (int) $this->db->value( 'SELECT COUNT(*) FROM %i WHERE is_failed = 0', array( $this->tables->changes ) );
	}

	public function count_failures(): int {
		return (int) $this->db->value( 'SELECT COUNT(*) FROM %i WHERE is_failed = 1', array( $this->tables->changes ) );
	}

	public function failures( int $limit ): array {
		return array_column(
			$this->db->rows( 'SELECT post_id, failure FROM %i WHERE is_failed = 1 ORDER BY post_id LIMIT %d', array( $this->tables->changes, $limit ) ),
			'failure',
			'post_id'
		);
	}

	/**
	 * @param list<array<string, string|null>> $rows
	 *
	 * @return array<int, int>
	 */
	private static function revisions( array $rows ): array {
		return array_map( intval( ... ), array_column( $rows, 'revision', 'post_id' ) );
	}

	private static function shortened( string $reason ): string {
		// Byte-bounded so even latin1 connections never exceed VARCHAR(191) on multibyte error messages.
		return mb_strcut( mb_scrub( $reason ), 0, 191 );
	}
}
