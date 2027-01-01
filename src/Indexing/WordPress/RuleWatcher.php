<?php

namespace IkesFastSiteSearch\Indexing\WordPress;

use IkesFastSiteSearch\Shared\Infrastructure\PassiveQueryFilter;

/**
 * Notices when somebody changes who may read posts, and has all posts compared with the index. One rule can be about a
 * whole category or post type.
 *
 * Most membership plugins tell nobody that a rule has changed. But all of them write it to the database.
 *
 * What is put below another category or page may have the rules of that one from then on, and so may all that is below it.
 */
final class RuleWatcher implements PassiveQueryFilter {

	/** @var array<int, true> Sites, as keys, where a membership rule or hierarchy changed in this request. */
	private array $changed_sites = array();

	/** @var array<string, int> Parent term IDs before an edit, keyed by taxonomy and term ID. */
	private array $term_parents = array();

	/**
	 * @param non-empty-list<string> $rules Words of which each statement has one that changes a rule.
	 */
	public function __construct(
		private readonly array $rules,
		private readonly Worker $worker,
	) {}

	public function boot(): void {
		// Named method callable allows Database::can_use_native_insert() to recognize PassiveQueryFilter.
		add_filter( 'query', array( $this, 'look_at' ) );
		// WordPress deletes custom fields by number, so their names are not in that statement.
		add_action( 'deleted_post_meta', $this->meta_deleted( ... ), 10, 3 );
		add_action( 'deleted_term_meta', $this->meta_deleted( ... ), 10, 3 );
		add_action( 'edit_terms', $this->term_editing( ... ), 10, 2 );
		add_action( 'edited_term', $this->term_edited( ... ), 10, 3 );
		add_action( 'delete_term', $this->term_deleted( ... ) );
		add_action( 'post_updated', $this->post_updated( ... ), 10, 3 );
		// Not at once, because the statement has yet to run.
		add_action( 'shutdown', $this->finish( ... ) );
	}

	public function look_at( mixed $sql ): mixed {
		$site_id = get_current_blog_id();

		if ( ! isset( $this->changed_sites[ $site_id ] ) && is_string( $sql ) && ! str_contains( $sql, 'ikes_fast_site_search_' ) ) {
			$trimmed = self::strip_leading_comments( $sql );

			if ( preg_match( '/^(?:INSERT|REPLACE|UPDATE|DELETE|TRUNCATE)\b/i', $trimmed ) ) {
				foreach ( $this->rules as $rule ) {
					if ( stripos( $sql, $rule ) !== false ) {
						$this->changed_sites[ $site_id ] = true;
						break;
					}
				}
			}
		}

		return $sql;
	}

	private function meta_deleted( mixed $meta_ids = null, mixed $object_id = null, mixed $key = null ): void {
		if ( is_string( $key ) && in_array( $key, $this->rules, true ) ) {
			$this->changed_sites[ get_current_blog_id() ] = true;
		}
	}

	private function term_editing( int $term_id, string $taxonomy ): void {
		$parent                                     = get_term_field( 'parent', $term_id, $taxonomy, 'raw' );
		$this->term_parents[ "$taxonomy:$term_id" ] = is_numeric( $parent ) ? (int) $parent : 0;
	}

	private function term_edited( int $term_id = 0, int $term_taxonomy_id = 0, string $taxonomy = '' ): void {
		$key = "$taxonomy:$term_id";

		if ( ! isset( $this->term_parents[ $key ] ) ) {
			$this->changed_sites[ get_current_blog_id() ] = true;
			return;
		}

		$before = $this->term_parents[ $key ];
		unset( $this->term_parents[ $key ] );
		$after = get_term_field( 'parent', $term_id, $taxonomy, 'raw' );

		if ( ! is_numeric( $after ) || (int) $after !== $before ) {
			$this->changed_sites[ get_current_blog_id() ] = true;
		}
	}

	private function term_deleted(): void {
		$this->changed_sites[ get_current_blog_id() ] = true;
	}

	private function post_updated( mixed $post_id = null, mixed $after = null, mixed $before = null ): void {
		if ( ( $after->post_parent ?? 0 ) !== ( $before->post_parent ?? 0 ) ) {
			$this->changed_sites[ get_current_blog_id() ] = true;
		}
	}

	private function finish(): void {
		$sites               = array_keys( $this->changed_sites );
		$this->changed_sites = array();
		$this->term_parents  = array();

		foreach ( $sites as $site_id ) {
			$is_elsewhere = $site_id !== get_current_blog_id();

			if ( $is_elsewhere ) {
				switch_to_blog( $site_id );
			}

			try {
				$this->worker->compare_later_for_sure();
			} finally {
				if ( $is_elsewhere ) {
					restore_current_blog();
				}
			}
		}
	}

	private static function strip_leading_comments( string $sql ): string {
		$trimmed = ltrim( $sql );

		while ( $trimmed !== '' ) {
			if ( str_starts_with( $trimmed, '/*' ) ) {
				$end = strpos( $trimmed, '*/', 2 );

				if ( $end === false ) {
					break;
				}

				$trimmed = ltrim( substr( $trimmed, $end + 2 ) );
			} elseif ( str_starts_with( $trimmed, '--' ) && ( strlen( $trimmed ) === 2 || strpbrk( $trimmed[2], " \t\r\n" ) !== false ) ) {
				$end = strpos( $trimmed, "\n" );

				if ( $end === false ) {
					break;
				}

				$trimmed = ltrim( substr( $trimmed, $end + 1 ) );
			} elseif ( str_starts_with( $trimmed, '#' ) ) {
				$end = strpos( $trimmed, "\n" );

				if ( $end === false ) {
					break;
				}

				$trimmed = ltrim( substr( $trimmed, $end + 1 ) );
			} else {
				break;
			}
		}

		return $trimmed;
	}
}
