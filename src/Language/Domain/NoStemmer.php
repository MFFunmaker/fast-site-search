<?php

namespace FastSiteSearch\Language\Domain;

/**
 * For languages without a stemmer: every word is its own stem.
 */
final readonly class NoStemmer implements Stemmer {

	public function stem( string $term ): string {
		return $term;
	}
}
