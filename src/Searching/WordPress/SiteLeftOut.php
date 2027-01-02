<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use Closure;
use IkesFastSiteSearch\Searching\Application\Contracts\LeftOut;
use IkesFastSiteSearch\Searching\Domain\Rule;
use IkesFastSiteSearch\Searching\Infrastructure\OptionTunings;
use IkesFastSiteSearch\Searching\Infrastructure\PostsLeftOut;

/**
 * What the owner of the current site has left out of its search.
 */
final readonly class SiteLeftOut implements LeftOut {

	/**
	 * @param Closure( list<Rule>, bool ): PostsLeftOut $left_out What is left out by these rules, and one by one or not.
	 */
	public function __construct(
		private Closure $left_out,
	) {}

	public function by_rule( string $rule, array $types ): int {
		return ( $this->left_out )( array( Rule::of( $rule ) ), false )->count( $types, self::statuses() );
	}

	public function one_by_one( array $types ): int {
		return ( $this->left_out )( array(), true )->count( $types, self::statuses() );
	}

	public function newest_of_these( array $types, int $most ): array {
		return ( $this->left_out )( array(), true )->newest( $types, self::statuses(), $most );
	}

	public function newest_others( array $types, int $most ): array {
		return ( $this->left_out )( OptionTunings::rules(), true )->newest_others( $types, self::statuses(), $most );
	}

	public function has( int $post_id ): bool {
		return metadata_exists( 'post', $post_id, PostsLeftOut::SINGLE );
	}

	public function set( int $post_id, bool $is_left_out ): void {
		if ( $is_left_out ) {
			update_post_meta( $post_id, PostsLeftOut::SINGLE, '1' );
		} else {
			delete_post_meta( $post_id, PostsLeftOut::SINGLE );
		}
	}

	/**
	 * @return list<string> Those of the posts that everybody may read.
	 */
	private static function statuses(): array {
		return array_values( get_post_stati( array( 'public' => true ) ) );
	}
}
