<?php

namespace IkesFastSiteSearch\Indexing\Domain;

/**
 * What the owner of a site has chosen to have found. Everything else is as on any site, so a post type that a plugin adds
 * later is found too.
 */
final readonly class Selection {

	/** @var list<string> Post types that nobody should find. */
	public array $left_out_types;

	/** @var list<string> Custom fields to search as well. */
	public array $meta_keys;

	/**
	 * @param array<string> $left_out_types
	 * @param array<string> $meta_keys
	 */
	public function __construct( array $left_out_types = array(), array $meta_keys = array() ) {
		$this->left_out_types = self::names( $left_out_types );
		$this->meta_keys      = self::names( $meta_keys );
	}

	public function equals( self $other ): bool {
		return $this->left_out_types === $other->left_out_types && $this->meta_keys === $other->meta_keys;
	}

	/**
	 * @param array<string> $names
	 *
	 * @return list<string>
	 */
	private static function names( array $names ): array {
		$names = array_unique( array_filter( array_map( trim( ... ), $names ), fn ( string $name ) => $name !== '' ) );
		sort( $names );

		return $names;
	}
}
