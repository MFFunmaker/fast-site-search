<?php
/**
 * Finds the plugin's classes by their namespace. The plugin and its uninstaller both need them.
 *
 * @package IkesFastSiteSearch
 */

namespace IkesFastSiteSearch;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( string $class_name ): void {
		if ( ! str_starts_with( $class_name, __NAMESPACE__ . '\\' ) ) {
			return;
		}

		$file = __DIR__ . '/' . strtr( substr( $class_name, strlen( __NAMESPACE__ ) + 1 ), '\\', '/' ) . '.php';

		if ( is_file( $file ) ) {
			require $file;
		}
	}
);
