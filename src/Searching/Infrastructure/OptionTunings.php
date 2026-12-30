<?php

namespace FastSiteSearch\Searching\Infrastructure;

use FastSiteSearch\Searching\Domain\Tuning;
use FastSiteSearch\Searching\Domain\Tunings;
use Throwable;

/**
 * Keeps the settings in one small option, which WordPress reads with all others at the start of a request.
 */
final readonly class OptionTunings implements Tunings {

	public const string OPTION = 'fast_site_search_tuning';

	public function current(): Tuning {
		$saved = get_option( self::OPTION );

		try {
			return is_array( $saved ) ? new Tuning( $saved['weights'] ?? array(), $saved['synonyms'] ?? array() ) : new Tuning();
		} catch ( Throwable ) {
			// Something else has written to it. Searching goes on as if nothing was set.
			return new Tuning();
		}
	}

	public function save( Tuning $tuning ): void {
		update_option(
			self::OPTION,
			array(
				'weights'  => $tuning->changed_weights,
				'synonyms' => $tuning->synonyms,
			),
			true
		);
	}
}
