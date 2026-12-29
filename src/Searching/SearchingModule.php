<?php

namespace FastSiteSearch\Searching;

use FastSiteSearch\Indexing\IndexingModule;
use FastSiteSearch\Language\LanguageModule;
use FastSiteSearch\Searching\Application\PlanSearch;
use FastSiteSearch\Searching\Domain\Engine;
use FastSiteSearch\Searching\Domain\Spelling;
use FastSiteSearch\Searching\Infrastructure\IndexDictionary;
use FastSiteSearch\Searching\Infrastructure\RankingSql;
use FastSiteSearch\Searching\WordPress\SearchReplacement;
use FastSiteSearch\Searching\WordPress\SiteEngine;

/**
 * Answers searches from the index.
 */
final readonly class SearchingModule {

	public function __construct(
		private LanguageModule $language,
		private IndexingModule $indexing,
	) {}

	public function boot(): void {
		( new SearchReplacement( $this->ranking( ... ), $this->indexing->reader( ... ), new SiteEngine() ) )->boot();
	}

	/**
	 * @param list<string> $post_types The types that are searched; any type when empty.
	 *
	 * @return string|null A query for post_id and score; null when nothing can match.
	 */
	private function ranking( string $search, Engine $engine, array $post_types ): ?string {
		$index       = $this->indexing->reader();
		$plan_search = new PlanSearch( $this->language->tokenizer(), $this->language->stemmer(), new IndexDictionary( $index ), new Spelling() );

		return ( new RankingSql( $index ) )->for( $plan_search( $search, $engine, $post_types ), $engine );
	}
}
