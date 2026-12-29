<?php

namespace FastSiteSearch\Searching;

use FastSiteSearch\Indexing\IndexingModule;
use FastSiteSearch\Language\LanguageModule;
use FastSiteSearch\Searching\Application\SearchPosts;
use FastSiteSearch\Searching\Infrastructure\IndexDictionary;
use FastSiteSearch\Searching\Infrastructure\IndexOccurrences;
use FastSiteSearch\Searching\WordPress\SearchReplacement;
use FastSiteSearch\Searching\WordPress\SiteEngine;
use FastSiteSearch\Searching\WordPress\SiteSearch;
use FastSiteSearch\Shared\Infrastructure\Database;

/**
 * Answers searches from the index.
 */
final readonly class SearchingModule {

	public function __construct(
		private LanguageModule $language,
		private IndexingModule $indexing,
	) {}

	public function boot(): void {
		( new SearchReplacement( $this->site( ... ), fn () => new Database( $GLOBALS['wpdb'] ) ) )->boot();
	}

	/**
	 * @return SiteSearch|null Null as long as the current site has no index.
	 */
	private function site(): ?SiteSearch {
		$index = $this->indexing->reader();

		if ( ! $index ) {
			return null;
		}

		// A search has to be read by the same rules as the posts were, also right after the site's language has changed.
		$analysis = $this->language->analysis( $index->locale() );

		return new SiteSearch( $index, new SearchPosts( $analysis, new IndexDictionary( $index ), new IndexOccurrences( $index ) ), $analysis, new SiteEngine() );
	}
}
