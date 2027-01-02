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

	/** In a network with more sites than this, only the current one hears at once that another plugin has changed. */
	private const int MOST_SITES = 500;

	private IndexingModule $indexing;
	private SearchingModule $searching;
	private AdministrationModule $administration;

	public function __construct() {
		$language             = new LanguageModule();
		$this->indexing       = new IndexingModule( $language );
		$this->searching      = new SearchingModule( $language, $this->indexing );
		$this->administration = new AdministrationModule( $language, $this->indexing, $this->searching );
	}

	public function boot( string $file ): void {
		$this->indexing->boot();
		$this->searching->boot();
		$this->administration->boot( $file );

		// While the plugin is off nobody notes what changes. The index is stopped at both ends, because WordPress doesn't
		// always tell a plugin that it is turned off.
		$stop = function ( bool $is_network_wide = false ): void {
			if ( $is_network_wide && is_multisite() ) {
				// There may be others, each with its own plugins.
				$this->on_sites( $this->indexing->stop( ... ), array( 'network_id' => get_current_network_id() ) );
			} else {
				$this->indexing->stop();
			}
		};

		register_activation_hook( $file, $stop );
		register_deactivation_hook( $file, $stop );

		// Another plugin may bring something to index, or take it away. The new index is made in a request that has it loaded.
		$look_soon = function ( string $plugin, bool $is_network_wide = false ) use ( $file ): void {
			if ( $plugin !== plugin_basename( $file ) ) {
				$this->look_soon( $file, $is_network_wide );
			}
		};

		add_action( 'activated_plugin', $look_soon, 10, 2 );
		add_action( 'deactivated_plugin', $look_soon, 10, 2 );
		add_action( 'switch_theme', fn () => $this->indexing->look_soon() );
		// All sites of a network have the same files.
		add_action( 'upgrader_process_complete', fn () => $this->look_soon( $file, true ) );
	}

	public function uninstall(): void {
		$uninstall = function (): void {
			$this->indexing->uninstall();
			$this->searching->uninstall();
		};

		if ( is_multisite() ) {
			$this->on_sites( $uninstall );
		} else {
			$uninstall();
		}
	}

	/**
	 * @param bool $everywhere Whether it is about all sites of the network.
	 */
	private function look_soon( string $file, bool $everywhere ): void {
		// The others find nearly everything themselves within the hour.
		if ( ! $everywhere || ! is_multisite() || get_blog_count() > self::MOST_SITES ) {
			$this->indexing->look_soon();
			return;
		}

		$plugin     = plugin_basename( $file );
		$is_for_all = isset( get_site_option( 'active_sitewide_plugins', array() )[ $plugin ] );

		$this->on_sites(
			function () use ( $plugin, $is_for_all ): void {
				if ( $is_for_all || in_array( $plugin, (array) get_option( 'active_plugins', array() ), true ) ) {
					$this->indexing->look_soon();
				}
			},
			array( 'network_id' => get_current_network_id() )
		);
	}

	/**
	 * @param Closure(): void      $work
	 * @param array<string, mixed> $which Of all sites, as get_sites() takes it.
	 */
	private function on_sites( Closure $work, array $which = array() ): void {
		$offset = 0;

		do {
			$sites = get_sites(
				$which + array(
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
