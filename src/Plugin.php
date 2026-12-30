<?php

namespace FastSiteSearch;

use Closure;
use FastSiteSearch\Administration\AdministrationModule;
use FastSiteSearch\Indexing\IndexingModule;
use FastSiteSearch\Language\LanguageModule;
use FastSiteSearch\Searching\SearchingModule;

/**
 * Builds each bounded context's module and boots it. This is the only place that knows every context.
 */
final readonly class Plugin {

	private IndexingModule $indexing;
	private SearchingModule $searching;
	private AdministrationModule $administration;

	public function __construct() {
		$language             = new LanguageModule();
		$this->indexing       = new IndexingModule( $language );
		$this->searching      = new SearchingModule( $language, $this->indexing );
		$this->administration = new AdministrationModule( $this->indexing, $this->searching );
	}

	public function boot( string $file ): void {
		$this->indexing->boot();
		$this->searching->boot();
		$this->administration->boot( $file );

		// While the plugin is off nobody notes what changes. The index is stopped at both ends, because WordPress doesn't
		// always tell a plugin that it is turned off.
		$stop = fn ( bool $is_network_wide = false ) => $this->on_sites( $this->indexing->stop( ... ), $is_network_wide );

		register_activation_hook( $file, $stop );
		register_deactivation_hook( $file, $stop );
	}

	public function uninstall(): void {
		$this->on_sites(
			function (): void {
				$this->indexing->uninstall();
				$this->searching->uninstall();
			},
			true
		);
	}

	/**
	 * @param Closure(): void $work
	 * @param bool            $everywhere Whether to do it on all sites of a network, or only on the current site.
	 */
	private function on_sites( Closure $work, bool $everywhere ): void {
		if ( ! is_multisite() || ! $everywhere ) {
			$work();
			return;
		}

		$offset = 0;

		do {
			$sites = get_sites(
				array(
					'fields'  => 'ids',
					'number'  => 100,
					'offset'  => $offset,
					'orderby' => 'id',
				)
			);

			foreach ( $sites as $site_id ) {
				switch_to_blog( $site_id );

				try {
					$work();
				} finally {
					restore_current_blog();
				}
			}

			$offset += 100;
		} while ( $sites );
	}
}
