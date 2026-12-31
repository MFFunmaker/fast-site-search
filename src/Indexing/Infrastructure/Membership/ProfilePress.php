<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

use ProfilePress\Core\Classes\PROFILEPRESS_sql;
use ProfilePress\Core\ContentProtection\Frontend\PostContent;

final class ProfilePress extends MembershipPlugin {

	/** The table with its rules. */
	public const array RULES = array( 'ppress_meta_data' );

	private ?bool $has_rules = null;

	public function among( array $post_ids ): array {
		// A rule can be about anything, such as all pages below another one.
		$this->has_rules ??= (bool) PROFILEPRESS_sql::get_meta_data_by_key( 'content_restrict_data' );

		return $this->has_rules ? $this->ask( $post_ids, fn ( int $post_id ) => $this->while_current( $post_id, fn () => (bool) PostContent::get_instance()->is_post_content_restricted( true ) ), false ) : array();
	}
}
