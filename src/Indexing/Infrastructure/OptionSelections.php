<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Domain\Selection;
use IkesFastSiteSearch\Indexing\Domain\Selections;
use Throwable;

/**
 * Keeps the choice in an option. Only work on the index needs it, so other requests don't read it.
 */
final readonly class OptionSelections implements Selections {

	public const string OPTION = 'ikes_fast_site_search_selection';

	public function current(): Selection {
		$saved = get_option( self::OPTION );

		try {
			return is_array( $saved ) ? new Selection( $saved['left_out_types'] ?? array(), $saved['meta_keys'] ?? array() ) : new Selection();
		} catch ( Throwable ) {
			// Something else has written to it. The index goes on as if nothing was chosen.
			return new Selection();
		}
	}

	public function save( Selection $selection ): void {
		update_option(
			self::OPTION,
			array(
				'left_out_types' => $selection->left_out_types,
				'meta_keys'      => $selection->meta_keys,
			),
			false
		);
	}
}
