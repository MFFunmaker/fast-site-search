<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

use IkesFastSiteSearch\Shared\Infrastructure\Database;

final class Members extends MembershipPlugin {

	public const array RULES = array( '_members_access_role', '_role', 'members_settings' );

	public function among( array $post_ids ): array {
		if ( ! $this->is_filtered( 'members_can_user_view_post', 'members_check_parent_post_permission', 'members_get_post_roles' ) ) {
			// A page without a rule has that of its parent.
			$children = $this->posts( 'SELECT ID FROM %i WHERE ID IN (' . Database::marks( $post_ids, '%d' ) . ') AND post_parent > 0', array( $this->wpdb->posts, ...$post_ids ) );
			$post_ids = array( ...$this->with_fields( $post_ids, array( '_members_access_role', '_role' ) ), ...$children );
		}

		return $this->ask( $post_ids, fn ( int $post_id ) => ! members_can_user_view_post( 0, $post_id ) );
	}
}
