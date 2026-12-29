<?php

namespace FastSiteSearch\Searching\Domain;

/**
 * How a site wants its search to work: what each field is worth, and which words mean the same.
 */
final readonly class Engine {

	/** Stands for every custom field or taxonomy without a weight of its own. */
	private const string ANY = '*';

	/**
	 * @param array<string, float>              $weights  By field name, or "meta:*" and "taxonomy:*". A field with weight 0 is not searched.
	 * @param array<int|string, string[]>       $synonyms By word: what else to look for when it is typed.
	 */
	public function __construct(
		public array $weights,
		public array $synonyms = array(),
	) {}

	public function weight( string $field ): float {
		$group = strstr( $field, ':', true );

		return (float) ( $this->weights[ $field ] ?? $this->weights[ $group . ':' . self::ANY ] ?? 0 );
	}
}
