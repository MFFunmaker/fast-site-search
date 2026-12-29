<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use FastSiteSearch\Core\Infrastructure\Database;

/**
 * The index's tables on the current site. docs/DESIGN.md explains their shape.
 */
final readonly class Tables {

	/** Raise it with every change to the tables: sites with another version make them again and rebuild the index. */
	public const string VERSION = '1';

	/** Autoloaded, so checking it costs no query. */
	public const string VERSION_OPTION = 'fast_site_search_tables';

	/** Set once the first build is complete. Until then WordPress's own search answers. */
	public const string READY_OPTION = 'fast_site_search_ready';

	public string $terms;
	public string $trigrams;
	public string $fields;
	public string $entries;
	public string $postings;
	public string $changes;

	public function __construct(
		private Database $db,
		string $site_prefix,
	) {
		$prefix = $site_prefix . 'fast_site_search_';

		$this->terms    = $prefix . 'terms';
		$this->trigrams = $prefix . 'trigrams';
		$this->fields   = $prefix . 'fields';
		$this->entries  = $prefix . 'entries';
		$this->postings = $prefix . 'postings';
		$this->changes  = $prefix . 'changes';
	}

	public function create(): void {
		$text   = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin';
		$tables = array(
			// In how many posts the term is: exact after a build, then only counted again now and then.
			$this->terms    => 'id INT UNSIGNED NOT NULL AUTO_INCREMENT,
				term VARCHAR(64) NOT NULL,
				stem VARCHAR(64) NOT NULL,
				posts INT UNSIGNED NOT NULL DEFAULT 1,
				PRIMARY KEY (id),
				UNIQUE KEY term (term),
				KEY stem (stem)',
			// The length is the term's, so terms of another length than the misspelled word are never read.
			$this->trigrams => 'trigram VARCHAR(3) NOT NULL,
				length TINYINT UNSIGNED NOT NULL,
				term_id INT UNSIGNED NOT NULL,
				PRIMARY KEY (trigram, length, term_id)',
			// In how many posts the field has text, and how many terms that is in all.
			$this->fields   => 'id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(191) NOT NULL,
				posts INT NOT NULL DEFAULT 0,
				length BIGINT NOT NULL DEFAULT 0,
				PRIMARY KEY (id),
				UNIQUE KEY name (name)',
			$this->entries  => 'post_id BIGINT UNSIGNED NOT NULL,
				post_type VARCHAR(20) NOT NULL,
				PRIMARY KEY (post_id)',
			// The field's length is on every row, so ranking reads nothing else.
			$this->postings => 'term_id INT UNSIGNED NOT NULL,
				post_id BIGINT UNSIGNED NOT NULL,
				field_id SMALLINT UNSIGNED NOT NULL,
				frequency SMALLINT UNSIGNED NOT NULL,
				length SMALLINT UNSIGNED NOT NULL,
				PRIMARY KEY (term_id, post_id, field_id),
				KEY post_id (post_id)',
			$this->changes  => 'post_id BIGINT UNSIGNED NOT NULL,
				revision INT UNSIGNED NOT NULL DEFAULT 1,
				failure VARCHAR(191) NULL,
				PRIMARY KEY (post_id)',
		);

		foreach ( $tables as $name => $columns ) {
			$this->db->run( "CREATE TABLE IF NOT EXISTS $name ( $columns ) $text" );
		}
	}

	public function drop(): void {
		foreach ( array( $this->terms, $this->trigrams, $this->fields, $this->entries, $this->postings, $this->changes ) as $name ) {
			$this->db->run( "DROP TABLE IF EXISTS $name" );
		}
	}
}
