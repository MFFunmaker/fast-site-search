<?php

namespace FastSiteSearch\Indexing\WordPress;

use Closure;
use FastSiteSearch\Core\Infrastructure\Database;
use FastSiteSearch\Indexing\Domain\Changes;
use FastSiteSearch\Indexing\Infrastructure\Tables;
use WP_CLI;

/**
 * Manages the Fast Site Search index.
 */
final readonly class IndexCommand {

	/**
	 * @param Closure(): Changes  $changes
	 * @param Closure(): Tables   $tables
	 * @param Closure(): Database $database
	 */
	public function __construct(
		private Closure $changes,
		private Closure $tables,
		private Closure $database,
		private Worker $worker,
	) {}

	/**
	 * Indexes every post again. Searches keep working meanwhile.
	 */
	public function rebuild(): void {
		$changes = ( $this->changes )();
		$changes->add_everything();

		$total    = $changes->count();
		$progress = WP_CLI\Utils\make_progress_bar( "Indexing $total posts", $total );

		$this->worker->work( INF, fn ( int $handled ) => $progress->tick( $handled ) );
		$progress->finish();

		$left = $changes->count();

		if ( $left ) {
			WP_CLI::error( "$left posts are still waiting. If no other process is indexing now, the database failed." );
		}

		if ( $changes->failures() ) {
			WP_CLI::error( 'Some posts could not be indexed. "wp fast-site-search status" tells why.' );
		}

		WP_CLI::success( "Indexed $total posts." );
	}

	/**
	 * Shows what the index holds.
	 */
	public function status(): void {
		$database = ( $this->database )();
		$tables   = ( $this->tables )();

		WP_CLI::line( 'Ready:   ' . ( get_option( Tables::READY_OPTION ) ? 'yes' : 'no, WordPress answers searches until the first build is done' ) );
		WP_CLI::line( 'Posts:   ' . $database->number( "SELECT COUNT(*) FROM $tables->entries" ) );
		WP_CLI::line( 'Terms:   ' . $database->number( "SELECT COUNT(*) FROM $tables->terms WHERE posts > 0" ) );
		WP_CLI::line( 'Waiting: ' . ( $this->changes )()->count() );

		foreach ( ( $this->changes )()->failures() as $post_id => $reason ) {
			WP_CLI::warning( "Post $post_id could not be indexed and is tried again within the hour: $reason" );
		}
	}
}
