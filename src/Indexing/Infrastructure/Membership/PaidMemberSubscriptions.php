<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

final readonly class PaidMemberSubscriptions extends MembershipPlugin {

	public const array RULES = array( 'pms-content-restrict-user-status', 'pms-content-restrict-subscription-plan', 'pms-content-restrict-all-subscription-plans' );

	public function among( array $post_ids ): array {
		// The plugin itself uses this filter once.
		$listeners = array_merge( ...array_values( $GLOBALS['wp_filter']['pms_post_restricted_check']->callbacks ?? array() ) );

		if ( count( $listeners ) < 2 ) {
			$post_ids = $this->with_fields( $post_ids, self::RULES );
		}

		// It keeps its answers.
		$GLOBALS['pms_is_post_restricted_arr'] = array(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- It is that plugin's.
		$GLOBALS['pms_is_term_restricted_arr'] = array(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- It is that plugin's.

		return $this->ask( $post_ids, fn ( int $post_id ) => pms_is_post_restricted( $post_id ) );
	}
}
