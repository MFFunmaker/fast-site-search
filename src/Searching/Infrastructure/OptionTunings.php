<?php

namespace IkesFastSiteSearch\Searching\Infrastructure;

use IkesFastSiteSearch\Searching\Domain\Tuning;
use IkesFastSiteSearch\Searching\Domain\Tunings;
use Throwable;

/**
 * Keeps the settings in one small option, which WordPress reads with all others at the start of a request.
 */
final readonly class OptionTunings implements Tunings {

	public const string OPTION = 'ikes_fast_site_search_tuning';

	/**
	 * @param array<string, float> $usual What the fields are worth that other plugins add, as long as the owner hasn't
	 *     changed it.
	 */
	public function __construct(
		private array $usual,
	) {}

	public function current(): Tuning {
		$saved = get_option( self::OPTION );

		try {
			return is_array( $saved ) ? new Tuning( $saved['weights'] ?? array(), $saved['synonyms'] ?? array(), $this->usual ) : new Tuning( usual: $this->usual );
		} catch ( Throwable ) {
			// Something else has written to it. Searching goes on as if nothing was set.
			return new Tuning( usual: $this->usual );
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
