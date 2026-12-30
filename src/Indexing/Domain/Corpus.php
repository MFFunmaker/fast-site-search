<?php

namespace FastSiteSearch\Indexing\Domain;

/**
 * What of a site is in its index: the posts that every visitor may read, of these types, and these parts of them.
 */
final readonly class Corpus {

	/** @var list<string> */
	public array $types;

	/** @var list<string> */
	public array $statuses;

	/** @var list<string> */
	public array $taxonomies;

	/** @var list<string> */
	public array $meta_keys;

	/**
	 * @param array<string> $types
	 * @param array<string> $statuses
	 * @param array<string> $taxonomies
	 * @param array<string> $meta_keys
	 */
	public function __construct( array $types, array $statuses, array $taxonomies, array $meta_keys ) {
		$this->types      = self::sorted( $types );
		$this->statuses   = self::sorted( $statuses );
		$this->taxonomies = self::sorted( $taxonomies );
		$this->meta_keys  = self::sorted( $meta_keys );
	}

	public function equals( self $other ): bool {
		return $this->types === $other->types
			&& $this->statuses === $other->statuses
			&& $this->taxonomies === $other->taxonomies
			&& $this->meta_keys === $other->meta_keys;
	}

	/**
	 * Two sites that name the same things in another order have the same corpus.
	 *
	 * @param array<string> $names
	 *
	 * @return list<string>
	 */
	private static function sorted( array $names ): array {
		$names = array_unique( array_map( strval( ... ), $names ) );
		sort( $names );

		return $names;
	}
}
