<?php

namespace FastSiteSearch;

use FastSiteSearch\Indexing\IndexingModule;
use FastSiteSearch\Language\LanguageModule;
use FastSiteSearch\Searching\SearchingModule;

/**
 * Builds each bounded context's module and boots it. This is the only place that knows every context.
 */
final readonly class Plugin {

	private IndexingModule $indexing;
	private SearchingModule $searching;

	public function __construct() {
		$language        = new LanguageModule();
		$this->indexing  = new IndexingModule( $language );
		$this->searching = new SearchingModule( $language, $this->indexing );
	}

	public function boot(): void {
		$this->indexing->boot();
		$this->searching->boot();
	}

	public function uninstall(): void {
		if ( ! is_multisite() ) {
			$this->indexing->installer()->uninstall();
			return;
		}

		$sites = array(
			'fields' => 'ids',
			'number' => 0,
		);

		foreach ( get_sites( $sites ) as $site_id ) {
			switch_to_blog( $site_id );
			$this->indexing->installer()->uninstall();
			restore_current_blog();
		}
	}
}
