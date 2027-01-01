<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Shared\Infrastructure\Database;

/**
 * The tables of one index.
 */
final readonly class Tables {

	/** Names this way to store an index. One that was stored in another way can't be read, and has to be made again. */
	public const string LAYOUT = '9';

	/** Every table of this plugin has this in its name, after the site's prefix. */
	private const string PREFIX = 'ikes_fast_site_search_';

	/** Every term, with its stem and in how many posts it is. */
	public string $terms;

	/** Where each term occurs. See Blocks. */
	public string $postings;

	/** Terms that are spelled alike. See NearbyWords. */
	public string $nearby;

	/** What the index has of each post, so that it can be taken out again. */
	public string $posts;

	/** The parts of posts. See Catalog. */
	public string $fields;

	/** The post types and statuses. See Catalog. */
	public string $kinds;

	/** The posts that changed since they were indexed. */
	public string $changes;

	/** What a new index has read but not sorted yet. See WpdbDraft. */
	public string $drafts;

	public function __construct(
		private Database $db,
		private string $site_prefix,
		private int $number,
	) {
		$this->terms    = $this->name( 'terms' );
		$this->postings = $this->name( 'postings' );
		$this->nearby   = $this->name( 'nearby' );
		$this->posts    = $this->name( 'posts' );
		$this->fields   = $this->name( 'fields' );
		$this->kinds    = $this->name( 'kinds' );
		$this->changes  = $this->name( 'changes' );
		$this->drafts   = $this->name( 'drafts' );
	}

	public function create( bool $defer_indexes = false ): void {
		// Up to 64 letters, as the bytes that they are in PHP. Some hosts connect with another character set, and letters that it
		// doesn't know would need more room there.
		$word       = 'VARBINARY(256) NOT NULL';
		$post_id    = 'INT UNSIGNED NOT NULL';
		$terms_keys = $defer_indexes
			? 'PRIMARY KEY (term), UNIQUE KEY id (id)'
			: 'PRIMARY KEY (term), UNIQUE KEY id (id), KEY stem (stem, posts, id), KEY prefix_posts (prefix, posts, term, id)';
		$tables     = array(
			$this->terms    => "id INT UNSIGNED NOT NULL, term $word, stem $word, prefix VARBINARY(8) NOT NULL, posts INT UNSIGNED NOT NULL, $terms_keys",
			$this->postings => "term_id INT UNSIGNED NOT NULL, first_post $post_id, postings BLOB NOT NULL, PRIMARY KEY (term_id, first_post)",
			$this->nearby   => 'place INT UNSIGNED NOT NULL, entries MEDIUMBLOB NOT NULL, PRIMARY KEY (place)',
			$this->posts    => "post_id $post_id, kind_id TINYINT UNSIGNED NOT NULL, modified DATETIME NOT NULL, fingerprint BINARY(16) NOT NULL, lengths BLOB NOT NULL, terms MEDIUMBLOB NOT NULL, members_only TINYINT UNSIGNED NOT NULL, PRIMARY KEY (post_id), KEY members_only (members_only)",
			$this->fields   => 'id SMALLINT UNSIGNED NOT NULL, name VARBINARY(1200) NOT NULL, posts INT UNSIGNED NOT NULL, length BIGINT UNSIGNED NOT NULL, PRIMARY KEY (id)',
			$this->kinds    => 'id TINYINT UNSIGNED NOT NULL, post_type VARCHAR(20) NOT NULL, post_status VARCHAR(20) NOT NULL, posts INT UNSIGNED NOT NULL, PRIMARY KEY (id)',
			$this->changes  => "post_id $post_id, revision INT UNSIGNED NOT NULL DEFAULT 1, is_failed TINYINT UNSIGNED NOT NULL DEFAULT 0, failure VARCHAR(191) NOT NULL DEFAULT '', PRIMARY KEY (post_id), KEY waiting (is_failed, revision, post_id)",
			$this->drafts   => 'slice SMALLINT UNSIGNED NOT NULL, source INT UNSIGNED NOT NULL, part SMALLINT UNSIGNED NOT NULL, content MEDIUMBLOB NOT NULL, PRIMARY KEY (slice, source, part)',
		);

		foreach ( $tables as $name => $columns ) {
			$this->db->run( 'DROP TABLE IF EXISTS %i', array( $name ) );
			$this->db->run( "CREATE TABLE %i ($columns) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin", array( $name ) );
		}
	}

	/**
	 * Builds deferred secondary indexes on the terms table in one sequential merge-sort pass after bulk loading.
	 * Safe to call repeatedly if a process resumes after crashing between DDL and saving index state.
	 */
	public function finish_indexes(): void {
		$existing = array_flip(
			array_map(
				static fn ( array $row ) => (string) ( $row['Key_name'] ?? '' ),
				$this->db->rows( 'SHOW INDEX FROM %i', array( $this->terms ) )
			)
		);

		$missing = array();

		if ( ! isset( $existing['stem'] ) ) {
			$missing[] = 'ADD KEY stem (stem, posts, id)';
		}

		if ( ! isset( $existing['prefix_posts'] ) ) {
			$missing[] = 'ADD KEY prefix_posts (prefix, posts, term, id)';
		}

		if ( $missing ) {
			$this->db->run( 'ALTER TABLE %i ' . implode( ', ', $missing ), array( $this->terms ) );
		}
	}

	/**
	 * @return list<string> All table names of this generation.
	 */
	public function names(): array {
		return array( $this->terms, $this->postings, $this->nearby, $this->posts, $this->fields, $this->kinds, $this->changes, $this->drafts );
	}

	/**
	 * Drops the tables of every index of a site.
	 *
	 * @param list<int> $kept Except those with these numbers.
	 */
	public static function drop_all( Database $db, string $site_prefix, array $kept = array() ): void {
		$prefix_length = strlen( $site_prefix . self::PREFIX );

		foreach ( self::all( $db, $site_prefix ) as $table ) {
			if ( preg_match( '/^(\d+)_/', substr( $table, $prefix_length ), $match ) && ! in_array( (int) $match[1], $kept, true ) ) {
				$db->run( 'DROP TABLE IF EXISTS %i', array( $table ) );
			}
		}
	}

	/**
	 * @return list<string> The tables of all indexes of a site.
	 */
	public static function all( Database $db, string $site_prefix ): array {
		return $db->column( 'SHOW TABLES LIKE %s', array( addcslashes( $site_prefix . self::PREFIX, '_%\\' ) . '%' ) );
	}

	private function name( string $table ): string {
		return $this->site_prefix . self::PREFIX . "{$this->number}_$table";
	}
}
