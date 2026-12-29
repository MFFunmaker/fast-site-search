<?php

namespace FastSiteSearch\Indexing;

use FastSiteSearch\Indexing\Application\CheckIndex;
use FastSiteSearch\Indexing\Application\Contracts\IndexReader;
use FastSiteSearch\Indexing\Application\DescribeIndex;
use FastSiteSearch\Indexing\Application\IndexChanges;
use FastSiteSearch\Indexing\Application\KeepIndex;
use FastSiteSearch\Indexing\Application\RebuildIndex;
use FastSiteSearch\Indexing\Domain\Blueprint;
use FastSiteSearch\Indexing\Domain\IndexStates;
use FastSiteSearch\Indexing\Domain\Storage;
use FastSiteSearch\Indexing\Infrastructure\ChangeNotes;
use FastSiteSearch\Indexing\Infrastructure\OptionIndexStates;
use FastSiteSearch\Indexing\Infrastructure\Tables;
use FastSiteSearch\Indexing\Infrastructure\WordPressCorpus;
use FastSiteSearch\Indexing\Infrastructure\WpdbIndexReader;
use FastSiteSearch\Indexing\Infrastructure\WpdbStorage;
use FastSiteSearch\Indexing\WordPress\ChangeWatcher;
use FastSiteSearch\Indexing\WordPress\IndexCommand;
use FastSiteSearch\Indexing\WordPress\Worker;
use FastSiteSearch\Language\Domain\Stemmer;
use FastSiteSearch\Language\Domain\Tokenizer;
use FastSiteSearch\Language\LanguageModule;
use FastSiteSearch\Shared\Infrastructure\Database;
use FastSiteSearch\Shared\Infrastructure\Lock;

/**
 * Keeps an index of the posts that every visitor may read.
 *
 * Services are made when they are needed and for the site that is current then, because a request may switch between the
 * sites of a network.
 */
final class IndexingModule {

	private const string LOCK_OPTION = 'fast_site_search_lock';

	/** @var array<string, Lock> By site. Whoever writes to an index has to hold the same one as the worker. */
	private array $locks = array();

	public function __construct(
		private readonly LanguageModule $language,
	) {}

	public function boot(): void {
		$worker = $this->worker();

		$worker->boot();
		( new ChangeWatcher( $this->notes( ... ), $worker ) )->boot();

		// When a site is deleted from a network, WordPress drops the tables that it finds here.
		add_filter( 'wpmu_drop_tables', fn ( array $tables, int $site_id ) => array( ...$tables, ...Tables::all( $this->database(), $GLOBALS['wpdb']->get_blog_prefix( $site_id ) ) ), 10, 2 );

		if ( defined( 'WP_CLI' ) && \WP_CLI ) {
			\WP_CLI::add_command( 'fast-site-search', new IndexCommand( fn () => new DescribeIndex( $this->states(), $this->storage() ), $worker ) );
		}
	}

	/**
	 * What other contexts read the current site's index with, or null as long as there is none.
	 */
	public function reader(): ?IndexReader {
		$db   = new Database( $GLOBALS['wpdb'] );
		$live = ( new OptionIndexStates( $db, $GLOBALS['wpdb']->options ) )->current()->searchable();

		return ! $live ? null : new WpdbIndexReader( $db, new Tables( $db, $GLOBALS['wpdb']->prefix, $live->number ), $live->blueprint );
	}

	/**
	 * Prepares the current site for a time in which nobody watches its posts change.
	 */
	public function stop(): void {
		$states = $this->states();
		$state  = $states->latest();

		$this->worker()->unschedule();
		$state->stop_watching();
		$states->save( $state );
	}

	/**
	 * Leaves nothing behind on the current site.
	 */
	public function uninstall(): void {
		$this->worker()->unschedule();
		Tables::drop_all( $this->database(), $GLOBALS['wpdb']->prefix );
		array_map( delete_option( ... ), array( OptionIndexStates::OPTION, Worker::CHECKED_OPTION, self::LOCK_OPTION ) );
	}

	private function worker(): Worker {
		return new Worker(
			fn () => $this->lock(),
			fn () => new Blueprint( Tables::LAYOUT, $this->language->site_locale(), $this->language->analysis( $this->language->site_locale() )->signature(), ( new WordPressCorpus() )->current() ),
			fn () => new KeepIndex( $this->states(), $this->storage(), $this->tokenizer( ... ) ),
			fn () => new CheckIndex( $this->states(), $this->storage() ),
			fn () => new RebuildIndex( $this->states(), $this->storage() ),
			$this->index_changes( ... ),
		);
	}

	private function index_changes(): ?IndexChanges {
		$live = $this->states()->latest()->searchable();

		return $live ? new IndexChanges( $this->storage()->changes( $live ), $this->storage()->documents( $live ), $this->storage()->index( $live ), $this->tokenizer( $live->blueprint->locale ) ) : null;
	}

	private function tokenizer( string $locale ): Tokenizer {
		return $this->language->analysis( $locale )->tokenizer;
	}

	private function stemmer( string $locale ): Stemmer {
		return $this->language->analysis( $locale )->stemmer;
	}

	private function database(): Database {
		return Database::for_writing( $GLOBALS['wpdb'] );
	}

	private function lock(): Lock {
		$options = $GLOBALS['wpdb']->options;

		return $this->locks[ $options ] ??= new Lock( $this->database(), $options, self::LOCK_OPTION );
	}

	private function states(): IndexStates {
		return new OptionIndexStates( $this->database(), $GLOBALS['wpdb']->options );
	}

	private function storage(): Storage {
		return new WpdbStorage( $this->database(), $GLOBALS['wpdb'], $this->lock(), $this->stemmer( ... ) );
	}

	private function notes(): ChangeNotes {
		return new ChangeNotes( $this->database(), $GLOBALS['wpdb'], $this->states() );
	}
}
