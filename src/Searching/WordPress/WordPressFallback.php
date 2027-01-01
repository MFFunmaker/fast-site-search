<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use Closure;
use IkesFastSiteSearch\Searching\Infrastructure\PostsLeftOut;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use Throwable;
use WP_Query;

/**
 * Protects members-only posts and leaves out what the owner has left out whenever WordPress answers a search itself
 * (including exact phrases, negated words, comment search feeds, and fallback on index errors).
 */
final readonly class WordPressFallback {

	/**
	 * @param Closure(): ?SiteSearch $site                      The current site's index, if it has one.
	 * @param Closure(): Database    $database
	 * @param Closure(): PostsLeftOut $left_out                 What the owner has left out of the current site's search.
	 * @param Closure(): bool|null   $has_membership_protection Whether membership protection is active on this site.
	 */
	public function __construct(
		private Closure $site,
		private Closure $database,
		private Closure $left_out,
		private ?Closure $has_membership_protection = null,
	) {}

	/**
	 * WordPress looks into every text, also of posts that only members may read. Visitors would learn what is in one from
	 * finding the post, from not finding it when they leave a word out, and from its place in the order. So WordPress only gets
	 * to see its title.
	 *
	 * It also looks at all posts, though the owner or another plugin may have left some out of what visitors can find.
	 *
	 * @param array<string, string> $clauses Of a statement that WordPress answers.
	 * @param WordPressSearch|null  $search  Null when somebody searches for nothing. Then there are no words that could tell something.
	 *
	 * @return array<string, string>
	 */
	public function apply( array $clauses, WP_Query $query, ?WordPressSearch $search ): array {
		$posts = $GLOBALS['wpdb']->posts;
		$site  = null;

		try {
			$site = ( $this->site )();
		} catch ( Throwable ) {
			$site = null;
		}

		if ( $search && ! self::can_read_members_only() ) {
			try {
				if ( $site !== null ) {
					$ids = implode( ',', $site->members_only() );

					if ( $ids !== '' ) {
						$limited = $search->on_titles( $clauses, "$posts.ID IN ($ids)" );
						// If these are too many for one statement, WordPress only gets to see the titles of all posts.
						$clauses = ( $this->database )()->accepts( implode( $limited ) ) ? $limited : $search->on_titles( $clauses, '1 = 1' );
					}
				} elseif ( $this->has_membership_protection !== null && ( $this->has_membership_protection )() ) {
					// Fail closed when membership protection is active but no searchable index exists yet.
					$clauses = $search->on_titles( $clauses, '1 = 1' );
				}
			} catch ( Throwable ) {
				// Fail closed to titles only if reading members-only IDs fails.
				$clauses = $search->on_titles( $clauses, '1 = 1' );
			}
		}

		// WordPress leaves posts with a password out only for visitors who aren't logged in, unless code asks for these posts.
		// Contributors and Authors (edit_posts only) must not search other users' password-protected posts without elevated rights.
		if ( $search && is_user_logged_in() && ! self::can_read_members_only() && ! isset( $query->query_vars['has_password'] ) && empty( $query->query_vars['post_password'] ) ) {
			$clauses['where'] = ' AND ( 1 = 1 ' . ( $clauses['where'] ?? '' ) . " ) AND $posts.post_password = ''";
		}

		$left_out = self::is_for_editors() || self::is_for_known_app( $search ) ? '' : $this->left_out( $query, $site, $search );

		if ( $left_out !== '' ) {
			$clauses['where'] = ' AND ( 1 = 1 ' . ( $clauses['where'] ?? '' ) . " )$left_out";
		}

		return $clauses;
	}

	/**
	 * @return string What the statement needs so that it gives none of the posts that nobody should find. Empty when all may be
	 *     found.
	 */
	private function left_out( WP_Query $query, ?SiteSearch $site, ?WordPressSearch $search ): string {
		$posts      = $GLOBALS['wpdb']->posts;
		$conditions = '';

		if ( $site !== null ) {
			// Media are never in the index, and only found by a query that asks for them.
			$types      = array_diff( $site->left_out_types( $query ), array( 'attachment' ) );
			$conditions = $types ? " AND $posts.post_type NOT IN ('" . implode( "','", array_map( esc_sql( ... ), $types ) ) . "')" : '';
		}

		try {
			$kept_out    = $search?->is_for_wordpress ? null : $site?->kept_out();
			$conditions .= $kept_out === null ? '' : " AND $posts.ID NOT IN ( $kept_out )";
			$by_owner    = ( $this->left_out )()->condition();
			// It is only long for a category with thousands of others below it. Some hosts would throw the whole search away.
			$conditions .= ( $this->database )()->accepts( $by_owner ) ? $by_owner : '';
		} catch ( Throwable $error ) {
			wp_trigger_error( __CLASS__, $error->getMessage(), E_USER_WARNING );
		}

		return $conditions;
	}

	/**
	 * Masks members-only post bodies when WordPress builds the WHERE clause of a search's comment feed.
	 */
	public function limit_comments( mixed $where, WP_Query $query, ?WordPressSearch $search ): mixed {
		if ( ! is_string( $where ) || $query->is_singular ) {
			return $where;
		}

		// Here WordPress has the word WHERE in it.
		$conditions = (string) preg_replace( '/^\s*WHERE\b/i', ' AND', $where );
		$limited    = $this->apply( array( 'where' => $conditions ), $query, $search )['where'];

		return $limited === $conditions ? $where : "WHERE 1 = 1 $limited";
	}

	/**
	 * Who works on the site also looks for private posts and posts with a password, for example to link to them. Such
	 * requests come from a page of the admin, or from an app that manages the site and names no page. All others come from a
	 * page of the site, for example for results while somebody types, though WordPress counts Ajax requests as the admin too.
	 * There who works on the site finds what visitors find.
	 */
	public static function is_for_editors(): bool {
		if ( wp_doing_ajax() || wp_is_serving_rest_request() ) {
			if ( ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
				return false;
			}

			$referer = (string) wp_get_raw_referer();
			$admin   = rtrim( admin_url(), '/' );

			if ( $referer === '' || $referer === $admin || str_starts_with( $referer, "$admin/" ) ) {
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

	/**
	 * An app can also name a page of its own. Then a plugin may know its addresses and have WordPress answer.
	 */
	private static function is_for_known_app( ?WordPressSearch $search ): bool {
		return $search?->is_for_wordpress && ( wp_doing_ajax() || wp_is_serving_rest_request() ) && current_user_can( 'edit_posts' );
	}

	/**
	 * Whether the current user may read all other users' and private posts, allowing members-only search masking to be
	 * bypassed in trusted admin/editor contexts. Contributors and Authors (edit_posts only) never qualify, and Referer is
	 * never trusted for authorization.
	 */
	public static function can_read_members_only(): bool {
		if ( ! is_user_logged_in() || ! current_user_can( 'edit_others_posts' ) || ! current_user_can( 'read_private_posts' ) ) {
			return false;
		}

		if ( wp_doing_ajax() ) {
			return true;
		}

		if ( wp_is_serving_rest_request() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check; elevated capabilities already verified above.
			return sanitize_key( wp_unslash( $_GET['context'] ?? '' ) ) === 'edit';
		}

		return is_admin();
	}
}
