<?php

namespace IkesFastSiteSearch\Language\Domain;

/**
 * How text of one language becomes terms and stems. A post and a search can only meet when both went through the same
 * analysis, so an index remembers which one made it.
 */
final readonly class Analysis {

	public function __construct(
		public string $locale,
		public Tokenizer $tokenizer,
		public Stemmer $stemmer,
	) {}

	/**
	 * Differs whenever an index made with the other analysis has other terms.
	 */
	public function signature(): string {
		return "$this->locale {$this->tokenizer->name()} {$this->stemmer->name()}";
	}
}
