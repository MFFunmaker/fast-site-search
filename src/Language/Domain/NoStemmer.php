<?php

namespace IkesFastSiteSearch\Language\Domain;

/**
 * For languages without a stemmer: every word is its own stem.
 */
final readonly class NoStemmer implements Stemmer {

	public function name(): string {
		return 'none';
	}

	public function stem( string $term ): string {
		return $term;
	}
}
