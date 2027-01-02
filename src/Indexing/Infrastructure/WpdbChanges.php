<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use Closure;
use IkesFastSiteSearch\Indexing\Domain\Changes;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use wpdb;

final readonly class WpdbChanges implements Changes {

	/** So many posts are noted at once. After an import there may be a million that nobody has noticed. */
	private const int AT_ONCE = 5000;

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
		$this->db->run( 'INSERT INTO %i (post_id, revision) VALUES (%d, %d) ON DUPLICATE KEY UPDATE revision = revision', array( $this->tables->changes, $post_id, ChangeNotes::low_revision() ) );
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
		// Another plugin may have kept a post out of the index until now.
		$this->add_all(
			fn ( int $after ) => $this->db->column(
				"SELECT p.ID FROM %i p LEFT JOIN %i x ON x.post_id = p.ID LEFT JOIN %i k ON k.id = x.kind_id
				WHERE p.ID > %d AND {$this->searchable->condition}
					AND ( x.post_id IS NULL OR x.hidden >= %d OR x.modified <> p.post_modified OR ( k.post_type <> '' AND ( CAST( k.post_type AS BINARY ) <> CAST( p.post_type AS BINARY ) OR CAST( k.post_status AS BINARY ) <> CAST( p.post_status AS BINARY ) ) ) )
				ORDER BY p.ID LIMIT %d",
				array( $this->wpdb->posts, $this->tables->posts, $this->tables->kinds, $after, ...$this->searchable->values, Tables::KEPT_OUT, self::AT_ONCE )
			)
		);
		$this->add_all(
			fn ( int $after ) => $this->db->column(
				"SELECT x.post_id FROM %i x LEFT JOIN %i p ON p.ID = x.post_id AND {$this->searchable->condition} WHERE x.post_id > %d AND p.ID IS NULL ORDER BY x.post_id LIMIT %d",
				array( $this->tables->posts, $this->wpdb->posts, ...$this->searchable->values, $after, self::AT_ONCE )
			)
		);
	}

	/**
	 * @param Closure(int): list<string> $after Gives the next posts after this one, AT_ONCE or all that are left.
	 */
	private function add_all( Closure $after ): void {
		$revision = ChangeNotes::low_revision();
		$last     = 0;

		do {
			$post_ids = array_map( intval( ... ), $after( $last ) );
			$found    = count( $post_ids );
			$last     = $post_ids ? max( $post_ids ) : $last;

			$this->db->insert(
				'INSERT INTO %i (post_id, revision)',
				array( $this->tables->changes ),
				'(%d, %d)',
				array_map( fn ( int $post_id ) => array( $post_id, $revision ), $post_ids ),
				'ON DUPLICATE KEY UPDATE revision = revision'
			);
		} while ( self::AT_ONCE === $found );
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
