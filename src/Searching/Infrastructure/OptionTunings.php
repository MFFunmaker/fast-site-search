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

	/** @var array<string, float> Normalized add-on default weights aligned to the whole-number settings slider scale. */
	private array $usual;

	/**
	 * @param array<string, float> $usual What the fields are worth that other plugins add, as long as the owner hasn't
	 *     changed it.
	 */
	public function __construct( array $usual ) {
		// The settings page sliders only show whole numbers; keep positive fractional add-on weights searchable (>= 1.0).
		$this->usual = array_map(
			static fn ( float $weight ): float => is_finite( $weight ) && $weight > 0.0 ? min( (float) Tuning::MOST, max( 1.0, round( $weight ) ) ) : 0.0,
			$usual
		);
	}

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
