<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Application\Contracts\IndexedField;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexedKind;
use IkesFastSiteSearch\Shared\Infrastructure\Cache;

/**
 * Persistent WordPress object-cache adapter for index primitives (metadata, dictionary lookups, and bounded posting
 * blocks). Every key is scoped to the generation's table name and Cache::GROUP's last_changed salt so writes to
 * unrelated WordPress post types (orders, revisions, drafts) never flush cached index primitives.
 */
final class IndexCache {

	/** The blocks of a term are kept in an external object cache up to so many bytes. */
	public const int MAX_POSTINGS_BYTES = 32_768;

	/** Bounded TTL for optional single-host APCu L1 entries so superseded revisions evict rapidly. */
	private const int APCU_TTL = 300;

	private readonly string $table_tag;
	private readonly bool $use_primitives;
	private readonly bool $use_apcu;
	private readonly string $persistent_rev;
	private readonly int $ttl;

	/**
	 * @param string    $terms_table    The generation's terms table (encodes site prefix + generation number).
	 * @param bool|null $use_primitives Override external object-cache detection for tests; null uses Cache::using_external().
	 * @param string    $persistent_rev DB-backed revision token from Catalog::SNAPSHOT_OPTION for safe single-host APCu L1.
	 */
	public function __construct(
		string $terms_table,
		?bool $use_primitives = null,
		string $persistent_rev = '',
	) {
		$this->table_tag      = substr( md5( $terms_table ), 0, 12 );
		$this->use_primitives = $use_primitives ?? Cache::using_external();
		$this->persistent_rev = $persistent_rev;
		$this->use_apcu       = $use_primitives === null && $persistent_rev !== '' && Cache::apcu_available();
		$this->ttl            = defined( 'HOUR_IN_SECONDS' ) ? HOUR_IN_SECONDS : 3600;
	}

	/**
	 * @return array{array<int, IndexedField>, array<int, IndexedKind>}|null
	 */
	public function get_metadata(): ?array {
		if ( ! function_exists( 'wp_cache_get' ) ) {
			return null;
		}

		$cached = wp_cache_get( 'm:' . $this->namespace(), Cache::GROUP );

		if ( ! is_array( $cached ) || ! isset( $cached['f'], $cached['k'] ) || ! is_array( $cached['f'] ) || ! is_array( $cached['k'] ) ) {
			return null;
		}

		$fields = array();
		$kinds  = array();

		foreach ( $cached['f'] as $id => $entry ) {
			if ( is_array( $entry ) && isset( $entry[0], $entry[1] ) ) {
				$fields[ (int) $id ] = new IndexedField( (string) $entry[0], (float) $entry[1] );
			}
		}

		foreach ( $cached['k'] as $id => $entry ) {
			if ( is_array( $entry ) && isset( $entry[0], $entry[1], $entry[2] ) ) {
				$kinds[ (int) $id ] = new IndexedKind( (string) $entry[0], (string) $entry[1], (int) $entry[2] );
			}
		}

		return array( $fields, $kinds );
	}

	/**
	 * Stores metadata as plain arrays rather than serialized PHP objects for compact payloads and upgrade safety.
	 *
	 * @param array<int, IndexedField> $fields
	 * @param array<int, IndexedKind>  $kinds
	 */
	public function set_metadata( array $fields, array $kinds ): void {
		if ( ! function_exists( 'wp_cache_set' ) ) {
			return;
		}

		$plain_fields = array();
		$plain_kinds  = array();

		foreach ( $fields as $id => $field ) {
			$plain_fields[ $id ] = array( $field->name, $field->average_length );
		}

		foreach ( $kinds as $id => $kind ) {
			$plain_kinds[ $id ] = array( $kind->type, $kind->status, $kind->posts );
		}

		wp_cache_set(
			'm:' . $this->namespace(),
			array(
				'f' => $plain_fields,
				'k' => $plain_kinds,
			),
			Cache::GROUP,
			$this->ttl
		);
	}

	/**
	 * Batched lookup of cached stem entries ([id, term, stem, posts] tuples) by stem.
	 *
	 * @param list<string> $stems
	 *
	 * @return array<string, list<array{int, string, string, int}>> Only stems found in cache.
	 */
	public function get_stems( array $stems ): array {
		if ( ! $this->enabled() || ! $stems ) {
			return array();
		}

		$ns   = $this->namespace();
		$keys = array();

		foreach ( $stems as $stem ) {
			$keys[ $stem ] = 's:' . $ns . ':' . md5( $stem );
		}

		$raw = $this->get_many( array_values( $keys ) );
		$out = array();

		foreach ( $keys as $stem => $key ) {
			if ( isset( $raw[ $key ] ) && is_array( $raw[ $key ] ) ) {
				$out[ $stem ] = $raw[ $key ];
			}
		}

		return $out;
	}

	/**
	 * @param array<string, list<array{int, string, string, int}>> $by_stem
	 */
	public function set_stems( array $by_stem ): void {
		if ( ! $this->enabled() || ! $by_stem ) {
			return;
		}

		$ns    = $this->namespace();
		$items = array();

		foreach ( $by_stem as $stem => $rows ) {
			$items[ 's:' . $ns . ':' . md5( $stem ) ] = $rows;
		}

		$this->set_many( $items );
	}

	/**
	 * @return list<array{int, string, string, int}>|null
	 */
	public function get_beginning( string $beginning, int $limit ): ?array {
		$found = $this->get_beginnings( array( $beginning ), $limit );

		return $found[ $beginning ] ?? null;
	}

	/**
	 * Batched lookup of cached prefix entries by beginning.
	 *
	 * @param list<string> $beginnings
	 *
	 * @return array<string, list<array{int, string, string, int}>> Only beginnings found in cache.
	 */
	public function get_beginnings( array $beginnings, int $limit ): array {
		if ( ! $this->enabled() || ! $beginnings ) {
			return array();
		}

		$ns   = $this->namespace();
		$keys = array();

		foreach ( $beginnings as $beginning ) {
			$keys[ $beginning ] = 'b:' . $ns . ':' . md5( "$beginning\0$limit" );
		}

		$raw = $this->get_many( array_values( $keys ) );
		$out = array();

		foreach ( $keys as $beginning => $key ) {
			if ( isset( $raw[ $key ] ) && is_array( $raw[ $key ] ) ) {
				$out[ $beginning ] = $raw[ $key ];
			}
		}

		return $out;
	}

	/**
	 * @param list<array{int, string, string, int}> $rows
	 */
	public function set_beginning( string $beginning, int $limit, array $rows ): void {
		$this->set_beginnings( array( $beginning => $rows ), $limit );
	}

	/**
	 * @param array<string, list<array{int, string, string, int}>> $by_beginning
	 */
	public function set_beginnings( array $by_beginning, int $limit ): void {
		if ( ! $this->enabled() || ! $by_beginning ) {
			return;
		}

		$ns    = $this->namespace();
		$items = array();

		foreach ( $by_beginning as $beginning => $rows ) {
			$items[ 'b:' . $ns . ':' . md5( "$beginning\0$limit" ) ] = $rows;
		}

		$this->set_many( $items );
	}

	/**
	 * @return list<array{int, string, string, int}>|null
	 */
	public function get_near( string $term, int $edits ): ?array {
		if ( ! $this->enabled() ) {
			return null;
		}

		$key = 'n:' . $this->namespace() . ':' . md5( "$term\0$edits" );
		$raw = $this->get_many( array( $key ) );

		return isset( $raw[ $key ] ) && is_array( $raw[ $key ] ) ? $raw[ $key ] : null;
	}

	/**
	 * @param list<array{int, string, string, int}> $rows
	 */
	public function set_near( string $term, int $edits, array $rows ): void {
		if ( ! $this->enabled() ) {
			return;
		}

		$this->set_many( array( 'n:' . $this->namespace() . ':' . md5( "$term\0$edits" ) => $rows ) );
	}

	/**
	 * @param list<int> $term_ids
	 *
	 * @return array<int, array<int, string>> All blocks of the terms that are there, by term and first post.
	 */
	public function get_postings( array $term_ids ): array {
		if ( ! $this->enabled() || ! $term_ids ) {
			return array();
		}

		$ns   = $this->namespace();
		$keys = array();

		foreach ( $term_ids as $id ) {
			$keys[ $id ] = "p:$ns:$id";
		}

		$raw = $this->get_many( array_values( $keys ) );
		$out = array();

		foreach ( $keys as $id => $key ) {
			if ( isset( $raw[ $key ] ) && is_array( $raw[ $key ] ) ) {
				$out[ $id ] = $raw[ $key ];
			}
		}

		return $out;
	}

	/**
	 * Keeps those that are not too large for an object cache.
	 *
	 * @param array<int, array<int, string>> $blocks All blocks of some terms, by term and first post.
	 */
	public function set_postings( array $blocks ): void {
		if ( ! $this->enabled() ) {
			return;
		}

		$ns    = $this->namespace();
		$items = array();

		foreach ( $blocks as $id => $of_term ) {
			if ( array_sum( array_map( strlen( ... ), $of_term ) ) <= self::MAX_POSTINGS_BYTES ) {
				$items[ "p:$ns:$id" ] = $of_term;
			}
		}

		if ( $items ) {
			$this->set_many( $items );
		}
	}

	private function enabled(): bool {
		if ( $this->use_apcu ) {
			return true;
		}

		return $this->use_primitives && function_exists( 'wp_cache_get' ) && function_exists( 'wp_cache_set' );
	}

	private function namespace(): string {
		if ( $this->use_apcu ) {
			return $this->table_tag . ':' . $this->persistent_rev;
		}

		return $this->table_tag . ':' . Cache::index_version();
	}

	/**
	 * @param list<string> $keys
	 *
	 * @return array<string, mixed>
	 */
	private function get_many( array $keys ): array {
		if ( $this->use_apcu ) {
			$apcu_map = array();

			foreach ( $keys as $key ) {
				$apcu_map[ 'ifss:' . $key ] = $key;
			}

			$fetched = apcu_fetch( array_keys( $apcu_map ) );
			$out     = array();

			if ( is_array( $fetched ) ) {
				foreach ( $fetched as $apcu_key => $value ) {
					if ( isset( $apcu_map[ $apcu_key ] ) ) {
						$out[ $apcu_map[ $apcu_key ] ] = $value;
					}
				}
			}

			return $out;
		}

		if ( function_exists( 'wp_cache_get_multiple' ) ) {
			return wp_cache_get_multiple( $keys, Cache::GROUP );
		}

		$out = array();

		foreach ( $keys as $key ) {
			$out[ $key ] = wp_cache_get( $key, Cache::GROUP );
		}

		return $out;
	}

	/**
	 * @param array<string, mixed> $items
	 */
	private function set_many( array $items ): void {
		if ( $this->use_apcu ) {
			$apcu_items = array();

			foreach ( $items as $key => $value ) {
				$apcu_items[ 'ifss:' . $key ] = $value;
			}

			apcu_store( $apcu_items, null, self::APCU_TTL );

			return;
		}

		if ( function_exists( 'wp_cache_set_multiple' ) ) {
			wp_cache_set_multiple( $items, Cache::GROUP, $this->ttl );

			return;
		}

		foreach ( $items as $key => $value ) {
			wp_cache_set( $key, $value, Cache::GROUP, $this->ttl );
		}
	}
}
