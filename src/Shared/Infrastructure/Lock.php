<?php

namespace IkesFastSiteSearch\Shared\Infrastructure;

/**
 * Lets one process at a time do something. It is a row in the options table that expires by itself, so a process that
 * dies can't hold it for long.
 *
 * MySQL's own GET_LOCK() belongs to a connection, and is of no use where a site's reads and writes go to different
 * servers. A row works everywhere, and a transaction that renews it can only commit while it still holds the lock.
 */
final class Lock {

	/** Longer than any single step of the work takes. */
	private const int SECONDS = 120;

	/** Nobody keeps it for so long. When it seems so, the clock of a server was wrong. */
	private const int IMPOSSIBLE = 10 * self::SECONDS;

	/** What tells this process's row from those of others, while it has the lock. */
	private ?string $key = null;

	/**
	 * @param string $options The site's options table.
	 */
	public function __construct(
		private readonly Database $db,
		private readonly string $options,
		private readonly string $name,
	) {}

	/**
	 * @return bool False when another process has it. This never waits.
	 */
	public function acquire(): bool {
		// A transaction that renews the lock keeps its row locked too, and the statements below would wait for that.
		$other = $this->db->value( 'SELECT option_value FROM %i WHERE option_name = %s', array( $this->options, $this->name ) );

		if ( $other !== null && (int) $other >= time() && (int) $other <= time() + self::IMPOSSIBLE ) {
			return false;
		}

		$key   = bin2hex( random_bytes( 8 ) );
		$value = self::value( $key );
		$taken = $this->db->run(
			"UPDATE %i SET option_value = %s WHERE option_name = %s AND SUBSTRING_INDEX( option_value, '-', 1 ) + 0 NOT BETWEEN %d AND %d",
			array( $this->options, $value, $this->name, time(), time() + self::IMPOSSIBLE )
		) || $this->db->run(
			"INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			array( $this->options, $this->name, $value )
		);

		$this->key = $taken ? $key : null;

		return $taken;
	}

	/**
	 * Keeps the lock for longer. Inside a transaction this also makes sure that nobody else can take it before the
	 * transaction ends. When that is rolled back, the lock is held as long as it was before.
	 *
	 * @throws LostLock When another process has it.
	 */
	public function renew(): void {
		if ( $this->key === null || ! $this->db->run( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value LIKE %s', array( $this->options, self::value( $this->key ), $this->name, "%-$this->key-%" ) ) ) {
			$this->key = null;
			throw new LostLock( "Ike's Fast Site Search: another process has taken over" );
		}
	}

	public function release(): void {
		if ( $this->key !== null ) {
			$key       = $this->key;
			$this->key = null;
			// Mark expired in place so wp_options reuses one row instead of burning AUTO_INCREMENT on every lock cycle.
			$this->db->run( "UPDATE %i SET option_value = '0' WHERE option_name = %s AND option_value LIKE %s", array( $this->options, $this->name, "%-$key-%" ) );
		}
	}

	/**
	 * When the lock expires, whose it is, and something new. Without that, renewing it twice in one second would change
	 * nothing, and look as if the row were gone.
	 */
	private static function value( string $key ): string {
		return ( time() + self::SECONDS ) . "-$key-" . bin2hex( random_bytes( 4 ) );
	}
}
