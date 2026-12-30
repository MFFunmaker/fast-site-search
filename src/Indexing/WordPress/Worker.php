<?php

namespace FastSiteSearch\Indexing\WordPress;

use Closure;
use FastSiteSearch\Indexing\Application\CheckIndex;
use FastSiteSearch\Indexing\Application\IndexChanges;
use FastSiteSearch\Indexing\Application\KeepIndex;
use FastSiteSearch\Indexing\Application\RebuildIndex;
use FastSiteSearch\Indexing\Domain\Blueprint;
use FastSiteSearch\Indexing\Domain\DamagedIndex;
use FastSiteSearch\Shared\Infrastructure\DatabaseError;
use FastSiteSearch\Shared\Infrastructure\Lock;
use Throwable;

/**
 * Decides when there is work on the index, and does it in one process at a time.
 */
final readonly class Worker {

	/** The event for work that is known to be there. */
	public const string WORK = 'fast_site_search_work';

	/** The hourly event that looks for work. */
	public const string CHECK = 'fast_site_search_check';

	/** When every post was last compared with the index. */
	public const string CHECKED_OPTION = 'fast_site_search_checked';

	/** Seconds after a response, when a process of the web server is kept busy. */
	private const float AFTER_RESPONSE = 2;

	/** Seconds in the background. */
	private const float AT_ONCE = 50;

	/**
	 * The services are for the current site, and made only when there is work.
	 *
	 * @param Closure(): Lock          $lock
	 * @param Closure(): Blueprint     $wanted
	 * @param Closure(): KeepIndex     $keep_index
	 * @param Closure(): CheckIndex    $check_index
	 * @param Closure(): RebuildIndex  $rebuild_index
	 * @param Closure(): ?IndexChanges $index_changes Of the index that searches use, if there is one.
	 */
	public function __construct(
		private Closure $lock,
		private Closure $wanted,
		private Closure $keep_index,
		private Closure $check_index,
		private Closure $rebuild_index,
		private Closure $index_changes,
	) {}

	public function boot(): void {
		add_action( self::WORK, fn () => $this->work() );
		add_action( self::CHECK, fn () => $this->attempt( $this->check( ... ) ) );
		// This is all that a visitor's request does, also on a new site of a network. The event does the rest.
		add_action( 'init', $this->schedule_checks( ... ) );
	}

	/**
	 * Has the index brought up to date in the background, soon.
	 */
	public function continue_later( int $seconds = 0 ): void {
		if ( ! wp_next_scheduled( self::WORK ) ) {
			wp_schedule_single_event( time() + $seconds, self::WORK );
		}
	}

	/**
	 * Indexes posts that this request has changed.
	 *
	 * @param list<int> $post_ids
	 */
	public function index( array $post_ids ): void {
		$this->attempt(
			function () use ( $post_ids ): void {
				$index_changes = ( $this->index_changes )();

				if ( ! $index_changes ) {
					$this->continue_later();
					return;
				}

				$end = microtime( true ) + self::AFTER_RESPONSE;

				foreach ( array_chunk( $post_ids, 50 ) as $chunk ) {
					if ( microtime( true ) >= $end ) {
						$this->continue_later();
						return;
					}

					$index_changes( $chunk );
				}
			}
		);
	}

	/**
	 * Makes a new index from start to end.
	 *
	 * @param Closure(): void $report Called often.
	 *
	 * @return bool False when another process is at work.
	 */
	public function rebuild( Closure $report ): bool {
		return $this->alone(
			function () use ( $report ): void {
				$wanted  = ( $this->wanted )();
				$lock    = ( $this->lock )();
				$renewed = microtime( true );

				( $this->rebuild_index )()( $wanted );
				( $this->keep_index )()(
					$wanted,
					function () use ( $report, $lock, &$renewed ): bool {
						if ( microtime( true ) - $renewed >= 60 ) {
							$lock->renew();
							$renewed = microtime( true );
						}

						$this->free_memory();
						$report();

						return true;
					}
				);
			}
		);
	}

	/**
	 * Has a new index made in the background.
	 *
	 * @return bool False when another process is at work.
	 */
	public function start_over(): bool {
		$has_started = $this->alone( fn () => ( $this->rebuild_index )()( ( $this->wanted )() ) );
		$this->continue_later();

		return $has_started;
	}

	/**
	 * Does some of the work that waits.
	 *
	 * @param float $seconds About how long.
	 */
	public function work( float $seconds = self::AT_ONCE ): void {
		$this->attempt( fn () => $this->keep( $seconds ) );
	}

	public function unschedule(): void {
		wp_unschedule_hook( self::WORK );
		wp_unschedule_hook( self::CHECK );
	}

	private function schedule_checks(): void {
		if ( ! wp_next_scheduled( self::CHECK ) ) {
			wp_schedule_event( time(), 'hourly', self::CHECK );
		}
	}

	private function keep( float $seconds = self::AT_ONCE ): void {
		// Servers often stop PHP after 30 seconds.
		$limit = (int) ini_get( 'max_execution_time' );
		$end   = microtime( true ) + ( $limit > 0 ? min( $seconds, $limit / 2 ) : $seconds );
		$done  = ( $this->keep_index )()(
			( $this->wanted )(),
			function () use ( $end ): bool {
				$this->free_memory();

				return microtime( true ) < $end;
			}
		);

		if ( ! $done ) {
			$this->continue_later();
		}
	}

	private function check(): void {
		$is_thorough = (int) get_option( self::CHECKED_OPTION ) < time() - DAY_IN_SECONDS;

		( $this->check_index )()( $is_thorough );

		if ( $is_thorough ) {
			update_option( self::CHECKED_OPTION, time(), false );
		}

		$this->keep();
	}

	/**
	 * Tries again later when it fails or when another process is at work.
	 *
	 * @param Closure(): void $work
	 */
	private function attempt( Closure $work ): void {
		try {
			if ( ! $this->alone( $work ) ) {
				$this->continue_later( 30 );
			}
		} catch ( Throwable $error ) {
			// A post that fails is set aside, so it is the database or a mistake in a plugin's filter.
			$this->continue_later( MINUTE_IN_SECONDS );
			wp_trigger_error( __CLASS__, $error->getMessage(), E_USER_WARNING );
		}
	}

	/**
	 * @param Closure(): void $work
	 *
	 * @return bool Whether no other process was at work.
	 */
	private function alone( Closure $work ): bool {
		$lock = ( $this->lock )();

		if ( ! $lock->acquire() ) {
			return false;
		}

		try {
			$work();
		} catch ( DamagedIndex $error ) {
			// The old one still is better than none until then.
			( $this->rebuild_index )()( ( $this->wanted )() );
			throw $error;
		} finally {
			try {
				$lock->release();
			} catch ( DatabaseError ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The lock expires on its own, and the first error says more.
			}
		}

		return true;
	}

	/**
	 * Plugins that add their text to the index may load a lot of posts, and WordPress would keep them all.
	 */
	private function free_memory(): void {
		$GLOBALS['wpdb']->queries = array();

		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}
}
