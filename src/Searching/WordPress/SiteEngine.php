<?php

namespace FastSiteSearch\Searching\WordPress;

use FastSiteSearch\Language\Domain\Analysis;
use FastSiteSearch\Searching\Domain\Engine;
use FastSiteSearch\Searching\Domain\Synonyms;
use WP_Query;

/**
 * The search engine for a query: the default one, as the site's filters change it.
 */
final readonly class SiteEngine {

	/**
	 * Only the title's weight comes from measurements: 5 ranked best over four collections of judged searches, which had
	 * no other fields.
	 */
	private const array WEIGHTS = array(
		'title'      => 5,
		'meta:_sku'  => 5,
		'taxonomy:*' => 3,
		'excerpt'    => 2,
		'meta:*'     => 1,
		'content'    => 1,
		'author'     => 1,
		'*'          => 1,
	);

	public function for( WP_Query $query, Analysis $analysis ): Engine {
		/**
		 * Filters what each field is worth. A change works at once: the index stays as it is.
		 *
		 * @param array<string, float> $weights By field: title, content, excerpt, author, meta:<key> and
		 *     taxonomy:<name>. "meta:*" and "taxonomy:*" stand for all others of their kind, and "*" for those that
		 *     plugins add. 0 leaves a field out.
		 * @param WP_Query             $query   The search.
		 */
		$weights = (array) apply_filters( 'fast_site_search_weights', self::WEIGHTS, $query );
		$weights = array_filter( $weights, fn ( mixed $weight ) => is_numeric( $weight ) && is_finite( (float) $weight ) && $weight >= 0 );

		/**
		 * Filters the synonyms. They hold for all forms of a word and in one direction: add both to have both.
		 *
		 * @param array<string, string[]> $synonyms By word: what else to look for when it is typed. Words and synonyms with
		 *     spaces in them are left out.
		 * @param WP_Query                $query    The search.
		 */
		$synonyms = (array) apply_filters( 'fast_site_search_synonyms', array(), $query );
		$synonyms = array_map( fn ( mixed $others ) => array_filter( (array) $others, is_string( ... ) ), $synonyms );

		return new Engine( array_map( floatval( ... ), $weights ), Synonyms::of( $synonyms, $analysis->tokenizer, $analysis->stemmer ), $this->stopwords( $analysis ) );
	}

	/**
	 * The words that a post can do without. WordPress has a list of very common ones in every language, and sites can
	 * change it. Single letters are not on it, because WordPress never looks for those.
	 *
	 * @return list<string>
	 */
	private function stopwords( Analysis $analysis ): array {
		$words = new class() extends WP_Query {

			/**
			 * @return array<mixed>
			 */
			public function all(): array {
				return (array) $this->get_search_stopwords();
			}
		};

		$listed = array_filter( $words->all(), is_string( ... ) );

		return array_map( strval( ... ), array_keys( $analysis->tokenizer->count( implode( ' ', array( ...range( 'a', 'z' ), ...$listed ) ) )->counts ) );
	}
}
