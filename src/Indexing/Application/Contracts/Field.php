<?php

namespace IkesFastSiteSearch\Indexing\Application\Contracts;

/**
 * The names of the parts of a post that are indexed apart, so that searching and administration speak the same field
 * language as the index.
 */
final readonly class Field {

	public const string TITLE   = 'title';
	public const string CONTENT = 'content';
	public const string EXCERPT = 'excerpt';
	public const string AUTHOR  = 'author';
	public const string SKU     = 'meta:_sku';

	public static function meta( string $key ): string {
		return "meta:$key";
	}

	public static function taxonomy( string $taxonomy ): string {
		return "taxonomy:$taxonomy";
	}

	public static function is_meta( string $field ): bool {
		return str_starts_with( $field, 'meta:' );
	}

	public static function is_taxonomy( string $field ): bool {
		return str_starts_with( $field, 'taxonomy:' );
	}

	/**
	 * Whether everybody sees this part of a post, even of one that only members may read.
	 */
	public static function is_open( string $field ): bool {
		return $field === self::TITLE || $field === self::AUTHOR || self::is_taxonomy( $field );
	}

	public static function key( string $field ): string {
		$at = strpos( $field, ':' );

		return $at === false ? '' : substr( $field, $at + 1 );
	}
}
