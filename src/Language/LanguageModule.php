<?php

namespace IkesFastSiteSearch\Language;

use IkesFastSiteSearch\Language\Domain\Analysis;
use IkesFastSiteSearch\Language\Domain\EnglishStemmer;
use IkesFastSiteSearch\Language\Domain\NoStemmer;
use IkesFastSiteSearch\Language\Domain\Stemmer;
use IkesFastSiteSearch\Language\Domain\Tokenizer;
use IkesFastSiteSearch\Language\Infrastructure\WordPressAccentFolder;

/**
 * Turns text into terms, the same way for posts and for searches.
 */
final class LanguageModule {

	/** @var array<string, Analysis> Request-local memoized analyses keyed by locale when no stemmer filter is hooked. */
	private array $analyses = array();

	/**
	 * The language that the current site is written in. This is the site's setting, and not get_locale(), which plugins
	 * change for each request and which stays the same after switch_to_blog().
	 */
	public function site_locale(): string {
		$locale = get_option( 'WPLANG' );

		// A network may set one language for all of its sites, and wp-config.php for one site.
		if ( $locale === false && is_multisite() ) {
			$locale = get_site_option( 'WPLANG' );
		}

		if ( $locale === false && defined( 'WPLANG' ) ) {
			$locale = WPLANG;
		}

		return is_string( $locale ) && $locale !== '' ? $locale : 'en_US';
	}

	public function analysis( string $locale ): Analysis {
		$has_filter = has_filter( 'ikes_fast_site_search_stemmer' );

		if ( ! $has_filter && isset( $this->analyses[ $locale ] ) ) {
			return $this->analyses[ $locale ];
		}

		$stemmer = str_starts_with( $locale, 'en' ) ? new EnglishStemmer() : new NoStemmer();

		/**
		 * Filters how the forms of a word are reduced to one stem. The index is made again when the stemmer's name changes.
		 *
		 * @param Stemmer $stemmer English has one. Other languages get one that leaves every word as it is.
		 * @param string  $locale  Such as "en_US".
		 */
		$filtered = $has_filter ? apply_filters( 'ikes_fast_site_search_stemmer', $stemmer, $locale ) : $stemmer;
		$analysis = new Analysis( $locale, new Tokenizer( new WordPressAccentFolder( $locale ), $locale ), $filtered instanceof Stemmer ? $filtered : $stemmer );

		if ( ! $has_filter ) {
			$this->analyses[ $locale ] = $analysis;
		}

		return $analysis;
	}
}
