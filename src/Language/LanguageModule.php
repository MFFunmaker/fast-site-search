<?php

namespace FastSiteSearch\Language;

use FastSiteSearch\Language\Domain\EnglishStemmer;
use FastSiteSearch\Language\Domain\NoStemmer;
use FastSiteSearch\Language\Domain\Stemmer;
use FastSiteSearch\Language\Domain\Tokenizer;
use FastSiteSearch\Language\Infrastructure\WordPressAccentFolder;

/**
 * Turns text into terms, the same way for posts and for searches.
 */
final readonly class LanguageModule {

	public function tokenizer(): Tokenizer {
		return new Tokenizer( new WordPressAccentFolder() );
	}

	public function stemmer(): Stemmer {
		return str_starts_with( get_locale(), 'en' ) ? new EnglishStemmer() : new NoStemmer();
	}
}
