<?php

namespace FastSiteSearch\Core\Infrastructure;

/**
 * Lets one process at a time do something. The database frees it when a process dies, so nothing can stay locked.
 */
final readonly class Lock {

	public function __construct(
		private Database $db,
		private string $name,
	) {}

	/**
	 * @return bool False when another process has it. This never waits.
	 */
	public function acquire(): bool {
		return $this->db->number( "SELECT GET_LOCK( '{$this->key()}', 0 )" ) === 1;
	}

	public function release(): void {
		$this->db->number( "SELECT RELEASE_LOCK( '{$this->key()}' )" );
	}

	/**
	 * A hash, because the database allows 64 characters.
	 */
	private function key(): string {
		return md5( $this->name );
	}
}
