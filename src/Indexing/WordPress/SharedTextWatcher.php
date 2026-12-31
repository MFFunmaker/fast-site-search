<?php

namespace IkesFastSiteSearch\Indexing\WordPress;

use Closure;
use IkesFastSiteSearch\Indexing\Infrastructure\ChangeNotes;
use IkesFastSiteSearch\Indexing\Infrastructure\PostPrinter;
use IkesFastSiteSearch\Shared\Infrastructure\DatabaseError;
use WP_Post;

/**
 * Has posts read again when something changes that they show but don't contain: a pattern, or a table of TablePress.
 *
 * To find these posts, somebody has to go through the text of all posts, so that is done in the background.
 */
final readonly class SharedTextWatcher {

	/** So many of them are looked for one by one. When more wait, as after an import, one look for all is less work. */
	private const int ONE_BY_ONE = 10;

	/**
	 * @param Closure(): ChangeNotes $notes For the current site.
	 */
	public function __construct(
		private Closure $notes,
		private Worker $worker,
	) {}

	public function boot(): void {
		add_action( 'save_post_wp_block', $this->pattern_changed( ... ), 10, 2 );
		add_action( 'deleted_post', $this->pattern_changed( ... ), 10, 2 );
		// The patterns of a theme are in its files.
		add_action( 'switch_theme', fn () => self::find_later( array( '<!-- wp:pattern ' ) ) );

		foreach ( array( 'saved_table', 'added_table', 'copied_table', 'deleted_table', 'changed_table_id' ) as $event ) {
			add_action( "tablepress_event_$event", $this->tables_changed( ... ), 10, 2 );
		}

		// Otherwise TablePress has no shortcode in WP-Cron, and there posts are printed.
		add_filter( 'tablepress_exit_early', fn ( mixed $exits ) => $exits && ! wp_doing_cron() );

		add_action( Worker::FIND, $this->find( ... ) );
	}

	/**
	 * How many changes wait for somebody to find the posts that show them.
	 */
	public static function waiting(): int {
		return array_sum( array_map( count( ... ), array_column( _get_cron_array(), Worker::FIND ) ) );
	}

	/**
	 * Has the posts read again that have one of these texts.
	 *
	 * @param list<string> $texts
	 * @param list<string> $of_all One of these is in every post that shows anything of the same kind.
	 */
	public static function find_later( array $texts, array $of_all = array() ): void {
		// Something that saves itself whenever it is printed would be printed for ever.
		if ( PostPrinter::is_printing() ) {
			return;
		}

		if ( $of_all && self::waiting() >= self::ONE_BY_ONE ) {
			$texts = $of_all;
		}

		// WordPress leaves out an event that waits already.
		wp_schedule_single_event( time(), Worker::FIND, array( $texts ) );
	}

	private function pattern_changed( int $post_id, ?WP_Post $post = null ): void {
		if ( $post?->post_type === 'wp_block' ) {
			self::find_later( ChangeNotes::of_pattern( $post_id ), array( '<!-- wp:block ' ) );
		}
	}

	private function tables_changed( string ...$table_ids ): void {
		$shortcode = apply_filters( 'tablepress_table_shortcode', 'table' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- With this one of TablePress a site gives it another name.

		foreach ( $table_ids as $id ) {
			// With line breaks, or with the quotes of a text that somebody has copied, it works as well. What only begins like this
			// number is read again for nothing.
			$texts = array( "id=$id", "id = $id", "id=\"$id\"", "id = \"$id\"", "id='$id'", "id=“{$id}”", "id=”{$id}", "\"id\":\"$id\"" );
			self::find_later( $texts, array( "[$shortcode", '<!-- wp:tablepress/' ) );
		}
	}

	/**
	 * @param list<string> $texts None after a change of plugins or the theme. Then it is what has ended PHP when it was printed.
	 */
	private function find( array $texts ): void {
		$failure = '';

		try {
			$notes = ( $this->notes )();
			$notes->with_text( $texts === array() ? $notes->unprinted() : $texts );
		} catch ( DatabaseError $error ) {
			$failure = $error->getMessage();
		}

		// On a large site this has taken seconds. With each event WordPress writes the list of all, as it was when it read it.
		// So without a new look at it, those that somebody has added since then would be lost, such as a post for tomorrow.
		$this->worker->free_memory();

		if ( $failure !== '' ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, Worker::FIND, array( $texts ) );
			wp_trigger_error( __CLASS__, $failure, E_USER_WARNING );
		} elseif ( self::waiting() ) {
			// So that a post is printed once, and not again for each of them.
			$this->worker->continue_later();
		} else {
			$this->worker->work();
		}
	}
}
