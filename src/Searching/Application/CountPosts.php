<?php

namespace IkesFastSiteSearch\Searching\Application;

use IkesFastSiteSearch\Language\Domain\Analysis;
use IkesFastSiteSearch\Searching\Domain\Dictionary;
use IkesFastSiteSearch\Searching\Domain\KnownTerm;
use IkesFastSiteSearch\Searching\Domain\Occurrences;

/**
 * Counts the posts that have a word, in any of its forms.
 */
final readonly class CountPosts {

	public function __construct(
		private Analysis $analysis,
		private Dictionary $dictionary,
		private Occurrences $occurrences,
	) {}

	/**
	 * @param list<string> $written
	 *
	 * @return array<int|string, int> By word, as it was written. Something that is not one word is in no post.
	 */
	public function __invoke( array $written ): array {
		$stems = array();

		foreach ( $written as $word ) {
			$words          = $this->analysis->tokenizer->words( $word );
			$stems[ $word ] = count( $words ) === 1 ? $this->analysis->stemmer->stem( $words[0]->whole ?? $words[0]->terms[0] ) : '';
		}

		$forms = array();

		foreach ( $this->dictionary->with_stems( array_values( array_unique( array_filter( $stems, fn ( string $stem ) => $stem !== '' ) ) ) ) as $known ) {
			$forms[ $known->stem ][] = $known;
		}

		$terms_to_load = array();

		foreach ( $forms as $stem_forms ) {
			if ( count( $stem_forms ) >= 2 ) {
				array_push( $terms_to_load, ...array_column( $stem_forms, 'text' ) );
			}
		}

		if ( $terms_to_load ) {
			$this->occurrences->load( $terms_to_load );
		}

		$counts = array();

		return array_map(
			function ( string $stem ) use ( $forms, &$counts ): int {
				return $counts[ $stem ] ??= $this->posts_with( $forms[ $stem ] ?? array() );
			},
			$stems
		);
	}

	/**
	 * @param list<KnownTerm> $forms
	 */
	private function posts_with( array $forms ): int {
		if ( count( $forms ) < 2 ) {
			return $forms ? $forms[0]->posts : 0;
		}

		$posts = array();

		foreach ( $this->occurrences->of( array_column( $forms, 'text' ) ) as [ $post_id, $steps ] ) {
			foreach ( $steps as $step ) {
				$post_id          += $step;
				$posts[ $post_id ] = true;
			}
		}

		return count( $posts );
	}
}
