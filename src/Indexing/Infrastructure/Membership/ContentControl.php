<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

use ContentControl\Models\Restriction;

use function ContentControl\plugin;
use function ContentControl\post_record_is_restricted;

final class ContentControl extends MembershipPlugin {

	/** A rule is a post of this type, with this custom field. */
	public const array RULES = array( 'cc_restriction', 'restriction_settings' );

	/** @var array<int|string, Restriction>|null Memoized non-entire-site restrictions for this instance. */
	private ?array $counted = null;

	public function among( array $post_ids ): array {
		$service = plugin( 'restrictions' );
		$rules   = $service->get_restrictions();

		if ( $this->counted === null ) {
			// If a rule sends visitors away from the whole site, only members search there, and this would only make their search
			// useless.
			$this->counted = array_filter( $rules, fn ( Restriction $rule ) => ! $rule->uses_redirect_method() || ! str_contains( (string) wp_json_encode( $rule->get_setting( 'conditions' ) ), '"entire_site"' ) );
		}

		if ( ! $this->counted && ! $this->is_filtered( 'content_control/content_is_restricted' ) ) {
			return array();
		}

		$service->restrictions = $this->counted;
		// It remembers which rules a post has.
		$service->restriction_matches_cache = array();

		try {
			// A rule can be about anything, such as all pages below another one.
			return $this->ask( $post_ids, post_record_is_restricted( ... ), false );
		} finally {
			$service->restrictions              = $rules;
			$service->restriction_matches_cache = array();
		}
	}
}
