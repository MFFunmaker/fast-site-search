<?php

/**
 * Unit tests run without WordPress, so Domain and Application code that calls it also fails here.
 */

use IkesFastSiteSearch\Language\Domain\AccentFolder;
use IkesFastSiteSearch\Language\Domain\Analysis;
use IkesFastSiteSearch\Language\Domain\EnglishStemmer;
use IkesFastSiteSearch\Language\Domain\NoStemmer;
use IkesFastSiteSearch\Language\Domain\Tokenizer;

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

/**
 * @param iterable<int|string, array{int, array<int, int>, array<int, int>|null, array<int, int>}> $lists As the index gives them.
 *
 * @return list<array{int, int}> The post and the code of each occurrence, in the same order.
 */
function occurrences_in( iterable $lists ): array {
	$all = array();

	foreach ( $lists as [ $post_id, $steps, $numbers, $codes ] ) {
		foreach ( $steps as $i => $step ) {
			$post_id += $step;
			$all[]    = array( $post_id, $numbers === null ? $codes[ $i ] : $codes[ $numbers[ $i ] ] );
		}
	}

	return $all;
}
