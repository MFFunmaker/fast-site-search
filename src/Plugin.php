<?php

namespace IkesFastSiteSearch;

use Closure;
use IkesFastSiteSearch\Administration\AdministrationModule;
use IkesFastSiteSearch\Indexing\IndexingModule;
use IkesFastSiteSearch\Language\LanguageModule;
use IkesFastSiteSearch\Searching\SearchingModule;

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

		// Another plugin may bring something to index, or take it away. The new index is made in a request that has it loaded.
		$look_soon = function ( string $plugin ) use ( $file ): void {
			if ( $plugin !== plugin_basename( $file ) ) {
				$this->indexing->look_soon();
			}
		};

		add_action( 'activated_plugin', $look_soon );
		add_action( 'deactivated_plugin', $look_soon );
		add_action( 'switch_theme', fn () => $this->indexing->look_soon() );
		add_action( 'upgrader_process_complete', fn () => $this->indexing->look_soon() );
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
