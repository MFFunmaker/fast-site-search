<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use Closure;
use Throwable;
use WP_Post;
use WP_Query;
use WPGraphQL\Data\Cursor\PostObjectCursor;

/**
 * A page of a search as WPGraphQL asks for it: not by its number, but as the posts after or before a certain one, the cursor.
 *
 * WPGraphQL writes that into the SQL as a condition, such as "older than the post of the cursor". This is right for all orders
 * that WordPress has. But the index puts the best posts first, and there other posts come next. So when the index answers, the
 * condition is taken out again, and the page is cut from the index's own order.
 */
final readonly class GraphQLPage {

	/**
	 * @param int|null $after           The post that the page comes after; null to start with the first one.
	 * @param int|null $before          The post that the page comes before; null to go on to the last one.
	 * @param bool     $is_from_the_end Whether it has the last posts of these. WPGraphQL then expects the last one first.
	 * @param bool     $is_lost         Whether one of the two posts was deleted, so that nobody knows where the page is.
	 * @param string   $condition       What WPGraphQL has written into the SQL for it.
	 */
	private function __construct(
		public ?int $after,
		public ?int $before,
		public bool $is_from_the_end,
		public bool $is_lost,
		private string $condition,
	) {}

	/**
	 * @param WP_Query $query One that WPGraphQL has made.
	 */
	public static function of( WP_Query $query ): self {
		$posts     = array();
		$is_lost   = false;
		$condition = '';

		foreach ( array( 'after', 'before' ) as $side ) {
			$post_id        = absint( $query->get( "graphql_{$side}_cursor" ) );
			$posts[ $side ] = $post_id ? $post_id : null;

			if ( $post_id ) {
				$is_lost    = $is_lost || ! get_post( $post_id );
				$condition .= ( new PostObjectCursor( $query->query_vars, $side ) )->get_where();
			}
		}

		return new self( $posts['after'], $posts['before'], $query->get( 'graphql_cursor_compare' ) === '>', $is_lost, $condition );
	}

	/**
	 * Whether it is just the start of all posts.
	 */
	public function is_first(): bool {
		return $this->after === null && $this->before === null && ! $this->is_from_the_end;
	}

	/**
	 * @param string $conditions Those of a query.
	 *
	 * @return string|null The same without this page's own, for all posts that the search finds. Null when another plugin has
	 *     changed them.
	 */
	public function conditions_for_all( string $conditions ): ?string {
		if ( $this->condition === '' ) {
			return $conditions;
		}

		$others = explode( $this->condition, $conditions );

		return count( $others ) === 2 ? implode( ' ', $others ) : null;
	}

	/**
	 * When WPGraphQL works out a page, it only gets to see the title of a post that only members may read.
	 *
	 * @param mixed                  $post Null, unless another plugin has chosen one.
	 * @param Closure(): ?SiteSearch $site
	 * @param Closure(): bool|null   $has_membership_protection
	 */
	public static function hide_text( mixed $post, int $post_id, PostObjectCursor $cursor, Closure $site, ?Closure $has_membership_protection ): mixed {
		if ( (int) $cursor->get_query_var( 'search_terms_count' ) < 2 || WordPressFallback::can_read_members_only() ) {
			return $post;
		}

		try {
			$current   = $site();
			$is_hidden = $current !== null ? $current->is_members_only( $post_id ) : ( $has_membership_protection !== null && $has_membership_protection() );
		} catch ( Throwable ) {
			// Fail closed when membership protection may be active and index state cannot be read.
			$is_hidden = $has_membership_protection === null || $has_membership_protection();
		}

		$post ??= get_post( $post_id );

		if ( $is_hidden && $post instanceof WP_Post ) {
			$post               = clone $post;
			$post->post_content = '';
			$post->post_excerpt = '';
		}

		return $post;
	}
}
