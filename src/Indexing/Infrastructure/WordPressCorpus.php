<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Application\Contracts\AddedField;
use IkesFastSiteSearch\Indexing\Domain\Corpus;
use IkesFastSiteSearch\Indexing\Domain\Selection;

/**
 * What the current site wants to have indexed.
 */
final readonly class WordPressCorpus {

	/**
	 * @param list<string> $influences What decides about the text of posts, besides the fields that other plugins add.
	 */
	public function __construct(
		private Selection $selection,
		private array $influences = array(),
	) {}

	/**
	 * @return list<string> The post types that WordPress searches, except media. Media has no status of its own that says
	 *     who may see it, so visitors don't find it in WordPress either.
	 */
	public static function searchable_types(): array {
		return array_values( array_diff( get_post_types( array( 'exclude_from_search' => false ) ), array( 'attachment' ) ) );
	}

	public function current(): Corpus {
		$types = array_values( array_diff( self::searchable_types(), $this->selection->left_out_types ) );

		/**
		 * Filters the post types that are indexed. A new index is made after a change.
		 *
		 * @param list<string> $types Those that WordPress searches, except media and what the owner has left out.
		 */
		$types = (array) apply_filters( 'ikes_fast_site_search_post_types', $types );

		/**
		 * Filters the taxonomies whose terms are indexed with their posts. A new index is made after a change.
		 *
		 * @param list<string> $taxonomies By default the public ones.
		 */
		$taxonomies = (array) apply_filters( 'ikes_fast_site_search_taxonomies', array_values( get_taxonomies( array( 'public' => true ) ) ) );

		/**
		 * Filters the custom fields that are indexed. A new index is made after a change.
		 *
		 * @param list<string> $keys Meta keys: the product code that shops use, and those that the owner has added.
		 */
		$meta_keys = (array) apply_filters( 'ikes_fast_site_search_meta_keys', array_values( array_unique( array( '_sku', ...$this->selection->meta_keys ) ) ) );

		return new Corpus(
			self::names( $types ),
			array_values( get_post_stati( array( 'public' => true ) ) ),
			self::names( $taxonomies ),
			self::names( $meta_keys ),
			array( ...$this->influences, ...array_map( fn ( AddedField $field ) => "$field->name:$field->version", AddedFields::all() ) ),
		);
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
