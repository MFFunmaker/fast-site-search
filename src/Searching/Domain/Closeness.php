<?php

namespace FastSiteSearch\Searching\Domain;

/**
 * How near a term is to the word that was typed. An occurrence of a less near term counts for less.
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
}
