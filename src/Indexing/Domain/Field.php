<?php

namespace FastSiteSearch\Indexing\Domain;

/**
 * The names of the parts of a post that are indexed apart, so that a search engine can weigh each one.
 */
final readonly class Field {

	public const string TITLE   = 'title';
	public const string CONTENT = 'content';
	public const string EXCERPT = 'excerpt';
	public const string AUTHOR  = 'author';

	public static function meta( string $key ): string {
		return "meta:$key";
	}

	public static function taxonomy( string $taxonomy ): string {
		return "taxonomy:$taxonomy";
	}
}
