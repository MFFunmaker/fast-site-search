<?php

namespace FastSiteSearch\Searching\WordPress;

use Closure;
use FastSiteSearch\Indexing\Application\Contracts\IndexReader;
use FastSiteSearch\Searching\Domain\Engine;
use WeakMap;
use WP_Query;

/**
 * Lets the index answer WordPress's searches.
 *
 * WP_Query still runs the query. Only its text conditions are replaced, by a join with the ranked posts, so everything
 * else about it stays: post types, categories, dates, permissions, paging and what other plugins add.
 */
final class SearchReplacement {

	/** @var WeakMap<WP_Query, string> The ranking of each search that is being run. */
	private WeakMap $rankings;

	/**
	 * @param Closure(string, Engine, list<string>): ?string $ranking Gives the query for the ranked posts.
	 * @param Closure(): IndexReader                         $index
	 */
	public function __construct(
		private readonly Closure $ranking,
		private readonly Closure $index,
		private readonly SiteEngine $engine,
	) {
		$this->rankings = new WeakMap();
	}

	public function boot(): void {
		add_filter( 'posts_search', $this->replace_conditions( ... ), 10, 2 );
		add_filter( 'posts_clauses', $this->join_ranking( ... ), 10, 2 );
	}

	private function replace_conditions( string $conditions, WP_Query $query ): string {
		$search = trim( (string) $query->get( 's' ) );

		if ( $search === '' || ! $this->answers( $query, $search ) ) {
			return $conditions;
		}

		$sql = ( $this->ranking )( $search, $this->engine->for( $query ), $this->post_types( $query ) );

		if ( $sql === null ) {
			return ' AND 1 = 0';
		}

		$this->rankings[ $query ] = $sql;

		// The index has no posts with a password. This covers one that got its password a moment ago.
		return " AND {$GLOBALS['wpdb']->posts}.post_password = ''";
	}

	/**
	 * @param array<string, string> $clauses
	 *
	 * @return array<string, string>
	 */
	private function join_ranking( array $clauses, WP_Query $query ): array {
		if ( ! isset( $this->rankings[ $query ] ) ) {
			return $clauses;
		}

		$posts            = $GLOBALS['wpdb']->posts;
		$clauses['join'] .= " INNER JOIN ( {$this->rankings[ $query ]} ) AS fast_site_search ON fast_site_search.post_id = $posts.ID";

		if ( in_array( $query->get( 'orderby' ), array( '', 'relevance' ), true ) ) {
			// The ID decides between posts that are alike, or one could be on two pages and another on none.
			$clauses['orderby'] = "fast_site_search.score DESC, $posts.post_date DESC, $posts.ID DESC";
		}

		unset( $this->rankings[ $query ] );

		return $clauses;
	}

	private function answers( WP_Query $query, string $search ): bool {
		$answers = ( $this->index )()->is_ready()
			// Ajax requests count as the admin but serve visitors too.
			&& ( ! is_admin() || wp_doing_ajax() )
			&& $this->has_all_posts_for( $query )
			&& ! $this->needs_exact_text( $query, $search );

		/**
		 * Filters whether the index answers a search. Otherwise WordPress does.
		 *
		 * @param bool     $answers Whether it does.
		 * @param WP_Query $query   The search.
		 */
		return (bool) apply_filters( 'fast_site_search_answers', $answers, $query );
	}

	/**
	 * The index has only published posts. The editor and the media library look for drafts and files as well.
	 */
	private function has_all_posts_for( WP_Query $query ): bool {
		return ! array_diff( array_filter( wp_parse_list( $query->get( 'post_status' ) ) ), array( 'publish' ) )
			&& ! array_diff( $this->post_types( $query ), ( $this->index )()->post_types() );
	}

	/**
	 * The index doesn't know which words are next to each other, so "quoted words" stay with WordPress. So do -excluded
	 * words, and the arguments with which code asks for one of WordPress's own ways to search.
	 */
	private function needs_exact_text( WP_Query $query, string $search ): bool {
		return $query->get( 'exact' ) || $query->get( 'sentence' ) || $query->get( 'search_columns' )
			|| preg_match( '/"[^"]+"|(?:^|\s)-\w/u', $search );
	}

	/**
	 * @return list<string> Empty when the search is not limited to some.
	 */
	private function post_types( WP_Query $query ): array {
		return array_values( array_diff( (array) $query->get( 'post_type' ), array( '', 'any' ) ) );
	}
}
