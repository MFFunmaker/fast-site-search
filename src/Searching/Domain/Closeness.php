<?php

namespace IkesFastSiteSearch\Searching\Domain;

/**
 * How near a term is to the word that was typed. A post with a less near term gets less for it, however often it has it.
 */
enum Closeness {

	case SAME;
	case OTHER_FORM;
	case SYNONYM;
	case BEGINNING;
	case MISSPELLED;

	public function weight(): float {
		return match ( $this ) {
			self::SAME       => 1.0,
			self::OTHER_FORM => 0.8,
			self::SYNONYM    => 0.8,
			self::BEGINNING  => 0.5,
			self::MISSPELLED => 0.5,
		};
	}

	/**
	 * Whether the term surely means the word. The others are guesses.
	 */
	public function is_certain(): bool {
		return match ( $this ) {
			self::SAME, self::OTHER_FORM, self::SYNONYM => true,
			self::BEGINNING, self::MISSPELLED           => false,
		};
	}
}
