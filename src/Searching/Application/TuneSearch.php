<?php

namespace IkesFastSiteSearch\Searching\Application;

use IkesFastSiteSearch\Language\Domain\Tokenizer;
use IkesFastSiteSearch\Searching\Domain\Synonyms;
use IkesFastSiteSearch\Searching\Domain\Tuning;
use IkesFastSiteSearch\Searching\Domain\Tunings;

/**
 * Sets the site's search as its owner wants it.
 */
final readonly class TuneSearch {

	public function __construct(
		private Tunings $tunings,
		private Tokenizer $tokenizer,
	) {}

	/**
	 * @return list<string> The words that can't be synonyms. If there are any, nothing is saved.
	 */
	public function __invoke( Tuning $tuning ): array {
		$unusable = array_values( array_unique( array_filter( array_merge( ...$tuning->synonyms ), fn ( string $word ) => ! Synonyms::accepts( $word, $this->tokenizer ) ) ) );

		if ( ! $unusable ) {
			$this->tunings->save( $tuning );
		}

		return $unusable;
	}
}
