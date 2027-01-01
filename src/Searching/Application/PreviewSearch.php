<?php

namespace IkesFastSiteSearch\Searching\Application;

use IkesFastSiteSearch\Searching\Application\Contracts\Preview;
use IkesFastSiteSearch\Searching\Application\Contracts\PreviewedPost;
use IkesFastSiteSearch\Searching\Domain\Breadth;
use IkesFastSiteSearch\Searching\Domain\Eligibility;
use IkesFastSiteSearch\Searching\Domain\Engine;
use IkesFastSiteSearch\Searching\Domain\Findings;
use IkesFastSiteSearch\Searching\Domain\Occurrences;
use IkesFastSiteSearch\Searching\Domain\Relevance;

/**
 * Tries a search with other settings, and tells what that changes and why each post is found.
 */
final readonly class PreviewSearch {

	/** A post that is further down now counts as new. Nobody looks that far. */
	private const int COMPARED = 50;

	public function __construct(
		private SearchPosts $search_posts,
		private FindContenders $find_contenders,
		private Occurrences $occurrences,
	) {}

	/**
	 * @param Engine            $tried      With the settings to try.
	 * @param Engine            $current    With those that visitors have.
	 * @param Eligibility       $allowed    What could be found with the settings to try.
	 * @param Eligibility       $found      What visitors can find now.
	 * @param int               $count      How many results to show.
	 * @param list<string>|null $contend_by The fields that may get another weight next, if the posts that this could bring
	 *     to the top are wanted as well.
	 *
	 * @return Preview|null Null when there is not one word in the search.
	 */
	public function __invoke( string $search, Engine $tried, Engine $current, Eligibility $allowed, Eligibility $found, int $count, ?array $contend_by = null ): ?Preview {
		$start        = hrtime( true );
		$ranking      = ( $this->search_posts )( $search, $tried, $allowed, most: max( $count, FindContenders::BEST ) );
		$best         = $ranking?->best( 0, $count ) ?? array();
		$milliseconds = ( hrtime( true ) - $start ) / 1e6;

		if ( ! $ranking ) {
			return null;
		}

		$others   = $contend_by === null ? new Contenders( array(), false ) : ( $this->find_contenders )( $search, $ranking, $tried, $allowed, $contend_by );
		$posts    = array_values( array_unique( array( ...$best, ...$others->posts ) ) );
		$before   = array_flip( ( $this->search_posts )( $search, $current, $found, most: self::COMPARED )?->best( 0, self::COMPARED ) ?? array() );
		$findings = new Findings( $this->occurrences );
		$evidence = $findings->evidence( $ranking, $posts, $tried );
		$fields   = Findings::fields( $evidence );

		return new Preview(
			array_map( fn ( int $id ) => new PreviewedPost( $id, isset( $before[ $id ] ) ? $before[ $id ] + 1 : null, $evidence[ $id ] ), $posts ),
			$ranking->total(),
			$milliseconds,
			$ranking->corrections(),
			$ranking->terms(),
			array_combine( $fields, array_map( $tried->weight( ... ), $fields ) ),
			$ranking->rarities,
			$ranking->needed,
			$ranking->leading,
			Relevance::SATURATION,
			Breadth::BEST_FIRST->enough(),
			$others->are_all,
		);
	}
}
