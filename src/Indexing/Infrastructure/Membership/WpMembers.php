<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

use IkesFastSiteSearch\Shared\Infrastructure\Database;

final class WpMembers extends MembershipPlugin {

	public const array RULES = array( '_wpmem_block', '_wpmem_products_', 'wpmembers_settings', 'wpmembers_hidden' );

	public function among( array $post_ids ): array {
		if ( ! $this->is_filtered( 'wpmem_block', 'wpmem_block_args', 'wpmem_securify' ) ) {
			// All posts of a type can be for members, but for those that say otherwise.
			$types    = array_map( strval( ... ), array_keys( array_filter( (array) ( $GLOBALS['wpmem']->block ?? array() ) ) ) );
			$hidden   = array_intersect( $post_ids, array_map( intval( ... ), (array) get_option( 'wpmembers_hidden', array() ) ) );
			$products = $this->posts(
				'SELECT post_id FROM %i WHERE post_id IN (' . Database::marks( $post_ids, '%d' ) . ') AND meta_key LIKE %s',
				array( $this->wpdb->postmeta, ...$post_ids, $this->wpdb->esc_like( '_wpmem_products_' ) . '%' )
			);
			$post_ids = array( ...$this->with_fields( $post_ids, array( '_wpmem_block', 'block', 'unblock' ) ), ...$this->of_types( $post_ids, $types ), ...$hidden, ...$products );
		}

		return $this->ask( $post_ids, fn ( int $post_id ) => $this->while_current( $post_id, fn () => wpmem_is_blocked( $post_id ) || ( function_exists( 'wpmem_is_hidden' ) && wpmem_is_hidden( $post_id ) ) ) );
	}
}
