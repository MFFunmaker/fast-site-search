<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

use IkesFastSiteSearch\Shared\Infrastructure\Database;

final readonly class PaidMembershipsPro extends MembershipPlugin {

	public const array RULES = array( 'pmpro_memberships_pages', 'pmpro_memberships_categories', 'pmpro_membership_levels' );

	public function among( array $post_ids ): array {
		$of_types = array_map( fn ( string $type ) => "pmpro_has_membership_access_filter_$type", array_values( get_post_types() ) );

		if ( ! $this->is_filtered( 'pmpro_has_membership_access_filter', 'pmpro_membership_access_post', ...$of_types ) ) {
			$marks    = Database::marks( $post_ids, '%d' );
			$post_ids = $this->posts(
				"SELECT page_id FROM %i WHERE page_id IN ($marks)
				UNION SELECT r.object_id FROM %i r JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id JOIN %i c ON c.category_id = x.term_id
				WHERE r.object_id IN ($marks)",
				array( $this->wpdb->pmpro_memberships_pages, ...$post_ids, $this->wpdb->term_relationships, $this->wpdb->term_taxonomy, $this->wpdb->pmpro_memberships_categories, ...$post_ids )
			);
		}

		return $this->ask( $post_ids, fn ( int $post_id ) => ! pmpro_has_membership_access( $post_id ) );
	}
}
