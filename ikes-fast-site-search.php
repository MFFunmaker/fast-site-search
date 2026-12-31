<?php
/**
 * Plugin Name:       Ike's Fast Site Search
 * Description:       Fast site search that handles typos and puts the best matches first. No bloat, no yearly bill, and nothing leaves your site. You're welcome.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      8.3
 * Author:            Isaac Borup
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ikes-fast-site-search
 *
 * @package IkesFastSiteSearch
 */

namespace IkesFastSiteSearch;

defined( 'ABSPATH' ) || exit;

const VERSION = '0.1.0';

if ( ! extension_loaded( 'mbstring' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			if ( current_user_can( 'activate_plugins' ) ) {
				wp_admin_notice(
					esc_html__( 'Ike\'s Fast Site Search needs the PHP extension "mbstring", which this server does not have. Until your host turns it on, WordPress answers searches.', 'ikes-fast-site-search' ),
					array( 'type' => 'error' )
				);
			}
		}
	);

	return;
}

require __DIR__ . '/src/autoload.php';

( new Plugin() )->boot( __FILE__ );
