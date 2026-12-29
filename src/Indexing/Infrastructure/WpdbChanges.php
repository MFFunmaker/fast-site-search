<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use FastSiteSearch\Core\Infrastructure\Database;
use FastSiteSearch\Indexing\Domain\Changes;
use wpdb;

final readonly class WpdbChanges implements Changes {

	public function __construct(
		private Database $db,
		private Tables $tables,
		private wpdb $wpdb,
		private SearchablePosts $searchable,
	) {}

	public function add( array $post_ids ): void {
		if ( $post_ids ) {
			$this->insert( 'VALUES (' . str_replace( ',', '),(', $this->db->ids( $post_ids ) ) . ')' );
		}
	}

	public function add_everything(): void {
		$this->insert( "SELECT p.ID FROM {$this->wpdb->posts} p WHERE {$this->searchable->condition( 'p' )}" );
		$this->insert( "SELECT e.post_id FROM {$this->tables->entries} e" );
	}

	public function next( int $limit ): array {
		$rows = $this->db->rows( "SELECT post_id, revision FROM {$this->tables->changes} WHERE failure IS NULL ORDER BY post_id LIMIT $limit" );

		return array_map( intval( ... ), array_column( $rows, 'revision', 'post_id' ) );
	}

	public function finish( array $changes ): void {
		foreach ( array_unique( $changes ) as $revision ) {
			$this->db->run( "DELETE FROM {$this->tables->changes} WHERE revision = $revision AND post_id IN ({$this->db->ids( array_keys( $changes, $revision, true ) )})" );
		}
	}

	public function set_aside( int $post_id, int $revision, string $reason ): void {
		$reason = $this->db->string( mb_substr( mb_scrub( $reason ), 0, 191 ) );
		$this->db->run( "UPDATE {$this->tables->changes} SET failure = $reason WHERE post_id = $post_id AND revision = $revision" );
	}

	public function retry(): void {
		$this->db->run( "UPDATE {$this->tables->changes} SET failure = NULL WHERE failure IS NOT NULL" );
	}

	public function count(): int {
		return $this->db->number( "SELECT COUNT(*) FROM {$this->tables->changes} WHERE failure IS NULL" );
	}

	public function failures(): array {
		return array_column( $this->db->rows( "SELECT post_id, failure FROM {$this->tables->changes} WHERE failure IS NOT NULL" ), 'failure', 'post_id' );
	}

	private function insert( string $posts ): void {
		$this->db->run( "INSERT INTO {$this->tables->changes} (post_id) $posts ON DUPLICATE KEY UPDATE revision = revision + 1, failure = NULL" );
	}
}
