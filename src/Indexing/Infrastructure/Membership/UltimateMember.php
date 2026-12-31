<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

final readonly class UltimateMember extends MembershipPlugin {

	public const array RULES = array( 'um_content_restriction', 'um_options' );

	public function among( array $post_ids ): array {
		if ( ! $this->is_filtered( 'um_is_restricted_post' ) ) {
			$post_ids = $this->with_fields( $post_ids, array( 'um_content_restriction' ) );
		}

		// It remembers its first answer about a post, also the one for an administrator, who may read everything. By such a
		// number nobody has asked it yet.
		return $this->ask( $post_ids, fn ( int $post_id ) => (bool) \UM()->access()->is_restricted( "$post_id.0", false, true ) );
	}
}
