<?php

namespace FastSiteSearch\Indexing\Application\Contracts;

final readonly class IndexedField {

	/**
	 * @param string $name           Such as title, content, meta:_sku or taxonomy:category.
	 * @param float  $average_length How many terms it has on average, in the posts that have it.
	 */
	public function __construct(
		public int $id,
		public string $name,
		public float $average_length,
	) {}
}
