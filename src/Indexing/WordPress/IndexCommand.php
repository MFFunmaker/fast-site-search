<?php

namespace IkesFastSiteSearch\Indexing\WordPress;

use Closure;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexDescription;
use IkesFastSiteSearch\Indexing\Application\DescribeIndex;
use WP_CLI;

/**
 * Manages the Ike's Fast Site Search index.
 */
final readonly class IndexCommand {

	/**
	 * @param Closure(): DescribeIndex $describe_index
	 */
	public function __construct(
		private Closure $describe_index,
		private Worker $worker,
	) {}

	/**
	 * Makes a new index. The old one answers searches until the new one is ready.
	 *
	 * ## EXAMPLES
	 *
	 *     wp ikes-fast-site-search rebuild
	 */
	public function rebuild(): void {
		if ( is_user_logged_in() ) {
			WP_CLI::error( __( 'Run this command without --user. The index has what visitors see who are not logged in.', 'ikes-fast-site-search' ) );
		}

		$start = hrtime( true ) / 1e9;
		$shown = $start;

		$is_alone = $this->worker->rebuild(
			function () use ( &$shown ): void {
				if ( hrtime( true ) / 1e9 - $shown < 5 ) {
					return;
				}

				$shown = hrtime( true ) / 1e9;
				$index = ( $this->describe_index )()();
				/* translators: 1: number of posts, 2: number of posts */
				WP_CLI::log( sprintf( __( 'Read %1$s of about %2$s posts', 'ikes-fast-site-search' ), number_format_i18n( $index->posts_read ), number_format_i18n( $index->posts_expected ) ) );
			}
		);

		if ( ! $is_alone ) {
			WP_CLI::error( __( 'Another process is working on the index at this moment. Try again in a few minutes.', 'ikes-fast-site-search' ) );
		}

		$index = ( $this->describe_index )()();
		$this->show_troubles( $index );

		if ( $index->stage !== null ) {
			WP_CLI::error( __( 'Too many posts could not be indexed, so the new index is not used.', 'ikes-fast-site-search' ) );
		}

		if ( $index->failures ) {
			WP_CLI::error( __( 'Some posts could not be indexed. All others are.', 'ikes-fast-site-search' ) );
		}

		/* translators: 1: number of posts, 2: number of seconds */
		WP_CLI::success( sprintf( __( 'Indexed %1$s posts in %2$s seconds.', 'ikes-fast-site-search' ), number_format_i18n( $index->posts ), number_format_i18n( hrtime( true ) / 1e9 - $start, 1 ) ) );
	}

	/**
	 * Shows how the index is doing. Fails when it does not answer searches or when posts could not be indexed.
	 *
	 * ## EXAMPLES
	 *
	 *     wp ikes-fast-site-search status
	 */
	public function status(): void {
		$index = ( $this->describe_index )()();

		WP_CLI::log( $index->is_searchable ? __( 'The index answers searches.', 'ikes-fast-site-search' ) : __( 'WordPress answers searches until the index is ready.', 'ikes-fast-site-search' ) );
		/* translators: %s: number of posts */
		WP_CLI::log( sprintf( __( 'Posts: %s', 'ikes-fast-site-search' ), number_format_i18n( $index->posts ) ) );
		/* translators: %s: number of posts */
		WP_CLI::log( sprintf( __( 'Changed and not read again yet: %s', 'ikes-fast-site-search' ), number_format_i18n( $index->waiting ) ) );

		if ( $index->stage !== null ) {
			/* translators: 1: number of posts, 2: number of posts */
			WP_CLI::log( sprintf( __( 'A new index is being made. It has %1$s of about %2$s posts.', 'ikes-fast-site-search' ), number_format_i18n( $index->posts_read ), number_format_i18n( $index->posts_expected ) ) );
		}

		$this->show_troubles( $index );

		if ( ! $index->is_searchable || $index->failures ) {
			WP_CLI::halt( 1 );
		}
	}

	private function show_troubles( IndexDescription $index ): void {
		foreach ( $index->failures as $post_id => $reason ) {
			/* translators: 1: post ID, 2: reason */
			WP_CLI::warning( sprintf( __( 'Post %1$d could not be indexed and is tried again within the hour: %2$s', 'ikes-fast-site-search' ), $post_id, $reason ) );
		}

		foreach ( $index->unprinted as $post_id => $reason ) {
			/* translators: 1: post ID, 2: reason */
			WP_CLI::warning( sprintf( __( 'Post %1$d is indexed without what its blocks and shortcodes show, until somebody saves it: %2$s', 'ikes-fast-site-search' ), $post_id, $reason ) );
		}
	}
}
