<?php

namespace IkesFastSiteSearch\Searching\Application\Contracts;

/**
 * One result of a search that was tried out.
 */
final readonly class PreviewedPost {

	/**
	 * @param int|null $before   Its place with the settings that visitors have now, from 1, or null when it is not near the
	 *     top there.
	 * @param array<int, array<int, array<string, array<string, float>>>> $evidence By clause, reading, closeness of the
	 *     terms and field: how much of them the post has.
	 */
	public function __construct(
		public int $id,
		public ?int $before,
		public array $evidence,
	) {}
}
