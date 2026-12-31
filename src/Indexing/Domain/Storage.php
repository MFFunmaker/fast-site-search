<?php

namespace IkesFastSiteSearch\Indexing\Domain;

/**
 * Where the indexes of a site are.
 */
interface Storage {

	public function create( Generation $generation ): void;

	public function has( Generation $generation ): bool;

	/**
	 * Deletes every index that is not one of these.
	 *
	 * @param list<Generation> $kept
	 */
	public function clean_up( array $kept ): void;

	public function changes( Generation $generation ): Changes;

	public function documents( Generation $generation ): Documents;

	public function index( Generation $generation ): Index;

	public function draft( Generation $generation ): Draft;
}
