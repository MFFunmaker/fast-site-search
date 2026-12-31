<?php

namespace IkesFastSiteSearch\Language\Domain;

/**
 * Reduces the forms of a word to one stem, so "rifles" finds "rifle". The stem need not be a word itself.
 */
interface Stemmer {

	/**
	 * Names these exact rules. An index made with other rules has other stems, and has to be made again.
	 */
	public function name(): string;

	public function stem( string $term ): string;
}
