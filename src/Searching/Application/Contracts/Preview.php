<?php

namespace IkesFastSiteSearch\Searching\Application\Contracts;

/**
 * What a search would find with other settings, and all that it takes to rank these posts again for other weights:
 *
 * A post's score is the sum over the clauses, each with its rarity times c * s / ( saturation + s ). Here s is the sum over
 * the fields of weight times amount, and c the closeness of the nearest terms with a sum above 0. The best reading of a
 * clause counts. Posts with every needed clause are the only results if there are enough of them, and otherwise all with
 * at least one of the leading clauses.
 */
final readonly class Preview {

	/**
	 * @param list<PreviewedPost>             $posts        The first results, and after them those that other weights could
	 *     bring there, if they were asked for.
	 * @param int                             $total        How many results there are.
	 * @param float                           $milliseconds How long it took to find them.
	 * @param array<int|string, list<string>> $corrections  By misspelled word: what was looked for instead.
	 * @param list<string>                    $terms        Every term that a post could be found by.
	 * @param array<string, float>            $weights      What each field is worth that these posts have a term in.
	 * @param list<float>                     $rarities     By clause.
	 * @param int                             $needed       How many of the clauses, from the first, a post is asked to have.
	 * @param int                             $leading      How many of those bring in posts that meet no other one.
	 * @param float                           $saturation   How soon more of a word stops mattering.
	 * @param int                             $enough       So many posts with every needed clause are enough.
	 * @param bool                            $has_all      Whether these are all posts that could be found with any weights.
	 */
	public function __construct(
		public array $posts,
		public int $total,
		public float $milliseconds,
		public array $corrections,
		public array $terms,
		public array $weights,
		public array $rarities,
		public int $needed,
		public int $leading,
		public float $saturation,
		public int $enough,
		public bool $has_all,
	) {}
}
