<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use Closure;
use FastSiteSearch\Indexing\Domain\Changes;
use FastSiteSearch\Indexing\Domain\Documents;
use FastSiteSearch\Indexing\Domain\Draft;
use FastSiteSearch\Indexing\Domain\Generation;
use FastSiteSearch\Indexing\Domain\Index;
use FastSiteSearch\Indexing\Domain\Storage;
use FastSiteSearch\Language\Domain\Stemmer;
use FastSiteSearch\Shared\Infrastructure\Database;
use FastSiteSearch\Shared\Infrastructure\Lock;
use wpdb;

/**
 * Keeps each index in tables of its own.
 */
final readonly class WpdbStorage implements Storage {

	/**
	 * @param Closure(string): Stemmer $stemmer Gives the one for a locale.
	 */
	public function __construct(
		private Database $db,
		private wpdb $wpdb,
		private Lock $lock,
		private Closure $stemmer,
	) {}

	public function create( Generation $generation ): void {
		$this->tables( $generation )->create();
	}

	public function has( Generation $generation ): bool {
		$wanted = array_values( get_object_vars( $this->tables( $generation ) ) );

		// Some servers write the names of all tables in lowercase.
		return ! array_diff( array_map( strtolower( ... ), $wanted ), array_map( strtolower( ... ), Tables::all( $this->db, $this->wpdb->prefix ) ) );
	}

	public function clean_up( array $kept ): void {
		Tables::drop_all( $this->db, $this->wpdb->prefix, array_map( fn ( Generation $generation ) => $generation->number, $kept ) );
	}

	public function changes( Generation $generation ): Changes {
		return new WpdbChanges( $this->db, $this->wpdb, $this->tables( $generation ), new SearchablePosts( $generation->blueprint->corpus ) );
	}

	public function documents( Generation $generation ): Documents {
		return new WpdbDocuments( $this->db, $this->wpdb, $generation->blueprint->corpus, new PostText( array_keys( $GLOBALS['shortcode_tags'] ?? array() ) ) );
	}

	public function index( Generation $generation ): Index {
		return new WpdbIndex( $this->db, $this->tables( $generation ), new IndexTransaction( $this->db, $this->lock ), ( $this->stemmer )( $generation->blueprint->locale ) );
	}

	public function draft( Generation $generation ): Draft {
		return new WpdbDraft( $this->db, $this->tables( $generation ), new IndexTransaction( $this->db, $this->lock ), ( $this->stemmer )( $generation->blueprint->locale ) );
	}

	private function tables( Generation $generation ): Tables {
		return new Tables( $this->db, $this->wpdb->prefix, $generation->number );
	}
}
