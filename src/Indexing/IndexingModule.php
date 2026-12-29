<?php

namespace FastSiteSearch\Indexing;

use FastSiteSearch\Core\Infrastructure\Database;
use FastSiteSearch\Core\Infrastructure\Lock;
use FastSiteSearch\Indexing\Application\Contracts\IndexReader;
use FastSiteSearch\Indexing\Application\IndexChanges;
use FastSiteSearch\Indexing\Domain\Changes;
use FastSiteSearch\Indexing\Domain\Index;
use FastSiteSearch\Indexing\Infrastructure\SearchablePosts;
use FastSiteSearch\Indexing\Infrastructure\Tables;
use FastSiteSearch\Indexing\Infrastructure\WpdbChanges;
use FastSiteSearch\Indexing\Infrastructure\WpdbDocuments;
use FastSiteSearch\Indexing\Infrastructure\WpdbIndex;
use FastSiteSearch\Indexing\Infrastructure\WpdbIndexReader;
use FastSiteSearch\Indexing\WordPress\ChangeWatcher;
use FastSiteSearch\Indexing\WordPress\IndexCommand;
use FastSiteSearch\Indexing\WordPress\Installer;
use FastSiteSearch\Indexing\WordPress\Worker;
use FastSiteSearch\Language\LanguageModule;

/**
 * Keeps the index equal to the site's published posts.
 *
 * Services are made when first needed and for the site that is current then, because a request may switch between the
 * sites of a network.
 */
final readonly class IndexingModule {

	public function __construct(
		private LanguageModule $language,
	) {}

	public function boot(): void {
		$worker = $this->worker();

		$worker->boot();
		$this->installer()->boot();
		( new ChangeWatcher( $this->changes( ... ), $this->searchable( ... ), $worker ) )->boot();

		if ( defined( 'WP_CLI' ) && \WP_CLI ) {
			\WP_CLI::add_command( 'fast-site-search', new IndexCommand( $this->changes( ... ), $this->tables( ... ), $this->database( ... ), $worker ) );
		}
	}

	public function installer(): Installer {
		return new Installer( $this->lock( ... ), $this->tables( ... ), $this->changes( ... ), $this->worker() );
	}

	/**
	 * What other contexts read the index with.
	 */
	public function reader(): IndexReader {
		return new WpdbIndexReader( $this->database(), $this->tables(), $this->searchable() );
	}

	private function worker(): Worker {
		return new Worker( $this->lock( ... ), $this->index_changes( ... ), $this->changes( ... ), $this->index( ... ) );
	}

	private function database(): Database {
		return new Database( $GLOBALS['wpdb'] );
	}

	private function tables(): Tables {
		return new Tables( $this->database(), $GLOBALS['wpdb']->prefix );
	}

	private function searchable(): SearchablePosts {
		return new SearchablePosts( $this->database(), $GLOBALS['wpdb'] );
	}

	private function lock(): Lock {
		return new Lock( $this->database(), DB_NAME . '.' . $GLOBALS['wpdb']->prefix . 'fast_site_search' );
	}

	private function index_changes(): IndexChanges {
		$documents = new WpdbDocuments( $this->database(), $GLOBALS['wpdb'], $this->searchable() );

		return new IndexChanges( $this->changes(), $documents, $this->index(), $this->language->tokenizer() );
	}

	private function index(): Index {
		return new WpdbIndex( $this->database(), $this->tables(), $this->language->stemmer() );
	}

	private function changes(): Changes {
		return new WpdbChanges( $this->database(), $this->tables(), $GLOBALS['wpdb'], $this->searchable() );
	}
}
