<?php

namespace FastSiteSearch\Indexing;

use FastSiteSearch\Indexing\Application\CheckIndex;
use FastSiteSearch\Indexing\Application\Contracts\IndexManagement;
use FastSiteSearch\Indexing\Application\Contracts\IndexReader;
use FastSiteSearch\Indexing\Application\DescribeIndex;
use FastSiteSearch\Indexing\Application\IndexChanges;
use FastSiteSearch\Indexing\Application\KeepIndex;
use FastSiteSearch\Indexing\Application\RebuildIndex;
use FastSiteSearch\Indexing\Application\SelectContent;
use FastSiteSearch\Indexing\Domain\Blueprint;
use FastSiteSearch\Indexing\Domain\IndexStates;
use FastSiteSearch\Indexing\Domain\Storage;
use FastSiteSearch\Indexing\Infrastructure\ChangeNotes;
use FastSiteSearch\Indexing\Infrastructure\OptionIndexStates;
use FastSiteSearch\Indexing\Infrastructure\OptionSelections;
use FastSiteSearch\Indexing\Infrastructure\Tables;
use FastSiteSearch\Indexing\Infrastructure\WordPressCorpus;
use FastSiteSearch\Indexing\Infrastructure\WpdbIndexReader;
use FastSiteSearch\Indexing\Infrastructure\WpdbStorage;
use FastSiteSearch\Indexing\WordPress\ChangeWatcher;
use FastSiteSearch\Indexing\WordPress\IndexCommand;
use FastSiteSearch\Indexing\WordPress\SiteIndex;
use FastSiteSearch\Indexing\WordPress\Worker;
use FastSiteSearch\Language\Domain\Stemmer;
use FastSiteSearch\Language\Domain\Tokenizer;
use FastSiteSearch\Language\LanguageModule;
use FastSiteSearch\Shared\Infrastructure\Cache;
use FastSiteSearch\Shared\Infrastructure\Database;
use FastSiteSearch\Shared\Infrastructure\DatabaseError;
use FastSiteSearch\Shared\Infrastructure\Lock;
use WeakMap;
use wpdb;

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

	/** @var array<string, WpdbIndexReader> Request-local readers keyed by site, generation, analysis, retention, and cache version. */
	private array $readers = array();

	/** @var WeakMap<wpdb, Database> One write wrapper per connection so locks and transactions share transaction state. */
	private WeakMap $write_databases;

	public function __construct(
		private readonly LanguageModule $language,
	) {
		$this->write_databases = new WeakMap();
	}

	public function boot(): void {
		$worker = $this->worker();

		$worker->boot();
		( new ChangeWatcher( $this->notes( ... ), $worker ) )->boot();

		// When a site is deleted from a network, WordPress drops the tables that it finds here.
		add_filter( 'wpmu_drop_tables', fn ( array $tables, int $site_id ) => array( ...$tables, ...Tables::all( $this->read_database(), $GLOBALS['wpdb']->get_blog_prefix( $site_id ) ) ), 10, 2 );

		if ( defined( 'WP_CLI' ) && \WP_CLI ) {
			\WP_CLI::add_command( 'fast-site-search', new IndexCommand( $this->describe_index( ... ), $worker ) );
		}
	}

	/**
	 * What other contexts read the current site's index with, or null as long as there is none.
	 *
	 * @param bool $retain_postings Keep loaded posting blobs in memory across repeated rankings (for previews).
	 */
	public function reader( bool $retain_postings = true ): ?IndexReader {
		$db   = $this->read_database();
		$live = ( new OptionIndexStates( $db, $GLOBALS['wpdb']->options ) )->current()->searchable();

		if ( ! $live || ! $this->matches_analysis( $live->blueprint ) ) {
			return null;
		}

		$prefix = (string) $GLOBALS['wpdb']->prefix;
		$key    = $prefix . ':' . $live->number . ':' . $live->blueprint->analysis . ':' . ( $retain_postings ? '1' : '0' ) . ':' . Cache::index_version();

		if ( isset( $this->readers[ $key ] ) ) {
			return $this->readers[ $key ];
		}

		if ( count( $this->readers ) >= 4 ) {
			array_shift( $this->readers );
		}

		$this->readers[ $key ] = new WpdbIndexReader( $db, new Tables( $db, $prefix, $live->number ), $live->blueprint, $retain_postings );

		return $this->readers[ $key ];
	}

	/**
	 * What the owner of the current site looks after its index with.
	 */
	public function management(): IndexManagement {
		$selections = new OptionSelections();

		return new SiteIndex( $this->describe_index( ... ), $this->reader( ... ), $selections, new SelectContent( $selections ), $this->worker() );
	}

	/**
	 * Prepares the current site for a time in which nobody watches its posts change.
	 */
	public function stop(): void {
		$this->worker()->unschedule();

		for ( $tries = 0; $tries < 3; $tries++ ) {
			try {
				$states = $this->states();
				$state  = $states->latest();

				$state->stop_watching();
				$states->save( $state );

				return;
			} catch ( DatabaseError $error ) {
				if ( $tries === 2 ) {
					throw $error;
				}
			}
		}
	}

	/**
	 * Leaves nothing behind on the current site.
	 */
	public function uninstall(): void {
		$this->worker()->unschedule();
		Tables::drop_all( $this->database(), $GLOBALS['wpdb']->prefix );
		array_map( delete_option( ... ), array( OptionIndexStates::OPTION, OptionSelections::OPTION, Worker::CHECKED_OPTION, self::LOCK_OPTION ) );
	}

	private function worker(): Worker {
		return new Worker(
			fn () => $this->lock(),
			function (): Blueprint {
				$locale = $this->language->site_locale();

				return new Blueprint( Tables::LAYOUT, $locale, $this->language->analysis( $locale )->signature(), ( new WordPressCorpus( ( new OptionSelections() )->current() ) )->current() );
			},
			fn () => new KeepIndex( $this->states(), $this->storage(), $this->tokenizer( ... ), 500 ),
			fn () => new CheckIndex( $this->states(), $this->storage() ),
			fn () => new RebuildIndex( $this->states(), $this->storage() ),
			$this->index_changes( ... ),
		);
	}

	private function describe_index(): DescribeIndex {
		$db = $this->read_database();

		return new DescribeIndex(
			new OptionIndexStates( $db, $GLOBALS['wpdb']->options ),
			new WpdbStorage( $db, $GLOBALS['wpdb'], $this->lock(), $this->stemmer( ... ) ),
		);
	}

	private function index_changes(): ?IndexChanges {
		$live = $this->states()->latest()->searchable();

		if ( ! $live || ! $this->matches_analysis( $live->blueprint ) ) {
			return null;
		}

		return new IndexChanges( $this->storage()->changes( $live ), $this->storage()->documents( $live ), $this->storage()->index( $live ), $this->tokenizer( $live->blueprint->locale ) );
	}

	private function matches_analysis( Blueprint $blueprint ): bool {
		return $blueprint->analysis === $this->language->analysis( $blueprint->locale )->signature();
	}

	private function tokenizer( string $locale ): Tokenizer {
		return $this->language->analysis( $locale )->tokenizer;
	}

	private function stemmer( string $locale ): Stemmer {
		return $this->language->analysis( $locale )->stemmer;
	}

	private function read_database(): Database {
		return new Database( $GLOBALS['wpdb'] );
	}

	private function database(): Database {
		$wpdb = $GLOBALS['wpdb'];

		return $this->write_databases[ $wpdb ] ??= Database::for_writing( $wpdb );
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
