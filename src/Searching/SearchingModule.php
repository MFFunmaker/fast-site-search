<?php

namespace IkesFastSiteSearch\Searching;

use IkesFastSiteSearch\Indexing\IndexingModule;
use IkesFastSiteSearch\Language\LanguageModule;
use IkesFastSiteSearch\Searching\Application\Contracts\SearchTuning;
use IkesFastSiteSearch\Searching\Application\CountPosts;
use IkesFastSiteSearch\Searching\Application\FindContenders;
use IkesFastSiteSearch\Searching\Application\PreviewSearch;
use IkesFastSiteSearch\Searching\Application\SearchPosts;
use IkesFastSiteSearch\Searching\Application\TuneSearch;
use IkesFastSiteSearch\Searching\Infrastructure\IndexDictionary;
use IkesFastSiteSearch\Searching\Infrastructure\IndexOccurrences;
use IkesFastSiteSearch\Searching\Infrastructure\OptionTunings;
use IkesFastSiteSearch\Searching\WordPress\SearchReplacement;
use IkesFastSiteSearch\Searching\WordPress\SiteEngine;
use IkesFastSiteSearch\Searching\WordPress\SiteSearch;
use IkesFastSiteSearch\Searching\WordPress\SiteTuning;
use IkesFastSiteSearch\Searching\WordPress\TablePressSearch;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

/**
 * Answers searches from the index.
 */
final readonly class SearchingModule {

	public function __construct(
		private LanguageModule $language,
		private IndexingModule $indexing,
	) {}

	public function boot(): void {
		$tables = new TablePressSearch();

		$tables->boot();
		( new SearchReplacement( $this->site( ... ), fn () => new Database( $GLOBALS['wpdb'] ), $tables ) )->boot();
	}

	/**
	 * @return SiteSearch|null Null as long as the current site has no index.
	 */
	private function site(): ?SiteSearch {
		$index = $this->indexing->reader( retain_postings: false );

		if ( ! $index ) {
			return null;
		}

		// A search has to be read by the same rules as the posts were, also right after the site's language has changed.
		$analysis = $this->language->analysis( $index->locale() );

		return new SiteSearch( $index, new SearchPosts( $analysis, new IndexDictionary( $index ), new IndexOccurrences( $index ) ), $analysis, new SiteEngine( $this->tunings()->current() ) );
	}

	private function tunings(): OptionTunings {
		return new OptionTunings( array_column( $this->indexing->added_fields(), 'usual_weight', 'name' ) );
	}

	/**
	 * The settings of the current site's search.
	 */
	public function tuning(): SearchTuning {
		$tunings = $this->tunings();
		$ready   = null;
		$setup   = function () use ( &$ready ): array {
			if ( $ready !== null ) {
				return $ready;
			}

			$index = $this->indexing->reader();

			if ( ! $index ) {
				$ready = array( $this->language->analysis( $this->language->site_locale() ), null, null, array() );

				return $ready;
			}

			$analysis     = $this->language->analysis( $index->locale() );
			$dictionary   = new IndexDictionary( $index );
			$occurrences  = new IndexOccurrences( $index );
			$search_posts = new SearchPosts( $analysis, $dictionary, $occurrences );
			$ready        = array(
				$analysis,
				new PreviewSearch( $search_posts, new FindContenders( $search_posts ), $occurrences ),
				new CountPosts( $analysis, $dictionary, $occurrences ),
				$index->post_types(),
			);

			return $ready;
		};

		return new SiteTuning(
			$tunings,
			fn () => $setup()[0],
			fn () => new TuneSearch( $tunings, $setup()[0]->tokenizer ),
			fn () => $setup()[1],
			fn () => $setup()[2],
			fn () => $setup()[3],
		);
	}

	/**
	 * Leaves nothing behind on the current site.
	 */
	public function uninstall(): void {
		delete_option( OptionTunings::OPTION );
	}
}
