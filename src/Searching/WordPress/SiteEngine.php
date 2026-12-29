<?php

namespace FastSiteSearch\Searching\WordPress;

use FastSiteSearch\Searching\Domain\Engine;
use WP_Query;

/**
 * The search engine a query uses: the default one, as the site's filters change it.
 */
final readonly class SiteEngine {

	private const array WEIGHTS = array(
		'title'      => 10,
		'meta:_sku'  => 10,
		'taxonomy:*' => 4,
		'excerpt'    => 3,
		'meta:*'     => 2,
		'content'    => 1,
		'author'     => 1,
	);

	public function for( WP_Query $query ): Engine {
		/**
		 * Filters what each field is worth. A change works at once: the index stays as it is.
		 *
		 * @param array<string, float> $weights By field: title, content, excerpt, author, meta:<key> and
		 *     taxonomy:<name>. "meta:*" and "taxonomy:*" stand for all others. 0 leaves a field out.
		 * @param WP_Query             $query   The search.
		 */
		$weights = (array) apply_filters( 'fast_site_search_weights', self::WEIGHTS, $query );

		/**
		 * Filters the synonyms. Write words in lowercase and without accents.
		 *
		 * @param array<string, string[]> $synonyms By word: what else to look for when it is typed.
		 * @param WP_Query                $query    The search.
		 */
		$synonyms = (array) apply_filters( 'fast_site_search_synonyms', array(), $query );

		return new Engine( $weights, $synonyms );
	}
}
