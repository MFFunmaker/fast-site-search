<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use FastSiteSearch\Shared\Infrastructure\Database;

/**
 * The tables of one index.
 */
final readonly class Tables {

	/** Names this way to store an index. One that was stored in another way can't be read, and has to be made again. */
	public const string LAYOUT = '3';

	/** Every table of this plugin has this in its name, after the site's prefix. */
	private const string PREFIX = 'fast_site_search_';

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

	public function create(): void {
		$word    = 'VARCHAR(64) NOT NULL';
		$post_id = 'BIGINT UNSIGNED NOT NULL';
		$tables  = array(
			$this->terms    => "term $word, stem $word, posts INT UNSIGNED NOT NULL, PRIMARY KEY (term), KEY stem (stem)",
			$this->postings => "term $word, first_post $post_id, postings BLOB NOT NULL, PRIMARY KEY (term, first_post)",
			$this->nearby   => 'place INT UNSIGNED NOT NULL, terms MEDIUMTEXT NOT NULL, PRIMARY KEY (place)',
			$this->posts    => "post_id $post_id, kind_id TINYINT UNSIGNED NOT NULL, modified DATETIME NOT NULL, fingerprint BINARY(16) NOT NULL, lengths BLOB NOT NULL, terms MEDIUMBLOB NOT NULL, PRIMARY KEY (post_id)",
			$this->fields   => 'id SMALLINT UNSIGNED NOT NULL, name VARCHAR(300) NOT NULL, posts INT UNSIGNED NOT NULL, length BIGINT UNSIGNED NOT NULL, PRIMARY KEY (id)',
			$this->kinds    => 'id TINYINT UNSIGNED NOT NULL, post_type VARCHAR(20) NOT NULL, post_status VARCHAR(20) NOT NULL, posts INT UNSIGNED NOT NULL, PRIMARY KEY (id)',
			$this->changes  => "post_id $post_id, revision INT UNSIGNED NOT NULL DEFAULT 1, is_failed TINYINT UNSIGNED NOT NULL DEFAULT 0, failure VARCHAR(191) NOT NULL DEFAULT '', PRIMARY KEY (post_id), KEY waiting (is_failed, post_id)",
			$this->drafts   => 'slice SMALLINT UNSIGNED NOT NULL, source BIGINT UNSIGNED NOT NULL, part SMALLINT UNSIGNED NOT NULL, content MEDIUMBLOB NOT NULL, PRIMARY KEY (slice, source, part)',
		);

		foreach ( $tables as $name => $columns ) {
			$this->db->run( 'DROP TABLE IF EXISTS %i', array( $name ) );
			$this->db->run( "CREATE TABLE %i ($columns) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin", array( $name ) );
		}
	}

	/**
	 * Drops the tables of every index of a site.
	 *
	 * @param list<int> $kept Except those with these numbers.
	 */
	public static function drop_all( Database $db, string $site_prefix, array $kept = array() ): void {
		foreach ( self::all( $db, $site_prefix ) as $table ) {
			if ( ! in_array( (int) substr( $table, strlen( $site_prefix . self::PREFIX ) ), $kept, true ) ) {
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
