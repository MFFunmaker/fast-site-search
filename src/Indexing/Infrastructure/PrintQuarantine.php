<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Shared\Infrastructure\RiskyWork;

/**
 * Knows which posts have ended PHP. Such a post isn't printed any more, but read as it is stored. If that ends PHP too, or if
 * there was nothing to print in it, its text isn't read at all. A block or shortcode that has done it in three posts is printed
 * in none.
 */
final class PrintQuarantine {

	/** A block or shortcode that has ended PHP in so many posts is printed in no other. */
	private const int MOST_DEATHS = 3;

	/** @var list<int> Posts that another process was reading when it was ended from outside. One of them may be the reason. */
	private static array $suspects = array();

	/** @var array<int, bool> Posts that are not printed, by ID, and whether their text isn't read either. */
	private array $given_up = array();

	/** Whether each post has a note of its own. */
	private bool $one_by_one = true;

	/** @var list<string> Names of blocks and shortcodes that are not printed any more. */
	private array $dangerous = array();

	public function __construct(
		private readonly RiskyWork $work,
	) {}

	/**
	 * @param array<int, array{cause: string, reason: string, is_final: bool}> $given_up Posts that have ended PHP, as RiskyWork has them.
	 *
	 * @return list<string> The names of blocks and shortcodes that are printed in no post any more.
	 */
	public static function dangerous( array $given_up ): array {
		$deaths = array_count_values( array_filter( array_column( $given_up, 'cause' ) ) );

		return array_map( strval( ... ), array_keys( array_filter( $deaths, fn ( int $times ) => $times >= self::MOST_DEATHS ) ) );
	}

	/**
	 * @param array<int, array{cause: string, reason: string, is_final: bool}> $given_up Posts that have ended PHP, as RiskyWork has them.
	 *
	 * @return array<int, string> Why they are not printed or not read, for the owner of the site.
	 */
	public static function reasons( array $given_up ): array {
		$dangerous = self::dangerous( $given_up );
		$further   = ' ' . __( 'It did this in three posts, so it is left out of all others too. When it is repaired, save these three and rebuild the index.', 'ikes-fast-site-search' );
		$final     = ' ' . __( 'So the index has only its title, its terms and its author.', 'ikes-fast-site-search' );

		return array_map( fn ( array $one ) => $one['reason'] . ( in_array( $one['cause'], $dangerous, true ) ? $further : '' ) . ( $one['is_final'] ? $final : '' ), $given_up );
	}

	/**
	 * Has to be called before some posts are read.
	 *
	 * @param non-empty-array<int, bool> $posts      Whether each of them is printed, by post ID.
	 * @param bool                       $one_by_one Whether each needs a note of its own from the start.
	 */
	public function prepare( array $posts, bool $one_by_one ): void {
		$interrupted = $this->work->interrupted();

		if ( count( $interrupted ) === 1 ) {
			$this->work->give_up(
				$interrupted[0],
				__( 'WordPress got stuck or was stopped while it read this post.', 'ikes-fast-site-search' ),
				is_final: ! ( $posts[ $interrupted[0] ] ?? true )
			);
		} elseif ( $interrupted ) {
			self::$suspects = $interrupted;
		}

		$given_up        = $this->work->given_up();
		$this->given_up  = array_map( fn ( array $one ) => $one['is_final'], $given_up );
		$this->dangerous = self::dangerous( $given_up );

		// One note for all of them saves much time, but it doesn't tell the next process which one it was.
		$this->one_by_one = $one_by_one || count( $posts ) === 1 || array_intersect_key( $posts, $this->given_up + array_fill_keys( self::$suspects, true ) );

		if ( ! $this->one_by_one ) {
			$this->work->begin( array_keys( $posts ) );
		}
	}

	/**
	 * Whether a post is only read as it is stored.
	 */
	public function is_quarantined( int $post_id ): bool {
		return isset( $this->given_up[ $post_id ] );
	}

	/**
	 * Whether not even the text that is stored in a post is read.
	 */
	public function is_unreadable( int $post_id ): bool {
		return $this->given_up[ $post_id ] ?? false;
	}

	public function is_dangerous( string $name ): bool {
		return in_array( $name, $this->dangerous, true );
	}

	public function begin_post( int $post_id ): void {
		if ( $this->one_by_one ) {
			$this->work->begin( array( $post_id ) );
		}
	}

	public function went_well(): void {
		if ( $this->one_by_one ) {
			$this->work->end();
		}
	}

	public function finish(): void {
		$this->work->end();
	}

	public function record_crash( int $post_id, string $reason, string $cause ): void {
		$this->work->give_up( $post_id, $reason, $cause );
	}
}
