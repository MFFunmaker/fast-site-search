<?php

namespace FastSiteSearch\Indexing\WordPress;

use Closure;
use FastSiteSearch\Core\Infrastructure\Lock;
use FastSiteSearch\Indexing\Domain\Changes;
use FastSiteSearch\Indexing\Infrastructure\Tables;

/**
 * Makes the tables and starts the first build. It looks at every request, not only on activation, so that new sites in
 * a network and updates with other tables are covered too.
 */
final readonly class Installer {

	/**
	 * @param Closure(): Lock    $lock
	 * @param Closure(): Tables  $tables
	 * @param Closure(): Changes $changes
	 */
	public function __construct(
		private Closure $lock,
		private Closure $tables,
		private Closure $changes,
		private Worker $worker,
	) {}

	public function boot(): void {
		// Late, so every plugin's post types are registered.
		add_action( 'init', $this->install( ... ), 1000 );
	}

	/**
	 * Whether the current site has its tables.
	 */
	public static function is_installed(): bool {
		return get_option( Tables::VERSION_OPTION ) === Tables::VERSION;
	}

	private function install(): void {
		if ( self::is_installed() ) {
			return;
		}

		$lock = ( $this->lock )();

		if ( ! $lock->acquire() ) {
			return;
		}

		$tables = ( $this->tables )();

		delete_option( Tables::READY_OPTION );
		$tables->drop();
		$tables->create();
		( $this->changes )()->add_everything();
		update_option( Tables::VERSION_OPTION, Tables::VERSION, true );
		$lock->release();

		$this->worker->continue_later();
	}

	/**
	 * Leaves nothing behind on the current site.
	 */
	public function uninstall(): void {
		wp_clear_scheduled_hook( Worker::HOOK );
		wp_clear_scheduled_hook( Worker::RETRY_HOOK );
		wp_clear_scheduled_hook( Worker::SETTLE_HOOK );
		( $this->tables )()->drop();
		delete_option( Tables::READY_OPTION );
		delete_option( Tables::VERSION_OPTION );
	}
}
