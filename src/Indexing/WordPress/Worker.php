<?php

namespace IkesFastSiteSearch\Indexing\WordPress;

use Closure;
use IkesFastSiteSearch\Indexing\Application\CheckIndex;
use IkesFastSiteSearch\Indexing\Application\IndexChanges;
use IkesFastSiteSearch\Indexing\Application\KeepIndex;
use IkesFastSiteSearch\Indexing\Application\RebuildIndex;
use IkesFastSiteSearch\Indexing\Domain\Blueprint;
use IkesFastSiteSearch\Indexing\Domain\DamagedIndex;
use IkesFastSiteSearch\Indexing\Domain\IndexStates;
use IkesFastSiteSearch\Indexing\Domain\TakenOver;
use IkesFastSiteSearch\Indexing\Infrastructure\WordPressSandbox;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use IkesFastSiteSearch\Shared\Infrastructure\DatabaseError;
use IkesFastSiteSearch\Shared\Infrastructure\Lock;
use IkesFastSiteSearch\Shared\Infrastructure\LostLock;
use Throwable;

/**
 * Decides when there is work on the index, and does it in one process at a time.
 */
final readonly class Worker {

	/** The event for work that is known to be there. */
	public const string WORK = 'ikes_fast_site_search_work';

	/** The hourly event that looks for work. */
	public const string CHECK = 'ikes_fast_site_search_check';

	/** The event that finds the posts that others may read than before. It is given the last post that was looked at. */
	public const string COMPARE = 'ikes_fast_site_search_compare';

	/** The event that finds the posts with some text. */
	public const string FIND = 'ikes_fast_site_search_find';

	/**
	 * When every post was last compared with the index. Bluehost's page cache is emptied whenever an option changes, unless the
	 * name says that it is only a time.
	 */
	public const string CHECKED_OPTION = 'ikes_fast_site_search_last_check_time';

	/**
	 * The last change of a rule about who may read posts, as long as not all posts were compared since then. With each event
	 * WordPress writes its list of events as it was when the process began. So a slow one of another plugin takes away those
	 * that were added meanwhile, and without this, everybody would find the text of a protected post until the hourly check.
	 * Ends with "_time" so Bluehost's Endurance Page Cache does not purge the entire page cache when it changes.
	 */
	public const string UNCOMPARED_OPTION = 'ikes_fast_site_search_uncompared_time';

	/** Seconds after a response, when a process of the web server is kept busy. */
	private const float AFTER_RESPONSE = 2;

	/** Seconds in the background. */
	private const float AT_ONCE = 50;

	/** Seconds of reading after which a new index is saved. */
	private const float TO_SAVE = 5;

	/** An event that is so many seconds away, or a time that is so far ahead, was noted while the server's clock was wrong. */
	private const int IMPOSSIBLE = DAY_IN_SECONDS;

	/** Says that a search has found the index damaged. */
	private const string DAMAGED_TRANSIENT = 'ikes_fast_site_search_damaged';

	/** What the event for that is given first. The number of the index comes next. */
	private const string AFTER_DAMAGE = 'damaged';

	/** So many seconds later another process goes on if this one was killed. By then its lock has expired. */
	public const int KILLED = 150;

	/** What only that event is given, so that it is another one than those that somebody asks for meanwhile. */
	private const array AFTER_KILLED = array( 'killed' );

	/** With more of PHP's memory in use than this, another process goes on. Some plugins leave a bit behind for each post. */
	private const float MOST_MEMORY = 2 / 3;

	/** Bytes that it may use in any case. On some sites WordPress and its plugins take nearly all memory from the start. */
	private const int SOME_MEMORY = 16_000_000;

	/** Seconds per signed cron-trigger bucket (current and previous bucket are accepted). */
	private const int CRON_TOKEN_WINDOW = 600;

	/**
	 * The services are for the current site, and made only when there is work.
	 *
	 * @param Closure(): Lock          $lock
	 * @param Closure(): Blueprint     $wanted
	 * @param Closure(): KeepIndex     $keep_index
	 * @param Closure(): CheckIndex    $check_index
	 * @param Closure(): RebuildIndex  $rebuild_index
	 * @param Closure(): ?IndexChanges $index_changes Of the index that searches use, if there is one.
	 * @param Closure(int): ?int       $compare_next  Notes which of the next posts others may read than before. Takes and
	 *                                                gives the last post that was looked at; null when there are no more.
	 */
	public function __construct(
		private Closure $lock,
		private Closure $wanted,
		private Closure $keep_index,
		private Closure $check_index,
		private Closure $rebuild_index,
		private Closure $index_changes,
		private Closure $compare_next,
	) {}

	public function boot(): void {
		add_action( self::WORK, fn ( string $why = '', int $number = 0 ) => $why === self::AFTER_DAMAGE ? $this->replace_damaged( $number ) : $this->work(), 10, 2 );
		add_action( self::CHECK, fn () => $this->attempt( $this->check( ... ) ) );
		add_action(
			self::COMPARE,
			function ( int $after = 0, string $change = '' ): void {
				$this->attempt( fn () => $this->compare( $after, $change, $this->for_some_time() ), fn ( int $seconds ) => $this->compare_later( $after, $seconds, $change ) );
			},
			10,
			2
		);
		// This is all that a visitor's request does, also on a new site of a network. The event does the rest.
		add_action( 'init', $this->schedule_checks( ... ) );

		// The settings page asks WP-Cron for this. On a site that can't call itself WordPress never gets WP-Cron started, but
		// with each try it keeps all others out for a minute. Gate with a short-lived non-user HMAC token so unauthenticated
		// requests cannot trigger lock acquisition or memory-limit raises while preserving cookie-less fetches.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Authenticated via time-bounded HMAC token without cookies.
		$token = wp_doing_cron() && isset( $_GET[ self::WORK ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::WORK ] ) ) : '';

		if ( $token === '' ) {
			return;
		}

		// WordPress has what the token is checked with only after it has loaded the files of all plugins.
		if ( did_action( 'plugins_loaded' ) ) {
			$this->answer_settings_page( $token );
		} else {
			add_action( 'plugins_loaded', fn () => $this->answer_settings_page( $token ), PHP_INT_MIN );
		}
	}

	private function answer_settings_page( string $token ): void {
		if ( self::is_valid_cron_token( $token ) ) {
			// The owner of the site has sent it, and posts are printed for nobody in particular.
			WordPressSandbox::forget_sender();
			add_action( 'wp_loaded', $this->run_events( ... ), PHP_INT_MAX );
		}
	}

	/**
	 * Signed URL the settings page calls to nudge background indexing without user cookies.
	 */
	public function cron_url(): string {
		return site_url( 'wp-cron.php?' . self::WORK . '=' . rawurlencode( self::cron_token() ) );
	}

	/**
	 * Short-lived non-user HMAC token authenticating settings-page WP-Cron nudges.
	 */
	public static function cron_token( ?int $now = null ): string {
		$bucket = intdiv( $now ?? time(), self::CRON_TOKEN_WINDOW );

		// The sites of a network have the same salt.
		return hash_hmac( 'sha256', self::WORK . ':' . get_current_blog_id() . ':' . $bucket, wp_salt( 'nonce' ) );
	}

	/**
	 * Verifies a cron trigger token against the current and previous time buckets.
	 */
	public static function is_valid_cron_token( mixed $token, ?int $now = null ): bool {
		if ( ! is_string( $token ) || $token === '' ) {
			return false;
		}

		$now ??= time();

		return hash_equals( self::cron_token( $now ), $token )
			|| hash_equals( self::cron_token( $now - self::CRON_TOKEN_WINDOW ), $token );
	}

	/**
	 * Has the index brought up to date in the background, soon.
	 */
	public function continue_later( int $seconds = 0 ): void {
		if ( ! self::is_scheduled( self::WORK ) ) {
			// One from a time when the clock was wrong would be in the way later, when it is less than a day away.
			wp_clear_scheduled_hook( self::WORK );
			wp_schedule_single_event( time() + $seconds, self::WORK );
		}
	}

	private static function is_scheduled( string $hook ): bool {
		$next = wp_next_scheduled( $hook );

		return $next !== false && $next <= time() + self::IMPOSSIBLE;
	}

	/**
	 * Has a new index made in the background, because the one in use is damaged. Tools that copy a site may do that to it.
	 *
	 * @param int $number The number of the damaged one.
	 */
	public function replace_damaged_later( int $number ): void {
		// Once a day is enough. If the new one is no better, yet another one won't be either.
		if ( get_transient( self::DAMAGED_TRANSIENT ) === false ) {
			set_transient( self::DAMAGED_TRANSIENT, 1, DAY_IN_SECONDS );
			wp_schedule_single_event( time(), self::WORK, array( self::AFTER_DAMAGE, $number ) );
		}
	}

	private function replace_damaged( int $number ): void {
		$this->attempt(
			function () use ( $number ): void {
				( $this->rebuild_index )()( ( $this->wanted )(), only_if_none: true, instead_of: $number );
				$this->keep( $this->for_some_time() );
			},
			fn ( int $seconds ) => wp_schedule_single_event( time() + $seconds, self::WORK, array( self::AFTER_DAMAGE, $number ) )
		);
	}

	/**
	 * Has somebody look in the background, soon, which posts others may read than before, also if WordPress loses that event.
	 */
	public function compare_later_for_sure(): void {
		update_option( self::UNCOMPARED_OPTION, time() . '-' . bin2hex( random_bytes( 4 ) ), true );
		$this->compare_later();
	}

	/**
	 * @param int    $after  The last post that was looked at.
	 * @param string $change The last change of a rule when the first post was.
	 */
	private function compare_later( int $after = 0, int $seconds = 0, string $change = '' ): void {
		wp_schedule_single_event( time() + $seconds, self::COMPARE, $change === '' ? array( $after ) : array( $after, $change ) );
	}

	/**
	 * Indexes posts that this request has changed.
	 *
	 * @param list<int> $post_ids
	 * @param bool      $only_open Whether to take only what everybody sees of a post for members, until the background work.
	 */
	public function index( array $post_ids, bool $only_open = false ): void {
		$this->attempt(
			function () use ( $post_ids, $only_open ): void {
				$index_changes = ( $this->index_changes )();

				if ( ! $index_changes ) {
					$this->continue_later();
					return;
				}

				$end = hrtime( true ) / 1e9 + self::AFTER_RESPONSE;

				foreach ( array_chunk( $post_ids, 50 ) as $chunk ) {
					if ( hrtime( true ) / 1e9 >= $end ) {
						$this->continue_later();
						return;
					}

					try {
						$index_changes( $chunk, $only_open );
					} catch ( DamagedIndex $error ) {
						// Every post that somebody saves until then would have it begun again.
						( $this->rebuild_index )()( ( $this->wanted )(), only_if_none: true );
						$this->continue_later();
						wp_trigger_error( __CLASS__, $error->getMessage(), E_USER_WARNING );
						return;
					}
				}

				if ( $index_changes->has_left_some() ) {
					$this->continue_later();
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
				$renewed = hrtime( true ) / 1e9;

				( $this->rebuild_index )()( $wanted );
				( $this->keep_index )()(
					$wanted,
					function () use ( $report, $lock, &$renewed ): bool {
						if ( hrtime( true ) / 1e9 - $renewed >= 60 ) {
							$lock->renew();
							$renewed = hrtime( true ) / 1e9;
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
		$this->attempt( fn () => $this->keep( $this->for_some_time( $seconds ) ) );
	}

	public function unschedule(): void {
		array_map( wp_unschedule_hook( ... ), array( self::WORK, self::CHECK, self::COMPARE, self::FIND ) );
		delete_transient( self::DAMAGED_TRANSIENT );
	}

	/**
	 * Unschedules all background events and marks the site's index state as no longer watched, retrying transient CAS conflicts.
	 *
	 * @param Closure(): IndexStates $states
	 */
	public function stop( Closure $states ): void {
		$this->unschedule();

		for ( $tries = 0; $tries < 3; $tries++ ) {
			try {
				$repo  = $states();
				$state = $repo->latest();

				$state->stop_watching();
				$repo->save( $state );

				return;
			} catch ( DatabaseError $error ) {
				if ( $tries === 2 ) {
					throw $error;
				}
			}
		}
	}

	/**
	 * Hands work off to a fresh background process after a block or shortcode terminates PHP mid-print.
	 */
	public function recover_after_crash(): void {
		( $this->lock )()->release();
		// Somebody may have asked WordPress for an event since that post was begun, see SharedTextWatcher::find().
		$this->free_memory();
		$this->continue_later();

		if ( defined( 'WP_CLI' ) && \WP_CLI ) {
			\WP_CLI::error( __( 'A block or shortcode has stopped this command. Run it again: it reads that post only as it is stored. "wp ikes-fast-site-search status" says which one it is.', 'ikes-fast-site-search' ), false );
			// Whatever else happens at the end of a process comes first.
			register_shutdown_function( fn () => exit( 1 ) );
		}
	}

	/**
	 * Does all that waits for WP-Cron and is about the index.
	 */
	private function run_events(): void {
		$ready         = wp_get_ready_cron_jobs();
		$has_scheduled = wp_next_scheduled( self::WORK ) !== false
			|| wp_next_scheduled( self::COMPARE ) !== false
			|| wp_next_scheduled( self::FIND ) !== false;
		$has_ready     = false;

		foreach ( $ready as $events ) {
			if ( isset( $events[ self::COMPARE ] ) || isset( $events[ self::FIND ] ) || isset( $events[ self::WORK ] ) ) {
				$has_ready = true;
				break;
			}
		}

		if ( ! $has_ready && ! $has_scheduled ) {
			return;
		}

		// Otherwise WordPress does this right after it has loaded.
		wp_raise_memory_limit( 'cron' );
		$has_begun = false;
		$has_time  = $this->for_some_time();
		// Where WordPress itself takes long to start, there would never be time for anything.
		$may_go_on = function () use ( &$has_begun, $has_time ): bool {
			return $has_time() || ! $has_begun;
		};

		foreach ( $ready as $time => $events ) {
			foreach ( array( self::COMPARE, self::FIND, self::WORK ) as $hook ) {
				foreach ( $events[ $hook ] ?? array() as $event ) {
					// The usual work comes once, after all others.
					if ( $may_go_on() && ( $hook !== self::WORK || ( $event['args'][0] ?? '' ) === self::AFTER_DAMAGE ) ) {
						$has_begun = true;
						wp_unschedule_event( $time, $hook, $event['args'] );
						do_action_ref_array( $hook, $event['args'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- All have the prefix.
					}
				}
			}
		}

		if ( $may_go_on() ) {
			// Somebody may have asked for it since this request began.
			foreach ( wp_get_ready_cron_jobs() as $time => $events ) {
				foreach ( $events[ self::WORK ] ?? array() as $event ) {
					if ( ( $event['args'][0] ?? '' ) !== self::AFTER_DAMAGE ) {
						wp_unschedule_event( $time, self::WORK, $event['args'] );
					}
				}
			}

			$this->work();
		}

		// WordPress runs its events next, in this same request. What is left of ours is for another one and stays on the list.
		add_filter( 'pre_get_ready_cron_jobs', self::without_ours( ... ) );
	}

	/**
	 * @param array<int, array<string, mixed>>|null $ready By time and hook. Null when no other plugin keeps a list of its own.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function without_ours( ?array $ready ): array {
		$ready ??= array_filter( _get_cron_array(), fn ( int $time ) => $time <= time(), ARRAY_FILTER_USE_KEY );

		return array_filter( array_map( fn ( array $events ) => array_diff_key( $events, array_flip( array( self::COMPARE, self::FIND, self::WORK ) ) ), $ready ) );
	}

	private function schedule_checks(): void {
		if ( ! self::is_scheduled( self::CHECK ) ) {
			wp_clear_scheduled_hook( self::CHECK );
			wp_schedule_event( time(), 'hourly', self::CHECK );
		}

		// WordPress has loaded all of these options already, so this doesn't ask the database.
		$change = (int) ( wp_load_alloptions()[ self::UNCOMPARED_OPTION ] ?? 0 );

		if ( $change && ! self::is_recent( $change, MINUTE_IN_SECONDS ) ) {
			$soon = array_filter( _get_cron_array(), fn ( int $time ) => $time <= time() + self::IMPOSSIBLE, ARRAY_FILTER_USE_KEY );

			// While the event runs it isn't on the list either.
			if ( ! array_column( $soon, self::COMPARE ) ) {
				wp_unschedule_hook( self::COMPARE );
				$this->compare_later();
			}
		}
	}

	/**
	 * Whether something was at most so many seconds ago, and not in a future that comes from a wrong clock.
	 */
	private static function is_recent( int $time, int $seconds ): bool {
		return $time >= time() - $seconds && $time <= time() + self::IMPOSSIBLE;
	}

	/**
	 * @return Closure(): bool Whether there still is time. It is asked after each step.
	 */
	private function for_some_time( float $seconds = self::AT_ONCE ): Closure {
		$seconds = self::at_most( $seconds, 1 / 2 );

		// WP-Cron runs all events in one request, and the server has the same patience with all of them together.
		if ( wp_doing_cron() && (int) ini_get( 'max_execution_time' ) > 0 ) {
			// Somebody may have set the server's clock back since the request began.
			$seconds -= max( 0.0, timer_float() );
		}

		// This clock goes on evenly, also when somebody sets the other one.
		$end    = hrtime( true ) / 1e9 + $seconds;
		$memory = self::most_memory();

		return function () use ( $end, $memory ): bool {
			$this->free_memory();

			return hrtime( true ) / 1e9 < $end && memory_get_usage() < $memory;
		};
	}

	/**
	 * After how many seconds of reading this process has to save a new index.
	 */
	public static function seconds_at_once(): float {
		return self::at_most( self::TO_SAVE, 1 / 4 );
	}

	/**
	 * @param float $part Of the time after which the server stops PHP. Often that is 30 seconds, and sometimes much less.
	 */
	private static function at_most( float $seconds, float $part ): float {
		$limit = (int) ini_get( 'max_execution_time' );

		return $limit > 0 ? min( $seconds, $limit * $part ) : $seconds;
	}

	/**
	 * @param Closure(): bool $may_go_on
	 */
	private function keep( Closure $may_go_on ): void {
		// Some servers kill a process without a word, and the event that has started it is gone by then.
		wp_schedule_single_event( time() + self::KILLED, self::WORK, self::AFTER_KILLED );

		try {
			if ( ! ( $this->keep_index )()( ( $this->wanted )(), $may_go_on ) ) {
				$this->continue_later();
			}
		} finally {
			wp_clear_scheduled_hook( self::WORK, self::AFTER_KILLED );
		}
	}

	private function check(): void {
		$may_go_on   = $this->for_some_time();
		$is_thorough = ! self::is_recent( (int) get_option( self::CHECKED_OPTION ), DAY_IN_SECONDS );

		( $this->check_index )()( $is_thorough );

		if ( $is_thorough ) {
			update_option( self::CHECKED_OPTION, time(), false );
		}

		$this->compare( 0, '', $may_go_on );
	}

	/**
	 * @param int             $after     The last post that was looked at.
	 * @param string          $change    The last change of a rule when the first post was. Not known when that is now.
	 * @param Closure(): bool $may_go_on
	 */
	private function compare( int $after, string $change, Closure $may_go_on ): void {
		if ( $after === 0 ) {
			$change = (string) get_option( self::UNCOMPARED_OPTION, '' );
		}

		// Keep a COMPARE event scheduled while an active comparison runs so schedule_checks() does not restart at 0
		// on >60s runs, and so a hard-killed process resumes from $after instead of waiting for the hourly check.
		$after_killed = $change !== '' || $after > 0 ? array( $after, $change, 'killed' ) : null;

		if ( $after_killed !== null ) {
			wp_schedule_single_event( time() + self::KILLED, self::COMPARE, $after_killed );
		}

		try {
			do {
				$after = ( $this->compare_next )( $after );
			} while ( $after !== null && $may_go_on() );

			if ( $after !== null ) {
				$this->compare_later( $after, 0, $change );
			} elseif ( $change !== '' ) {
				// Atomically clear only if no newer rule change arrived during compare(); works even on caches without flush_runtime.
				$deleted = Database::for_writing( $GLOBALS['wpdb'] )->run(
					'DELETE FROM %i WHERE option_name = %s AND option_value = %s',
					array( $GLOBALS['wpdb']->options, self::UNCOMPARED_OPTION, $change )
				);

				if ( $deleted > 0 ) {
					wp_cache_delete_multiple( array( 'alloptions', 'notoptions', self::UNCOMPARED_OPTION ), 'options' );
				}
			}
		} finally {
			if ( $after_killed !== null ) {
				wp_clear_scheduled_hook( self::COMPARE, $after_killed );
			}
		}

		$this->keep( $may_go_on );
	}

	/**
	 * Tries again later when it fails or when another process is at work.
	 *
	 * @param Closure(): void         $work
	 * @param Closure(int): void|null $later Has it done again after so many seconds.
	 */
	private function attempt( Closure $work, ?Closure $later = null ): void {
		$later ??= $this->continue_later( ... );

		try {
			// In its recovery mode WordPress leaves out a plugin that fails, and that may be the one that keeps posts for members.
			if ( wp_is_recovery_mode() || ! $this->alone( $work ) ) {
				$later( 30 );
			}
		} catch ( Throwable $error ) {
			// A post that fails is set aside, so it is the database or a mistake in a plugin's filter.
			$later( MINUTE_IN_SECONDS );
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
		} catch ( TakenOver | LostLock ) {
			// A post took so long that another process has gone on.
			return false;
		} finally {
			try {
				$lock->release();
			} catch ( DatabaseError ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The lock expires on its own, and the first error says more.
			}
		}

		return true;
	}

	/**
	 * How much may be in use before some more work.
	 */
	private static function most_memory(): int {
		$limit = self::memory_limit();

		return $limit > 0 ? max( (int) ( $limit * self::MOST_MEMORY ), memory_get_usage() + self::SOME_MEMORY ) : PHP_INT_MAX;
	}

	/**
	 * How many bytes this process may still take.
	 */
	public static function memory_left(): int {
		$limit = self::memory_limit();

		// PHP takes memory from the server in large pieces, and what is free inside of these can still be used.
		return $limit > 0 ? max( 0, $limit - memory_get_usage() ) : PHP_INT_MAX;
	}

	/**
	 * @return int In bytes. Not above zero when there is none.
	 */
	private static function memory_limit(): int {
		// WordPress has a function for this too, but it takes "0x40000000" for 0.
		return ini_parse_quantity( (string) ini_get( 'memory_limit' ) );
	}

	/**
	 * Has WordPress forget what it has read. Plugins that add their text to the index may load a lot of posts, and it would
	 * keep them all.
	 */
	public function free_memory(): void {
		$GLOBALS['wpdb']->queries = array();

		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}
}
