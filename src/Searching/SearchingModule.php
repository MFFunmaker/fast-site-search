<?php

namespace FastSiteSearch\Searching;

use FastSiteSearch\Indexing\IndexingModule;
use FastSiteSearch\Language\LanguageModule;
use FastSiteSearch\Searching\Application\Contracts\SearchTuning;
use FastSiteSearch\Searching\Application\CountPosts;
use FastSiteSearch\Searching\Application\FindContenders;
use FastSiteSearch\Searching\Application\PreviewSearch;
use FastSiteSearch\Searching\Application\SearchPosts;
use FastSiteSearch\Searching\Application\TuneSearch;
use FastSiteSearch\Searching\Infrastructure\IndexDictionary;
use FastSiteSearch\Searching\Infrastructure\IndexOccurrences;
use FastSiteSearch\Searching\Infrastructure\OptionTunings;
use FastSiteSearch\Searching\WordPress\SearchReplacement;
use FastSiteSearch\Searching\WordPress\SiteEngine;
use FastSiteSearch\Searching\WordPress\SiteSearch;
use FastSiteSearch\Searching\WordPress\SiteTuning;
use FastSiteSearch\Searching\WordPress\TablePressSearch;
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
