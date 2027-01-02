<?php

namespace IkesFastSiteSearch\Searching\Domain;

use Closure;

/**
 * All posts of some types, but those that the owner has left out.
 */
final readonly class PostsOfTypes implements Eligibility {

	/**
	 * @param list<string>                                       $types
	 * @param Closure( array<int, float> ): array<int, float>|null $without Takes those that are left out from posts with scores.
	 */
	public function __construct(
		private array $types,
		private ?Closure $without = null,
	) {}

	public function allows( string $type, string $status ): bool {
		return in_array( $type, $this->types, true );
	}

	public function filter( array $scores ): array {
		return $this->without ? ( $this->without )( $scores ) : $scores;
	}
}
