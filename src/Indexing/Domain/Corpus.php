<?php

namespace IkesFastSiteSearch\Indexing\Domain;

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

	/** @var list<string> */
	public array $influences;

	/**
	 * @param array<string> $types
	 * @param array<string> $statuses
	 * @param array<string> $taxonomies
	 * @param array<string> $meta_keys
	 * @param array<string> $influences What else decides about the text of posts, such as "barcodes:1" for the first version
	 *     of a field that another plugin adds. With other influences the posts have to be read again.
	 */
	public function __construct( array $types, array $statuses, array $taxonomies, array $meta_keys, array $influences = array() ) {
		$this->types      = self::sorted( $types );
		$this->statuses   = self::sorted( $statuses );
		$this->taxonomies = self::sorted( $taxonomies );
		$this->meta_keys  = self::sorted( $meta_keys );
		$this->influences = self::sorted( $influences );
	}

	public function equals( self $other ): bool {
		return $this->types === $other->types
			&& $this->statuses === $other->statuses
			&& $this->taxonomies === $other->taxonomies
			&& $this->meta_keys === $other->meta_keys
			&& $this->influences === $other->influences;
	}

	/**
	 * Whether the owner has chosen the same for both.
	 */
	public function has_choice_of( self $other ): bool {
		return $this->types === $other->types && $this->meta_keys === $other->meta_keys;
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
