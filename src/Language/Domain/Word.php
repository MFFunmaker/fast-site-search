<?php

namespace FastSiteSearch\Language\Domain;

/**
 * A word as it was written: one term, or several joined by punctuation, such as "wi-fi" or "AB-1234".
 */
final readonly class Word {

	/**
	 * @param non-empty-list<string> $terms  Its terms: "wi" and "fi".
	 * @param string|null            $joined All of them as one term, "wifi", when people may write it so.
	 */
	public function __construct(
		public array $terms,
		public ?string $joined = null,
	) {}
}
