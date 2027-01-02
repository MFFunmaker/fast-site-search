<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Domain\Blueprint;
use IkesFastSiteSearch\Indexing\Domain\Corpus;
use IkesFastSiteSearch\Indexing\Domain\Generation;
use IkesFastSiteSearch\Indexing\Domain\IndexState;
use IkesFastSiteSearch\Indexing\Domain\IndexStates;
use IkesFastSiteSearch\Indexing\Domain\Stage;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use IkesFastSiteSearch\Shared\Infrastructure\DatabaseError;
use TypeError;

/**
 * Keeps the state in one option, which WordPress reads with all others at the start of a request.
 */
final class OptionIndexStates implements IndexStates {

	public const string OPTION = 'ikes_fast_site_search_index';

	/** After so many seconds a process can't rely any more on what WordPress read at its start. An import may take hours. */
	private const int RELIABLE = 10;

	/** @var array<string, float> By options table: when this process last read the state, or began. */
	private static array $read = array();

	/** What was in the database when it was last looked at. */
	private ?string $stored = null;

	/**
	 * @param string $options The site's options table.
	 */
	public function __construct(
		private readonly Database $db,
		private readonly string $options,
	) {}

	public function current(): IndexState {
		if ( ! isset( self::$read[ $this->options ] ) ) {
			$age = timer_float();
			// When somebody has set the server's clock back since this process began, nobody knows how old it is.
			self::$read[ $this->options ] = hrtime( true ) / 1e9 - ( $age < 0 ? INF : $age );
		}

		if ( hrtime( true ) / 1e9 - self::$read[ $this->options ] > self::RELIABLE ) {
			return $this->latest();
		}

		return self::decoded( get_option( self::OPTION ) );
	}

	public function latest(): IndexState {
		self::$read[ $this->options ] = hrtime( true ) / 1e9;
		$this->stored                 = $this->db->value( 'SELECT option_value FROM %i WHERE option_name = %s', array( $this->options, self::OPTION ) );

		// An object cache that wasn't there when the state changed still has the old one, and WordPress would believe that for
		// as long as nobody empties it.
		if ( get_option( self::OPTION ) !== ( $this->stored ?? false ) ) {
			self::forget();
		}

		return self::decoded( $this->stored );
	}

	/**
	 * Fails when another process has changed the state since latest() was asked, for example because the plugin was turned
	 * off meanwhile.
	 */
	public function save( IndexState $state ): void {
		$new = self::encoded( $state );

		if ( $new === $this->stored ) {
			return;
		}

		$saved = $this->stored === null
			? $this->db->run( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'yes')", array( $this->options, self::OPTION, $new ) )
			: $this->db->run( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND CAST( option_value AS BINARY ) = CAST( %s AS BINARY )', array( $this->options, $new, self::OPTION, $this->stored ) );

		self::forget();

		if ( ! $saved ) {
			throw new DatabaseError( "Ike's Fast Site Search: another process has changed the state of the index" );
		}

		$this->stored = $new;
	}

	/**
	 * Has WordPress read the option from the database again.
	 */
	private static function forget(): void {
		// Also "notoptions", where WordPress remembers that an option did not exist.
		wp_cache_delete_multiple( array( 'alloptions', 'notoptions', self::OPTION ), 'options' );
	}

	private static function encoded( IndexState $state ): string {
		return wp_json_encode(
			array(
				'live'   => self::encoded_generation( $state->live() ),
				'next'   => self::encoded_generation( $state->next() ),
				'missed' => $state->has_missed_changes(),
			),
			JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
		);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function encoded_generation( ?Generation $generation ): ?array {
		return $generation ? array(
			'number'     => $generation->number,
			'stage'      => $generation->stage->value,
			'layout'     => $generation->blueprint->layout,
			'locale'     => $generation->blueprint->locale,
			'analysis'   => $generation->blueprint->analysis,
			'types'      => $generation->blueprint->corpus->types,
			'statuses'   => $generation->blueprint->corpus->statuses,
			'taxonomies' => $generation->blueprint->corpus->taxonomies,
			'meta_keys'  => $generation->blueprint->corpus->meta_keys,
			'influences' => $generation->blueprint->corpus->influences,
		) : null;
	}

	private static function decoded( mixed $stored ): IndexState {
		$state = is_string( $stored ) ? json_decode( $stored, true ) : null;

		if ( ! is_array( $state ) ) {
			return new IndexState();
		}

		return new IndexState( self::decoded_generation( $state['live'] ?? null ), self::decoded_generation( $state['next'] ?? null ), (bool) ( $state['missed'] ?? false ) );
	}

	/**
	 * @return Generation|null Null also for one that this version can't read, so that a new one is made.
	 */
	private static function decoded_generation( mixed $stored ): ?Generation {
		if ( ! is_array( $stored ) || ( $stored['layout'] ?? null ) !== Tables::LAYOUT ) {
			return null;
		}

		try {
			return new Generation(
				$stored['number'] ?? null,
				new Blueprint(
					$stored['layout'] ?? null,
					$stored['locale'] ?? null,
					$stored['analysis'] ?? null,
					new Corpus( $stored['types'] ?? null, $stored['statuses'] ?? null, $stored['taxonomies'] ?? null, $stored['meta_keys'] ?? null, $stored['influences'] ?? array() ),
				),
				Stage::from( $stored['stage'] ?? '' ),
			);
		} catch ( TypeError | \ValueError | \InvalidArgumentException ) {
			return null;
		}
	}
}
