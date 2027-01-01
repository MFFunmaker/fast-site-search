<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

use Groups_Cache;
use Groups_Post_Access;

final class Groups extends MembershipPlugin {

	public const array RULES = array( 'groups-read', 'groups-groups_read_post', 'groups_options' );

	public function among( array $post_ids ): array {
		if ( ! $this->is_filtered( 'groups_post_access_user_can_read_post' ) ) {
			$post_ids = $this->with_fields( $post_ids, array( 'groups-read', 'groups-groups_read_post' ) );
		}

		return $this->ask(
			$post_ids,
			function ( int $post_id ): bool {
				// It keeps its answers, and even has them in the next request.
				Groups_Cache::delete( Groups_Post_Access::CAN_READ_POST . "_0_$post_id", Groups_Post_Access::CACHE_GROUP );

				return ! Groups_Post_Access::user_can_read_post( $post_id, 0 );
			}
		);
	}
}
