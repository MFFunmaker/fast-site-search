<?php

namespace IkesFastSiteSearch\Language\Infrastructure;

use IkesFastSiteSearch\Language\Domain\AccentFolder;

/**
 * WordPress's rules for Latin letters. They differ by language: "ü" is "ue" in German and "u" elsewhere.
 */
final readonly class WordPressAccentFolder implements AccentFolder {

	/**
	 * @param string $locale The language of the index, which need not be that of the current request.
	 */
	public function __construct(
		private string $locale,
	) {}

	public function fold( string $text ): string {
		return remove_accents( $text, $this->locale );
	}
}
