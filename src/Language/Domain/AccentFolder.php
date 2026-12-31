<?php

namespace IkesFastSiteSearch\Language\Domain;

/**
 * Writes accented letters without their accents, so "cafe" finds "café".
 */
interface AccentFolder {

	public function fold( string $text ): string;
}
