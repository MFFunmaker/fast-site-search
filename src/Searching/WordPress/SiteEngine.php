<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use IkesFastSiteSearch\Language\Domain\Analysis;
use IkesFastSiteSearch\Searching\Domain\Engine;
use IkesFastSiteSearch\Searching\Domain\Synonyms;
use IkesFastSiteSearch\Searching\Domain\Tuning;
use WP_Query;

/**
 * The search engine for a query: as the owner has set it, and as other plugins change it.
 */
final class SiteEngine {

	/** @var array<string, Engine> Memoized unfiltered Engine keyed by analysis signature. */
	private array $default_engines = array();

	/**
	 * @param list<string> $code_fields Those with product numbers.
	 */
	public function __construct(
		private readonly Tuning $tuning,
		private readonly array $code_fields,
	) {}

	public function for( WP_Query $query, Analysis $analysis ): Engine {
		$is_unfiltered = ! has_filter( 'ikes_fast_site_search_weights' )
			&& ! has_filter( 'ikes_fast_site_search_synonyms' )
			&& ! has_filter( 'ikes_fast_site_search_corrects' )
			&& ! has_filter( 'wp_search_stopwords' );
		$sig           = $is_unfiltered ? $analysis->signature() : '';

		if ( $is_unfiltered && isset( $this->default_engines[ $sig ] ) ) {
			return $this->default_engines[ $sig ];
		}

		/**
		 * Filters what each field is worth. A change works at once: the index stays as it is.
		 *
		 * @param array<string, float> $weights By field: title, content, excerpt, author, meta:<key> and
		 *     taxonomy:<name>. "meta:*" and "taxonomy:*" stand for all others of their kind, and "*" for those that
		 *     plugins add. 0 leaves a field out.
		 * @param WP_Query             $query   The search.
		 */
		$weights = (array) apply_filters( 'ikes_fast_site_search_weights', $this->tuning->weights(), $query );
		$weights = array_filter( $weights, fn ( mixed $weight ) => is_numeric( $weight ) && is_finite( (float) $weight ) && $weight >= 0 );

		/**
		 * Filters the synonyms. They hold for all forms of a word and in one direction: add both to have both.
		 *
		 * @param array<string, string[]> $synonyms By word: what else to look for when it is typed. Words and synonyms with
		 *     spaces in them are left out.
		 * @param WP_Query                $query    The search.
		 */
		$synonyms = (array) apply_filters( 'ikes_fast_site_search_synonyms', $this->tuning->others(), $query );
		$synonyms = array_map( fn ( mixed $others ) => array_filter( (array) $others, is_string( ... ) ), $synonyms );

		/**
		 * Filters whether typos are corrected: whether a search looks for the most similar words of the site when the site
		 * doesn't have a word.
		 *
		 * @param bool     $corrects True unless another plugin says something else.
		 * @param WP_Query $query    The search.
		 */
		$corrects = (bool) apply_filters( 'ikes_fast_site_search_corrects', true, $query );

		$engine = new Engine( array_map( floatval( ... ), $weights ), Synonyms::of( $synonyms, $analysis->tokenizer, $analysis->stemmer ), $this->stopwords( $analysis ), $this->code_fields, $corrects );

		if ( $is_unfiltered ) {
			$this->default_engines[ $sig ] = $engine;
		}

		return $engine;
	}

	/**
	 * The words that a post can do without. WordPress has a list of very common ones in every language, and sites can
	 * change it. Single letters are not on it, because WordPress never looks for those.
	 *
	 * @return list<string>
	 */
	private function stopwords( Analysis $analysis ): array {
		static $cached = array();

		// A new one each time: it remembers what it has found, and another site of a network has other words.
		$extractor = new class() extends WP_Query {

			/**
			 * @return array<mixed>
			 */
			public function all(): array {
				return (array) $this->get_search_stopwords();
			}
		};

		$listed = array_filter( $extractor->all(), is_string( ... ) );
		$key    = $analysis->signature() . "\0" . implode( "\0", $listed );

		if ( ! isset( $cached[ $key ] ) ) {
			$cached[ $key ] = array_map( strval( ... ), array_keys( $analysis->tokenizer->count( implode( ' ', array( ...range( 'a', 'z' ), ...$listed ) ) )->counts ) );
		}

		return $cached[ $key ];
	}
}
