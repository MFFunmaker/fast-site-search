<?php

namespace IkesFastSiteSearch\Indexing\Domain;

/**
 * Keeps what the owner has chosen to have found.
 */
interface Selections {

	public function current(): Selection;

	public function save( Selection $selection ): void;
}
