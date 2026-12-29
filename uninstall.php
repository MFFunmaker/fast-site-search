<?php
/**
 * Removes the index and the settings when the plugin is deleted.
 *
 * @package FastSiteSearch
 */

namespace FastSiteSearch;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/fast-site-search.php';

( new Plugin() )->uninstall();
