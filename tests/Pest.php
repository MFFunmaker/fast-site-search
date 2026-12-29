<?php

/**
 * Unit tests run without WordPress, so Domain and Application code that calls it also fails here.
 */

use FastSiteSearch\Language\Domain\AccentFolder;
use FastSiteSearch\Language\Domain\Analysis;
use FastSiteSearch\Language\Domain\EnglishStemmer;
use FastSiteSearch\Language\Domain\NoStemmer;
use FastSiteSearch\Language\Domain\Tokenizer;

/**
 * How text is read, without WordPress's rules for accents.
 */
function analysis( string $locale = 'en_US' ): Analysis {
	$accents = new class() implements AccentFolder {
		public function fold( string $text ): string {
			return strtr( $text, array( 'é' => 'e', 'É' => 'E', 'ü' => 'u', 'Ü' => 'U' ) );
		}
	};

	return new Analysis( $locale, new Tokenizer( $accents, $locale ), str_starts_with( $locale, 'en' ) ? new EnglishStemmer() : new NoStemmer() );
}
