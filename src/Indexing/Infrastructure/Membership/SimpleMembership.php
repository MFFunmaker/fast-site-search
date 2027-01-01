<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

use IkesFastSiteSearch\Shared\Infrastructure\Database;
use SwpmProtection;

final class SimpleMembership extends MembershipPlugin {

	public const array RULES = array( 'swpm_membership_tbl' );

	private ?int $cached_blog = null;

	/** @var array<int, true> Flipped set of directly protected post IDs for the current site. */
	private array $protected_posts = array();

	/** @var list<int> Protected category IDs including all descendant categories. */
	private array $protected_terms = array();

	public function among( array $post_ids ): array {
		$lists   = SwpmProtection::get_instance();
		$blog_id = get_current_blog_id();

		if ( $this->cached_blog !== $blog_id ) {
			$this->cached_blog     = $blog_id;
			$direct                = array_map( intval( ... ), array( ...array_values( (array) $lists->get_posts() ), ...array_values( (array) $lists->get_pages() ), ...array_values( (array) $lists->get_custom_posts() ) ) );
			$this->protected_posts = array_fill_keys( $direct, true );
			$this->protected_terms = $this->expand_descendants( array_map( intval( ... ), array_values( (array) $lists->get_categories() ) ) );
		}

		$asked = array_values( array_filter( $post_ids, fn ( int $id ) => isset( $this->protected_posts[ $id ] ) ) );

		if ( $this->protected_terms ) {
			$marks    = Database::marks( $this->protected_terms, '%d' );
			$of_terms = $this->posts(
				'SELECT r.object_id FROM %i r JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id
				WHERE r.object_id IN (' . Database::marks( $post_ids, '%d' ) . ") AND x.term_id IN ($marks)",
				array( $this->wpdb->term_relationships, $this->wpdb->term_taxonomy, ...$post_ids, ...$this->protected_terms )
			);
			$asked    = array( ...$asked, ...$of_terms );
		}

		return $this->ask( $asked, fn ( int $post_id ) => $lists->is_protected( $post_id ), false );
	}

	/**
	 * Expands protected category IDs to include children, grandchildren, and arbitrary descendants while guarding cycles.
	 *
	 * @param list<int> $roots
	 *
	 * @return list<int>
	 */
	private function expand_descendants( array $roots ): array {
		$seen     = array_fill_keys( array_filter( $roots, fn ( int $id ) => $id > 0 ), true );
		$frontier = array_keys( $seen );

		while ( $frontier ) {
			$children = $this->posts(
				'SELECT term_id FROM %i WHERE parent IN (' . Database::marks( $frontier, '%d' ) . ')',
				array( $this->wpdb->term_taxonomy, ...$frontier )
			);
			$frontier = array();

			foreach ( $children as $child ) {
				if ( $child > 0 && ! isset( $seen[ $child ] ) ) {
					$seen[ $child ] = true;
					$frontier[]     = $child;
				}
			}
		}

		return array_keys( $seen );
	}
}
