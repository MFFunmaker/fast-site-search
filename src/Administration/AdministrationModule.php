<?php

namespace FastSiteSearch\Administration;

use FastSiteSearch\Administration\Infrastructure\CustomFields;
use FastSiteSearch\Administration\WordPress\FieldNames;
use FastSiteSearch\Administration\WordPress\SettingsPage;
use FastSiteSearch\Administration\WordPress\SettingsRoutes;
use FastSiteSearch\Administration\WordPress\SiteSettings;
use FastSiteSearch\Indexing\Application\Contracts\IndexManagement;
use FastSiteSearch\Indexing\IndexingModule;
use FastSiteSearch\Searching\Application\Contracts\SearchTuning;
use FastSiteSearch\Searching\SearchingModule;
use FastSiteSearch\Shared\Infrastructure\Database;

/**
 * The screen on which an owner sets their search: brings together what the other contexts let an owner do, and judges
 * which custom fields are worth searching.
 */
final readonly class AdministrationModule {

	public function __construct(
		private IndexingModule $indexing,
		private SearchingModule $searching,
	) {}

	public function boot( string $file ): void {
		$settings = fn ( ?IndexManagement $index = null, ?SearchTuning $tuning = null ) => new SiteSettings(
			$index ?? $this->indexing->management(),
			$tuning ?? $this->searching->tuning(),
			new FieldNames(),
		);

		if ( is_admin() ) {
			( new SettingsPage( $file, fn () => $settings() ) )->boot();
		}

		add_action(
			'rest_api_init',
			fn () => ( new SettingsRoutes(
				$settings,
				$this->indexing->management( ... ),
				$this->searching->tuning( ... ),
				fn () => new CustomFields( new Database( $GLOBALS['wpdb'] ), $GLOBALS['wpdb']->posts, $GLOBALS['wpdb']->postmeta ),
			) )->register()
		);
	}
}
