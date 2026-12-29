<?php

namespace FastSiteSearch\Language\Domain;

/**
 * Reduces the forms of a word to one stem, so "rifles" finds "rifle". The stem need not be a word itself.
 */
interface Stemmer {

	public function stem( string $term ): string;
}
