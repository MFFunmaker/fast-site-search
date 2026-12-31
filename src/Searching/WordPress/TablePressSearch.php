<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use TablePress;

/**
 * TablePress looks for the words of a search in all of its tables, and changes the search when it finds one. The index has
 * the text of the tables already, so this is only done when WordPress answers.
 */
final class TablePressSearch {

	private bool $is_postponed = false;

	public function boot(): void {
		add_filter( 'tablepress_wp_search_integration', $this->postpone( ... ), PHP_INT_MAX );
	}

	/**
	 * @param array<string, string> $clauses Of a search that WordPress answers.
	 *
	 * @return array<string, string> The same, after TablePress has looked for its words.
	 */
	public function searched( array $clauses ): array {
		if ( $this->is_postponed && isset( TablePress::$controller, $clauses['where'] ) ) {
			$clauses['where'] = TablePress::$controller->posts_search_filter( $clauses['where'] );
		}

		return $clauses;
	}

	/**
	 * @param mixed $is_wanted False when somebody else has turned it off.
	 */
	private function postpone( mixed $is_wanted ): bool {
		// Before version 2, TablePress is never there in WP-Cron and doesn't ask, so the index has no text of its tables.
		$this->is_postponed = $is_wanted && did_filter( 'tablepress_exit_early' ) && method_exists( 'TablePress_Frontend_Controller', 'posts_search_filter' );

		return $is_wanted && ! $this->is_postponed;
	}
}
