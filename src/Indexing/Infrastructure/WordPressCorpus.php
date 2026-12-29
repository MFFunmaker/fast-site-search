<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use FastSiteSearch\Indexing\Domain\Corpus;

/**
 * What the current site wants to have indexed.
 */
final readonly class WordPressCorpus {

	public function current(): Corpus {
		// Media has no status of its own that says who may see it, so visitors don't find it in WordPress either.
		$types = array_values( array_diff( get_post_types( array( 'exclude_from_search' => false ) ), array( 'attachment' ) ) );

		/**
		 * Filters the post types that are indexed. A new index is made after a change.
		 *
		 * @param list<string> $types By default those that WordPress searches, except media.
		 */
		$types = (array) apply_filters( 'fast_site_search_post_types', $types );

		/**
		 * Filters the taxonomies whose terms are indexed with their posts. A new index is made after a change.
		 *
		 * @param list<string> $taxonomies By default the public ones.
		 */
		$taxonomies = (array) apply_filters( 'fast_site_search_taxonomies', array_values( get_taxonomies( array( 'public' => true ) ) ) );

		/**
		 * Filters the custom fields that are indexed. A new index is made after a change.
		 *
		 * @param list<string> $keys Meta keys. By default only the product code that shops use.
		 */
		$meta_keys = (array) apply_filters( 'fast_site_search_meta_keys', array( '_sku' ) );

		return new Corpus( self::names( $types ), array_values( get_post_stati( array( 'public' => true ) ) ), self::names( $taxonomies ), self::names( $meta_keys ) );
	}

	/**
	 * @param array<mixed> $names From a filter.
	 *
	 * @return list<string>
	 */
	private static function names( array $names ): array {
		return array_values( array_filter( $names, fn ( mixed $name ) => is_string( $name ) && $name !== '' && mb_check_encoding( $name, 'UTF-8' ) ) );
	}
}
