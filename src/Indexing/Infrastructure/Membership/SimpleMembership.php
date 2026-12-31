<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

use IkesFastSiteSearch\Shared\Infrastructure\Database;
use SwpmProtection;

final readonly class SimpleMembership extends MembershipPlugin {

	public const array RULES = array( 'swpm_membership_tbl' );

	public function among( array $post_ids ): array {
		$lists = SwpmProtection::get_instance();
		$asked = array_intersect( $post_ids, array( ...array_values( $lists->get_posts() ), ...array_values( $lists->get_pages() ), ...array_values( $lists->get_custom_posts() ) ) );
		$terms = array_map( intval( ... ), array_values( $lists->get_categories() ) );

		if ( $terms ) {
			$marks = Database::marks( $terms, '%d' );
			// A category in the list also stands for those right below it.
			$of_terms = $this->posts(
				'SELECT r.object_id FROM %i r JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id
				WHERE r.object_id IN (' . Database::marks( $post_ids, '%d' ) . ") AND ( x.term_id IN ($marks) OR x.parent IN ($marks) )",
				array( $this->wpdb->term_relationships, $this->wpdb->term_taxonomy, ...$post_ids, ...$terms, ...$terms )
			);
			$asked    = array( ...$asked, ...$of_terms );
		}

		return $this->ask( $asked, fn ( int $post_id ) => $lists->is_protected( $post_id ), false );
	}
}
