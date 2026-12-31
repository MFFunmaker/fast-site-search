<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

final readonly class WpMembers extends MembershipPlugin {

	public const array RULES = array( '_wpmem_block', 'wpmembers_settings' );

	public function among( array $post_ids ): array {
		if ( ! $this->is_filtered( 'wpmem_block', 'wpmem_block_args' ) ) {
			// All posts of a type can be for members, but for those that say otherwise.
			$types    = array_map( strval( ... ), array_keys( array_filter( (array) $GLOBALS['wpmem']->block ) ) );
			$post_ids = array( ...$this->with_fields( $post_ids, array( '_wpmem_block', 'block', 'unblock' ) ), ...$this->of_types( $post_ids, $types ) );
		}

		return $this->ask( $post_ids, fn ( int $post_id ) => $this->while_current( $post_id, fn () => wpmem_is_blocked( $post_id ) || wpmem_is_hidden( $post_id ) ) );
	}
}
