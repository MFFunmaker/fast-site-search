<?php

namespace FastSiteSearch\Indexing\WordPress;

use Closure;
use FastSiteSearch\Core\Infrastructure\Lock;
use FastSiteSearch\Indexing\Application\IndexChanges;
use FastSiteSearch\Indexing\Domain\Changes;
use FastSiteSearch\Indexing\Domain\Index;
use FastSiteSearch\Indexing\Infrastructure\Tables;
use Throwable;

/**
 * Indexes changed posts while it has time, in one process at a time. What is left waits for the next WP-Cron run.
 */
final readonly class Worker {

	public const string HOOK        = 'fast_site_search_index';
	public const string RETRY_HOOK  = 'fast_site_search_retry';
	public const string SETTLE_HOOK = 'fast_site_search_settle';

	private const int BATCH = 50;

	/**
	 * The services are made when there is work, since most requests have none.
	 *
	 * @param Closure(): Lock         $lock
	 * @param Closure(): IndexChanges $index_changes
	 * @param Closure(): Changes      $changes
	 * @param Closure(): Index        $index
	 */
	public function __construct(
		private Closure $lock,
		private Closure $index_changes,
		private Closure $changes,
		private Closure $index,
	) {}

	public function boot(): void {
		add_action( self::HOOK, fn () => $this->work( 20 ) );
		add_action( self::RETRY_HOOK, $this->retry( ... ) );
		add_action( self::SETTLE_HOOK, $this->settle( ... ) );
	}

	/**
	 * @param float                     $seconds When to stop. It finishes at least one batch.
	 * @param (Closure(int): void)|null $report  Told how many posts each batch handled.
	 */
	public function work( float $seconds, ?Closure $report = null ): void {
		$lock = ( $this->lock )();

		if ( ! $lock->acquire() ) {
			$this->schedule( self::HOOK, 30 );
			return;
		}

		try {
			$this->index_until( microtime( true ) + $seconds, $report );
		} catch ( Throwable $error ) {
			// One post that fails is set aside, so this is the database itself. The changes are still waiting.
			$this->schedule( self::HOOK, MINUTE_IN_SECONDS );
			wp_trigger_error( __METHOD__, $error->getMessage(), E_USER_WARNING );
		} finally {
			$lock->release();
		}
	}

	public function continue_later(): void {
		$this->schedule( self::HOOK, 0 );
	}

	private function index_until( float $end, ?Closure $report ): void {
		$index_changes = ( $this->index_changes )();
		$total         = 0;

		do {
			$handled = $index_changes( self::BATCH );
			$total  += $handled;

			if ( $handled && $report ) {
				$report( $handled );
			}
		} while ( $handled === self::BATCH && microtime( true ) < $end );

		if ( $total ) {
			// WordPress may have cached results from before.
			wp_cache_set_posts_last_changed();

			if ( ( $this->changes )()->failures() ) {
				$this->schedule( self::RETRY_HOOK, HOUR_IN_SECONDS );
			}
		}

		if ( $handled === self::BATCH ) {
			$this->continue_later();
		} elseif ( $total >= self::BATCH || ! get_option( Tables::READY_OPTION ) ) {
			( $this->index )()->settle();
		} elseif ( $total ) {
			// A few posts hardly change how common each word is, so one count a day is enough.
			$this->schedule( self::SETTLE_HOOK, DAY_IN_SECONDS );
		}
	}

	private function retry(): void {
		( $this->changes )()->retry();
		$this->work( 20 );
	}

	private function settle(): void {
		$lock = ( $this->lock )();

		if ( $lock->acquire() ) {
			try {
				( $this->index )()->settle();
			} finally {
				$lock->release();
			}
		}
	}

	private function schedule( string $hook, int $seconds ): void {
		if ( ! wp_next_scheduled( $hook ) ) {
			wp_schedule_single_event( time() + $seconds, $hook );
		}
	}
}
