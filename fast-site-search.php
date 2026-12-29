<?php
/**
 * Plugin Name:       Fast Site Search
 * Description:       Fast, typo-tolerant search with its own index, tunable engines, partial matches and synonyms.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      8.3
 * Author:            Isaac Borup
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       fast-site-search
 *
 * @package FastSiteSearch
 */

namespace FastSiteSearch;

defined( 'ABSPATH' ) || exit;

const VERSION = '0.1.0';

if ( ! extension_loaded( 'mbstring' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			if ( current_user_can( 'activate_plugins' ) ) {
				wp_admin_notice(
					esc_html__( 'Fast Site Search needs the PHP extension "mbstring", which this server does not have. Until your host turns it on, WordPress answers searches.', 'fast-site-search' ),
					array( 'type' => 'error' )
				);
			}
		}
	);

	return;
}

require __DIR__ . '/src/autoload.php';

( new Plugin() )->boot( __FILE__ );
