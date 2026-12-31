<?php

namespace Tests\Fakes;

use IkesFastSiteSearch\Searching\Domain\Eligibility;

/**
 * Lets a search find only some types and statuses, and not some posts.
 */
final readonly class SomePosts implements Eligibility {

	/**
	 * @param list<string> $types
	 * @param list<string> $statuses
	 * @param list<int>    $left_out Post IDs.
	 */
	public function __construct(
		private array $types = array( 'post', 'page' ),
		private array $statuses = array( 'publish' ),
		private array $left_out = array(),
	) {}

	public function allows( string $type, string $status ): bool {
		return in_array( $type, $this->types, true ) && in_array( $status, $this->statuses, true );
	}

	public function filter( array $scores ): array {
		return array_diff_key( $scores, array_flip( $this->left_out ) );
	}
}
