<?php

namespace FastSiteSearch\Searching\WordPress;

use Closure;
use FastSiteSearch\Searching\Infrastructure\PostOrder;
use FastSiteSearch\Searching\Infrastructure\QueryEligibility;
use FastSiteSearch\Shared\Infrastructure\Database;
use Throwable;
use WeakMap;
use WP_Query;

/**
 * Lets the index answer WordPress's searches.
 *
 * WP_Query first writes its SQL as always, and all other plugins change it as they like. Only then the conditions on the
 * words are taken out and answered from the index, for the posts that meet all the other conditions. Whenever something
 * is not as expected the SQL stays as it is, and WordPress answers.
 */
final class SearchReplacement {

	/** @var WeakMap<WP_Query, WordPressSearch> The searches that are being run. */
	private WeakMap $searches;

	/**
	 * @param Closure(): ?SiteSearch $site     The current site's index, if it has one.
	 * @param Closure(): Database    $database
	 */
	public function __construct(
		private readonly Closure $site,
		private readonly Closure $database,
	) {
		$this->searches = new WeakMap();
	}

	public function boot(): void {
		// These see what WordPress wrote, before any other plugin does.
		add_filter( 'posts_search', $this->remember_conditions( ... ), PHP_INT_MIN, 2 );
		add_filter( 'posts_search_orderby', $this->remember_order( ... ), PHP_INT_MIN, 2 );
		add_filter( 'posts_request', $this->remember_request( ... ), PHP_INT_MIN, 2 );

		// And this sees what all of them made of it.
		add_filter( 'posts_clauses_request', $this->replace( ... ), PHP_INT_MAX, 2 );

		add_filter( 'posts_pre_query', $this->give_page( ... ), 10, 2 );
		add_filter( 'found_posts_query', $this->give_total( ... ), 10, 2 );
	}

	private function remember_conditions( mixed $conditions, WP_Query $query ): mixed {
		unset( $this->searches[ $query ] );

		if ( is_string( $conditions ) && trim( $conditions ) !== '' ) {
			$this->searches[ $query ] = new WordPressSearch( $conditions );
		}

		return $conditions;
	}

	private function remember_order( mixed $order, WP_Query $query ): mixed {
		if ( isset( $this->searches[ $query ] ) ) {
			$this->searches[ $query ]->order = trim( (string) $order );
		}

		return $order;
	}

	private function remember_request( mixed $request, WP_Query $query ): mixed {
		if ( isset( $this->searches[ $query ] ) ) {
			$this->searches[ $query ]->request = (string) $request;
		}

		return $request;
	}

	/**
	 * @param array<string, string> $clauses
	 *
	 * @return array<string, string>
	 */
	private function replace( array $clauses, WP_Query $query ): array {
		$search = $this->searches[ $query ] ?? null;

		if ( ! $search ) {
			return $clauses;
		}

		try {
			return $this->answered( $clauses, $query, $search ) ?? $clauses;
		} catch ( Throwable $error ) {
			// Most likely the index was made anew at this very moment. WordPress still can answer.
			wp_trigger_error( __CLASS__, $error->getMessage(), E_USER_WARNING );
			unset( $this->searches[ $query ] );

			return $clauses;
		}
	}

	/**
	 * @param array<string, string> $clauses
	 *
	 * @return array<string, string>|null Null when WordPress has to answer.
	 */
	private function answered( array $clauses, WP_Query $query, WordPressSearch $search ): ?array {
		global $wpdb;

		$clauses += array_fill_keys( array( 'where', 'groupby', 'join', 'orderby', 'distinct', 'fields', 'limits' ), '' );
		$where    = explode( $search->conditions, $clauses['where'] );
		$site     = ( $this->site )();

		// Without these exact conditions another plugin has changed them, or this is not the search itself but the posts of
		// its comments. With other groups than single posts the results are not posts of the index.
		if ( ! $site || count( $where ) !== 2 || ! self::has_balanced_parens( $where[0] ) || ! in_array( trim( $clauses['groupby'] ), array( '', "$wpdb->posts.ID" ), true ) ) {
			return null;
		}

		$others      = implode( ' ', $where );
		$eligibility = new QueryEligibility(
			( $this->database )(),
			$wpdb->posts,
			$clauses['join'],
			$others,
			array( $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms )
		);

		if ( ! $this->answers( $query, $search, $site, $eligibility ) ) {
			return null;
		}

		$is_by_relevance = $search->order !== '' && str_starts_with( trim( $clauses['orderby'] ), $search->order );
		$is_usual        = trim( $clauses['distinct'] ) === '' && in_array( trim( $clauses['fields'] ), array( "$wpdb->posts.*", "$wpdb->posts.ID", "$wpdb->posts.ID, $wpdb->posts.post_parent" ), true );
		$limits          = self::limits( $clauses['limits'] );

		// An order can be by something that another plugin has added to the fields.
		if ( ! $limits || ( ! $is_by_relevance && ! $is_usual ) ) {
			$ranking = $site->all( $query, $search, $eligibility );

			return $ranking ? $this->limited_to( $ranking->posts(), $clauses, $where ) : null;
		}

		$order = $is_by_relevance ? null : new PostOrder( ( $this->database )(), $wpdb->posts, $clauses['join'], $others, $clauses['groupby'], $clauses['orderby'] );
		$found = $site->page( $query, $search, $eligibility, $limits[0], $limits[1], $order );

		if ( ! $found ) {
			return null;
		}

		[ $search->page, $search->total ] = $found;
		$search->has_limits               = trim( $clauses['limits'] ) !== '';

		$clauses = $this->only( $search->page, $clauses, $where );

		// When another plugin wants more than the posts, WordPress has to run the statement. Otherwise it need not, but this
		// still is what it would run, and the name under which it caches the posts. Under its own statement for the words it
		// would later take them for its own results.
		if ( ! $is_usual ) {
			if ( ! ( $this->database )()->accepts( $clauses['where'] . $clauses['orderby'] ) ) {
				$search->page  = null;
				$search->total = null;

				return null;
			}

			$search->page = null;
		}

		return $clauses;
	}

	/**
	 * @param array<string, string> $clauses
	 * @param array{string, string} $where   Around the conditions on the words.
	 * @param list<int>             $page    In their order.
	 *
	 * @return array<string, string>
	 */
	private function only( array $page, array $clauses, array $where ): array {
		$posts = $GLOBALS['wpdb']->posts;
		$ids   = implode( ',', $page );

		if ( ! $page ) {
			return array( 'where' => "$where[0] AND 1 = 0 $where[1]" ) + $clauses;
		}

		return array(
			'where'   => "$where[0] AND $posts.ID IN ($ids) AND $posts.post_password = '' $where[1]",
			'orderby' => "FIELD( $posts.ID, $ids )",
			'limits'  => $clauses['limits'] === '' ? '' : 'LIMIT 0, ' . count( $page ),
		) + $clauses;
	}

	/**
	 * Leaves the order and the page to WordPress.
	 *
	 * @param list<int>             $post_ids
	 * @param array<string, string> $clauses
	 * @param array{string, string} $where    Around the conditions on the words.
	 *
	 * @return array<string, string>|null Null when there are more posts than the database takes in one statement.
	 */
	private function limited_to( array $post_ids, array $clauses, array $where ): ?array {
		$posts = $GLOBALS['wpdb']->posts;
		$ids   = implode( ',', $post_ids );

		if ( ! ( $this->database )()->accepts( $ids ) ) {
			return null;
		}

		// Someone may have given a post a password a moment ago.
		$condition = $post_ids ? "AND $posts.ID IN ($ids) AND $posts.post_password = ''" : 'AND 1 = 0';

		return array( 'where' => "$where[0] $condition $where[1]" ) + $clauses;
	}

	private function answers( WP_Query $query, WordPressSearch $search, SiteSearch $site, QueryEligibility $eligibility ): bool {
		$answers = ! self::is_for_editors() && ! $search->needs_exact_text( $query ) && $site->covers( $query, $eligibility );

		/**
		 * Filters whether the index answers a search. Otherwise WordPress does.
		 *
		 * @param bool     $answers Whether it does.
		 * @param WP_Query $query   The search.
		 */
		return (bool) apply_filters( 'fast_site_search_answers', $answers, $query );
	}

	/**
	 * Who works on the site also looks for private posts and posts with a password, for example to link to them. Such
	 * requests come from a page of the admin. Those of visitors come from other pages, though WordPress counts their Ajax
	 * requests as the admin too.
	 */
	private static function is_for_editors(): bool {
		if ( wp_doing_ajax() || wp_is_serving_rest_request() ) {
			if ( ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
				return false;
			}

			$referer = (string) wp_get_raw_referer();
			$admin   = rtrim( admin_url(), '/' );

			if ( $referer === $admin || str_starts_with( $referer, "$admin/" ) ) {
				return true;
			}

			// When Referrer-Policy strips paths, the block editor still sends context=edit on REST requests.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check; capability already verified above.
			return wp_is_serving_rest_request() && ( $_GET['context'] ?? '' ) === 'edit';
		}

		return is_admin();
	}

	private static function has_balanced_parens( string $sql ): bool {
		$cleaned = (string) preg_replace( "/'(?:[^'\\\\]|\\\\.|'')*'/", '', $sql );
		$depth   = 0;

		for ( $i = 0, $end = strlen( $cleaned ); $i < $end; $i++ ) {
			if ( $cleaned[ $i ] === '(' ) {
				++$depth;
			} elseif ( $cleaned[ $i ] === ')' ) {
				--$depth;

				if ( $depth < 0 ) {
					return false;
				}
			}
		}

		return $depth === 0;
	}

	/**
	 * @return array{int, int|null}|null How many posts to skip and how many to show, or null when it is something else.
	 */
	private static function limits( string $sql ): ?array {
		if ( trim( $sql ) === '' ) {
			return array( 0, null );
		}

		return preg_match( '/^\s*LIMIT\s+(?:(\d+)\s*,\s*)?(\d+)\s*$/i', $sql, $found ) ? array( (int) $found[1], (int) $found[2] ) : null;
	}

	/**
	 * @param mixed $posts Null, unless another plugin has answered.
	 */
	private function give_page( mixed $posts, WP_Query $query ): mixed {
		$search = $this->searches[ $query ] ?? null;

		// If another plugin has changed the statement, it expects WordPress to run it.
		if ( $posts !== null || ! $search || $search->page === null || $search->request !== $query->request ) {
			if ( $search && ( $posts !== null || $search->request !== $query->request ) ) {
				$search->total = null;
			}

			return $posts;
		}

		$fields = $query->get( 'fields' );
		$limit  = (int) $query->get( 'posts_per_page' );

		if ( $fields === 'ids' ) {
			return $search->page;
		}

		_prime_post_caches( $search->page, $fields !== 'id=>parent' && $query->get( 'update_post_term_cache' ), $fields !== 'id=>parent' && $query->get( 'update_post_meta_cache' ) );
		$found = array_values( array_filter( array_map( get_post( ... ), $search->page ) ) );

		if ( $fields === 'id=>parent' ) {
			return array_map(
				fn ( $post ) => (object) array(
					'ID'          => $post->ID,
					'post_parent' => $post->post_parent,
				),
				$found
			);
		}

		if ( ! $query->get( 'no_found_rows' ) && $found ) {
			/** This filter is documented in wp-includes/class-wp-query.php */
			$query->found_posts   = max( 0, (int) apply_filters_ref_array( 'found_posts', array( $search->total, &$query ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress leaves this to whoever gives the posts.
			$query->max_num_pages = $search->has_limits && $limit > 0 && ! $query->get( 'nopaging' ) ? (int) ceil( $query->found_posts / $limit ) : 0;
		}

		return $found;
	}

	private function give_total( mixed $sql, WP_Query $query ): mixed {
		$search = $this->searches[ $query ] ?? null;

		if ( ! $search || $search->total === null || $search->request !== $query->request || $query->get( 'suppress_filters' ) ) {
			return $sql;
		}

		$total         = $search->total;
		$search->total = null;

		return "SELECT $total";
	}
}
