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

spl_autoload_register(
	static function ( string $class_name ): void {
		if ( ! str_starts_with( $class_name, __NAMESPACE__ . '\\' ) ) {
			return;
		}

		$file = __DIR__ . '/src/' . strtr( substr( $class_name, strlen( __NAMESPACE__ ) + 1 ), '\\', '/' ) . '.php';

		if ( is_file( $file ) ) {
			require $file;
		}
	}
);

( new Plugin() )->boot();
