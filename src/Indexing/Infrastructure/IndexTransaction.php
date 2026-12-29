<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use Closure;
use FastSiteSearch\Indexing\Domain\DamagedIndex;
use FastSiteSearch\Indexing\Domain\TakenOver;
use FastSiteSearch\Shared\Infrastructure\Database;
use FastSiteSearch\Shared\Infrastructure\Lock;
use FastSiteSearch\Shared\Infrastructure\LostLock;
use FastSiteSearch\Shared\Infrastructure\LostTransaction;

/**
 * Writes to an index, all or nothing, and only as long as this process is the one that may.
 */
final readonly class IndexTransaction {

	public function __construct(
		private Database $db,
		private Lock $lock,
	) {}

	/**
	 * @param Closure(): void $work
	 *
	 * @throws DamagedIndex When a small part of the work may have been done.
	 * @throws TakenOver When another process may write to the index now.
	 */
	public function __invoke( Closure $work ): void {
		try {
			$this->db->transaction(
				function () use ( $work ): void {
					$this->lock->renew();
					$work();
				}
			);
		} catch ( LostLock $error ) {
			throw new TakenOver( $error->getMessage(), 0, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- As below.
		} catch ( LostTransaction $error ) {
			throw new DamagedIndex( $error->getMessage(), 0, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output: it is logged, or escaped where it is shown.
		}
	}
}
