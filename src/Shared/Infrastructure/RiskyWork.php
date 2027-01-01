<?php

namespace IkesFastSiteSearch\Shared\Infrastructure;

/**
 * Work that can end PHP, because it runs other people's code or reads other people's files. Each piece of it is noted
 * before it starts. Who finds such a note later knows what ended the process that wrote it, and leaves that piece out.
 *
 * Short pieces can have one note together, because many databases need longer to write it than such a piece takes. Then
 * one of them may have ended the process, or something else at that time. A note for each of them tells it the next time.
 *
 * One process at a time does work of the same kind. The notes are rows of their own in the options table, and WordPress
 * never loads them, so no cache has an old copy.
 */
final class RiskyWork {

	/** Stands behind the cause when there is no way left. */
	private const string FINAL = "\t";

	/** What this process has noted. */
	private string $note = '';

	/**
	 * @param string $options The site's options table.
	 * @param string $name    Of this kind of work. The names of its options start with it.
	 */
	public function __construct(
		private readonly Database $db,
		private readonly string $options,
		private readonly string $name,
	) {}

	/**
	 * @param non-empty-list<int> $ids The pieces of work that start now, such as posts.
	 */
	public function begin( array $ids ): void {
		$this->note = implode( ',', $ids );

		// Almost always the row is there already.
		if ( ! $this->db->run( 'UPDATE %i SET option_value = %s WHERE option_name = %s', array( $this->options, $this->note, $this->name ) ) ) {
			$this->db->run( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", array( $this->options, $this->name, $this->note ) );
		}
	}

	/**
	 * It is over, and PHP still runs.
	 */
	public function end(): void {
		if ( $this->note === '' ) {
			return;
		}

		// Not the note of another process, which goes on when this one was stuck for a long time.
		$this->db->run( "UPDATE %i SET option_value = '' WHERE option_name = %s AND option_value = %s", array( $this->options, $this->name, $this->note ) );
		$this->note = '';
	}

	/**
	 * @return list<int> What another process had begun when it ended, if it could not say so itself.
	 */
	public function interrupted(): array {
		$note = (string) $this->db->value( 'SELECT option_value FROM %i WHERE option_name = %s', array( $this->options, $this->name ) );

		if ( $note === '' || $note === $this->note ) {
			return array();
		}

		// From now on this process has to see to it.
		$this->note = $note;

		return array_map( intval( ... ), explode( ',', $note ) );
	}

	/**
	 * Nobody should do this again until somebody says so with try_again(), except in a more careful way. When that ends PHP too,
	 * this is called once more, and then there is no way left.
	 *
	 * @param string $reason   For the owner of the site.
	 * @param string $cause    What in it was at fault, if that is known.
	 * @param bool   $is_final Whether there is no more careful way.
	 */
	public function give_up( int $id, string $reason, string $cause = '', bool $is_final = false ): void {
		$before = $this->given_up()[ $id ] ?? null;
		$cause  = $cause === '' && $before ? $before['cause'] : $cause;
		$end    = $is_final || $before ? self::FINAL : '';

		$this->db->run(
			"INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES( option_value )",
			array( $this->options, "$this->name:$id", "$cause$end\n" . mb_scrub( $reason ) )
		);
		$this->end();
	}

	/**
	 * @return array<int, array{cause: string, reason: string, is_final: bool}> By what was given up, the oldest first.
	 */
	public function given_up(): array {
		$rows     = $this->db->rows( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s ORDER BY option_id', array( $this->options, $this->all() ) );
		$given_up = array();

		foreach ( $rows as $row ) {
			[ $cause, $reason ] = explode( "\n", $row['option_value'] . "\n", 2 );

			$given_up[ (int) substr( $row['option_name'], strlen( "$this->name:" ) ) ] = array(
				'cause'    => rtrim( $cause, self::FINAL ),
				'reason'   => trim( $reason ),
				'is_final' => str_ends_with( $cause, self::FINAL ),
			);
		}

		return $given_up;
	}

	/**
	 * @param list<int> $ids What has changed, so that nobody knows any more whether it ends PHP.
	 */
	public function try_again( array $ids ): void {
		if ( ! $ids ) {
			return;
		}

		// Nearly always there are none, so nobody has to ask for each of the posts.
		$notes = array();

		foreach ( $this->db->rows( 'SELECT option_name, option_value FROM %i WHERE option_name = %s OR option_name LIKE %s', array( $this->options, $this->name, $this->all() ) ) as $row ) {
			$name = (string) $row['option_name'];
			$id   = $name === $this->name ? (string) $row['option_value'] : substr( $name, strlen( "$this->name:" ) );

			if ( ctype_digit( $id ) && in_array( (int) $id, $ids, true ) ) {
				$notes[] = $name;
			}
		}

		// A DELETE of rows that don't exist would keep others from adding some next to them.
		foreach ( array_chunk( $notes, 1000 ) as $chunk ) {
			$this->db->run( 'DELETE FROM %i WHERE option_name IN (' . Database::marks( $chunk, '%s' ) . ')', array( $this->options, ...$chunk ) );
		}
	}

	/**
	 * Leaves no note behind.
	 */
	public function forget(): void {
		$this->db->run( 'DELETE FROM %i WHERE option_name = %s OR option_name LIKE %s', array( $this->options, $this->name, $this->all() ) );
	}

	/** A pattern for LIKE. */
	private function all(): string {
		return addcslashes( $this->name, '_%\\' ) . ':%';
	}
}
