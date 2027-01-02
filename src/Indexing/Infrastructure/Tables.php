<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Shared\Infrastructure\Database;

/**
 * The tables of one index.
 */
final readonly class Tables {

	/** Names this way to store an index. One that was stored in another way can't be read, and has to be made again. */
	public const string LAYOUT = '12';

	/** What the column "hidden" of a post says: only members may read it, another plugin keeps it out of searches, or both. */
	public const int MEMBERS_ONLY = 1;
	public const int KEPT_OUT     = 2;

	/** Every table of this plugin has this in its name, after the site's prefix. */
	private const string PREFIX = 'ikes_fast_site_search_';

	/** Every term, in how many posts it is and, if these are few, in which ones. See TermPages. */
	public string $terms;

	/** Where the other terms occur. See Blocks. */
	public string $postings;

	/** The words that a misspelled one may have been meant to be. See WordLists. */
	public string $words;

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
		$this->words    = $this->name( 'words' );
		$this->posts    = $this->name( 'posts' );
		$this->fields   = $this->name( 'fields' );
		$this->kinds    = $this->name( 'kinds' );
		$this->changes  = $this->name( 'changes' );
		$this->drafts   = $this->name( 'drafts' );
	}

	public function create(): void {
		// Up to 64 letters, as the bytes that they are in PHP. Some hosts connect with another character set, and letters that it
		// doesn't know would need more room there.
		$word    = 'VARBINARY(256) NOT NULL';
		$post_id = 'INT UNSIGNED NOT NULL';
		$tables  = array(
			$this->terms    => "first $word, terms MEDIUMBLOB NOT NULL, PRIMARY KEY (first)",
			$this->postings => "term_id INT UNSIGNED NOT NULL, first_post $post_id, postings BLOB NOT NULL, PRIMARY KEY (term_id, first_post)",
			$this->words    => "length TINYINT UNSIGNED NOT NULL, first $word, words MEDIUMBLOB NOT NULL, PRIMARY KEY (length, first)",
			$this->posts    => "post_id $post_id, kind_id TINYINT UNSIGNED NOT NULL, modified DATETIME NOT NULL, fingerprint BINARY(8) NOT NULL, entry MEDIUMBLOB NOT NULL, hidden TINYINT UNSIGNED NOT NULL, PRIMARY KEY (post_id), KEY hidden (hidden)",
			$this->fields   => 'id SMALLINT UNSIGNED NOT NULL, name VARBINARY(1200) NOT NULL, posts INT UNSIGNED NOT NULL, length BIGINT UNSIGNED NOT NULL, PRIMARY KEY (id)',
			$this->kinds    => 'id TINYINT UNSIGNED NOT NULL, post_type VARCHAR(20) NOT NULL, post_status VARCHAR(20) NOT NULL, posts INT UNSIGNED NOT NULL, PRIMARY KEY (id)',
			$this->changes  => "post_id $post_id, revision INT UNSIGNED NOT NULL DEFAULT 1, is_failed TINYINT UNSIGNED NOT NULL DEFAULT 0, failure VARCHAR(191) NOT NULL DEFAULT '', PRIMARY KEY (post_id), KEY waiting (is_failed, revision, post_id)",
			$this->drafts   => 'slice INT UNSIGNED NOT NULL, source INT UNSIGNED NOT NULL, part SMALLINT UNSIGNED NOT NULL, bytes INT UNSIGNED NOT NULL, content MEDIUMBLOB NOT NULL, PRIMARY KEY (slice, source, part)',
		);

		// Not in place of others: nobody makes two with the same number, unless one process doesn't know of the other.
		foreach ( $tables as $name => $columns ) {
			$this->db->run( "CREATE TABLE %i ($columns) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin", array( $name ) );
		}
	}


	/**
	 * @return list<string> All table names of this generation.
	 */
	public function names(): array {
		return array( $this->terms, $this->postings, $this->words, $this->posts, $this->fields, $this->kinds, $this->changes, $this->drafts );
	}

	/**
	 * Drops the tables of every index of a site.
	 *
	 * @param list<int> $kept Except those with these numbers.
	 */
	public static function drop_all( Database $db, string $site_prefix, array $kept = array() ): void {
		foreach ( self::numbers( $db, $site_prefix ) as $table => $number ) {
			if ( ! in_array( $number, $kept, true ) ) {
				$db->run( 'DROP TABLE IF EXISTS %i', array( $table ) );
			}
		}
	}

	/**
	 * The highest number of an index that has a table, or 0.
	 */
	public static function highest( Database $db, string $site_prefix ): int {
		return max( array( 0, ...array_values( self::numbers( $db, $site_prefix ) ) ) );
	}

	/**
	 * @return array<string, int> By table: the number of its index.
	 */
	private static function numbers( Database $db, string $site_prefix ): array {
		$numbers = array();

		foreach ( self::all( $db, $site_prefix ) as $table ) {
			if ( preg_match( '/^(\d+)_/', substr( $table, strlen( $site_prefix . self::PREFIX ) ), $match ) ) {
				$numbers[ $table ] = (int) $match[1];
			}
		}

		return $numbers;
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
