<?php

namespace IkesFastSiteSearch\Searching\Domain;

/**
 * All posts of some types.
 */
final readonly class PostsOfTypes implements Eligibility {

	/**
	 * @param list<string> $types
	 */
	public function __construct(
		private array $types,
	) {}

	public function allows( string $type, string $status ): bool {
		return in_array( $type, $this->types, true );
	}

	public function filter( array $scores ): array {
		return $scores;
	}
}
