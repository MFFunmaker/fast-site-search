<?php

/**
 * How the plugin Content Control decides in WP-Cron whether it hides anything: it doesn't, and decides again only for
 * another user.
 */

namespace ContentControl;

function protection_is_disabled(): bool {
	static $is_disabled, $user_id;

	if ( $user_id !== get_current_user_id() ) {
		$user_id     = get_current_user_id();
		$is_disabled = (bool) apply_filters( 'content_control/protection_is_disabled', true );
	}

	return $is_disabled;
}
