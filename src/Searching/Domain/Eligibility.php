<?php

namespace IkesFastSiteSearch\Searching\Domain;

/**
 * Which posts can be results of a search, whatever is in them: only products, or only posts of last year.
 */
interface Eligibility {

	/**
	 * Whether posts of a type and status can be results at all.
	 */
	public function allows( string $type, string $status ): bool;

	/**
	 * Leaves out the posts that can't be results.
	 *
	 * @param array<int, float> $scores By post, only of types and statuses that are allowed.
	 *
	 * @return array<int, float>
	 */
	public function filter( array $scores ): array;
}
