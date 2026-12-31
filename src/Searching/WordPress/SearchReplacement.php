<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use Closure;
use IkesFastSiteSearch\Searching\Infrastructure\PostOrder;
use IkesFastSiteSearch\Searching\Infrastructure\QueryEligibility;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use Throwable;
use WeakMap;
use WP_Post;
use WP_Query;
use WPGraphQL\Data\Cursor\PostObjectCursor;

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
	 * @param TablePressSearch       $tables   What is missing in the searches that WordPress answers.
	 */
	public function __construct(
		private readonly Closure $site,
		private readonly Closure $database,
		private readonly TablePressSearch $tables,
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
		add_filter( 'comment_feed_where', $this->limit_comments( ... ), PHP_INT_MAX, 2 );

		add_filter( 'posts_pre_query', $this->give_page( ... ), 10, 2 );
		add_filter( 'found_posts_query', $this->give_total( ... ), 10, 2 );
		add_filter( 'graphql_pre_post_cursor_node', $this->hide_text( ... ), PHP_INT_MAX, 3 );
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
			$graphql = isset( $query->query_vars['graphql_cursor_compare'] ) ? GraphQLPage::of( $query ) : null;

			// Nobody knows any more where the page is. WPGraphQL would start again from the first post, and whoever asks for page
			// after page would never come to an end.
			$answered = $graphql?->is_lost ? array( 'where' => ' AND 1 = 0' ) + $clauses : $this->answered( $clauses, $query, $search, $graphql );
		} catch ( Throwable $error ) {
			// Most likely the index was made anew at this very moment. WordPress still can answer.
			wp_trigger_error( __CLASS__, $error->getMessage(), E_USER_WARNING );
			unset( $this->searches[ $query ] );
			$answered = null;
		}

		return $answered ?? $this->tables->searched( $this->left_to_wordpress( $clauses, $query, $search ) );
	}

	/**
	 * WordPress itself finds the posts whose comments are in the feed of a search. Those of a single post it finds by the
	 * number of the post.
	 */
	private function limit_comments( mixed $where, WP_Query $query ): mixed {
		$search = $this->searches[ $query ] ?? null;

		if ( ! $search || ! is_string( $where ) || $query->is_singular ) {
			return $where;
		}

		// Here WordPress has the word WHERE in it.
		$conditions = (string) preg_replace( '/^\s*WHERE\b/i', ' AND', $where );
		$limited    = $this->left_to_wordpress( array( 'where' => $conditions ), $query, $search )['where'];

		return $limited === $conditions ? $where : "WHERE 1 = 1 $limited";
	}

	/**
	 * When WPGraphQL works out a page, it only gets to see the title of a post that only members may read.
	 *
	 * @param mixed $post Null, unless another plugin has chosen one.
	 */
	private function hide_text( mixed $post, int $post_id, PostObjectCursor $cursor ): mixed {
		if ( (int) $cursor->get_query_var( 'search_terms_count' ) < 2 || self::is_for_editors() ) {
			return $post;
		}

		try {
			$is_hidden = ( $this->site )()?->is_members_only( $post_id );
		} catch ( Throwable ) {
			// Until there is an index again, nobody knows whether it is one of these.
			return $post;
		}

		$post ??= get_post( $post_id );

		if ( $is_hidden && $post instanceof WP_Post ) {
			$post               = clone $post;
			$post->post_content = '';
			$post->post_excerpt = '';
		}

		return $post;
	}

	/**
	 * @param array<string, string> $clauses
	 *
	 * @return array<string, string>|null Null when WordPress has to answer.
	 */
	private function answered( array $clauses, WP_Query $query, WordPressSearch $search, ?GraphQLPage $graphql ): ?array {
		global $wpdb;

		$clauses += array_fill_keys( array( 'where', 'groupby', 'join', 'orderby', 'distinct', 'fields', 'limits' ), '' );
		$where    = explode( $search->conditions, $clauses['where'] );
		$site     = ( $this->site )();

		// Without these exact conditions another plugin has changed them, or this is not the search itself but the posts of
		// its comments. With other groups than single posts the results are not posts of the index.
		if ( ! $site || count( $where ) !== 2 || ! self::has_balanced_parens( $where[0] ) || ! in_array( trim( $clauses['groupby'] ), array( '', "$wpdb->posts.ID" ), true ) ) {
			return null;
		}

		$others  = implode( ' ', $where );
		$for_all = $graphql ? $graphql->conditions_for_all( $others ) : $others;

		if ( $for_all === null ) {
			return null;
		}

		$eligibility = new QueryEligibility(
			( $this->database )(),
			$wpdb->posts,
			$clauses['join'],
			$for_all,
			array( $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms )
		);

		if ( ! $this->answers( $query, $search, $site, $eligibility ) ) {
			return null;
		}

		// WPGraphQL turns the order round to go backwards.
		$relevance       = $graphql ? (string) preg_replace( '/ DESC$/', '', $search->order ) : $search->order;
		$is_by_relevance = $relevance !== '' && str_starts_with( trim( $clauses['orderby'] ), $relevance );
		$is_usual        = trim( $clauses['distinct'] ) === '' && in_array( trim( $clauses['fields'] ), array( "$wpdb->posts.*", "$wpdb->posts.ID", "$wpdb->posts.ID, $wpdb->posts.post_parent" ), true );
		$limits          = self::limits( $clauses['limits'] );

		// An order can be by something that another plugin has added to the fields.
		if ( ! $limits || ( ! $is_by_relevance && ! $is_usual ) ) {
			$ranking = $site->all( $query, $search, $eligibility );

			return $ranking ? $this->limited_to( $ranking->posts(), $clauses, $where ) : null;
		}

		$order = $is_by_relevance ? null : new PostOrder( ( $this->database )(), $wpdb->posts, $clauses['join'], $others, $clauses['groupby'], $clauses['orderby'] );
		$found = $site->page( $query, $search, $eligibility, $limits[0], $limits[1], $order, $graphql );

		if ( ! $found ) {
			return null;
		}

		[ $search->page, $search->total ] = $found;
		$search->has_limits               = trim( $clauses['limits'] ) !== '';

		$clauses = $this->only( $search->page, $clauses, $graphql ? array( $for_all, '' ) : $where );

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
	 * WordPress looks into every text, also of posts that only members may read. Visitors would learn what is in one from
	 * finding the post, from not finding it when they leave a word out, and from its place in the order. So WordPress only gets
	 * to see its title.
	 *
	 * It also looks at all types of posts, though the owner may have left some out of what visitors can find.
	 *
	 * @param array<string, string> $clauses Of a statement that WordPress answers.
	 *
	 * @return array<string, string>
	 */
	private function left_to_wordpress( array $clauses, WP_Query $query, WordPressSearch $search ): array {
		$posts = $GLOBALS['wpdb']->posts;

		try {
			$site = self::is_for_editors() ? null : ( $this->site )();
			$ids  = implode( ',', $site?->members_only() ?? array() );

			if ( $ids !== '' ) {
				$limited = $search->on_titles( $clauses, "$posts.ID IN ($ids)" );
				// If these are too many for one statement, WordPress only gets to see the titles of all posts.
				$clauses = ( $this->database )()->accepts( implode( $limited ) ) ? $limited : $search->on_titles( $clauses, '1 = 1' );
			}
		} catch ( Throwable ) {
			// Until there is an index again, nobody knows which posts these are.
			return $clauses;
		}

		// Media are never in the index, and only found by a query that asks for them.
		$types = array_diff( $site?->left_out_types( $query ) ?? array(), array( 'attachment' ) );

		if ( $types ) {
			$clauses['where'] = ' AND ( 1 = 1 ' . ( $clauses['where'] ?? '' ) . " ) AND $posts.post_type NOT IN ('" . implode( "','", array_map( esc_sql( ... ), $types ) ) . "')";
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
			// WooCommerce asks for no order and takes the statement for its filters. To sort by a list of 50,000 products takes seconds.
			'orderby' => trim( $clauses['orderby'] ) === '' ? '' : "FIELD( $posts.ID, $ids )",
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
		return (bool) apply_filters( 'ikes_fast_site_search_answers', $answers, $query );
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
			return wp_is_serving_rest_request() && sanitize_key( wp_unslash( $_GET['context'] ?? '' ) ) === 'edit';
		}

		// Anybody can call an address of the admin, and other plugins may search there before WordPress asks who it is, or in
		// admin-post.php, where it never does.
		return is_admin() && current_user_can( 'edit_posts' );
	}

	private static function has_balanced_parens( string $sql ): bool {
		$cleaned = (string) preg_replace( "/'(?:[^'\\\\]++|\\\\.|'')*+'/", '', $sql );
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

		// More than any site has posts, but few enough to add something to them.
		$number = fn ( string $digits ) => min( (int) $digits, PHP_INT_MAX >> 2 );

		return preg_match( '/^\s*LIMIT\s+(?:(\d+)\s*,\s*)?(\d+)\s*$/i', $sql, $found ) ? array( $number( $found[1] ), $number( $found[2] ) ) : null;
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
