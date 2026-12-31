<?php

namespace IkesFastSiteSearch\Indexing\Application\Contracts;

use Closure;

/**
 * A field that another plugin adds to posts, such as the barcodes of a shop's products.
 */
final readonly class AddedField {

	/**
	 * @param string            $name         As it is in the index.
	 * @param Closure(): string $label        Gives what people call it, in their language.
	 * @param float             $usual_weight What it is worth as long as the owner of the site hasn't changed it.
	 * @param int               $version      Of what the plugin puts into it.
	 */
	public function __construct(
		public string $name,
		private Closure $label,
		public float $usual_weight,
		public int $version,
	) {}

	public function label(): string {
		return ( $this->label )();
	}
}
