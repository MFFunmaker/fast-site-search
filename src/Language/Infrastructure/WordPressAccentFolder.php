<?php

namespace FastSiteSearch\Language\Infrastructure;

use FastSiteSearch\Language\Domain\AccentFolder;

final readonly class WordPressAccentFolder implements AccentFolder {

	public function fold( string $text ): string {
		return remove_accents( $text );
	}
}
