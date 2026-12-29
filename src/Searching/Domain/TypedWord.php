<?php

namespace FastSiteSearch\Searching\Domain;

final readonly class TypedWord {

	/**
	 * @param string|null $joined What it is a part of, written as one: "wifi" for the "wi" of "wi-fi".
	 */
	public function __construct(
		public string $text,
		public ?string $joined,
		public bool $may_be_unfinished,
	) {}
}
