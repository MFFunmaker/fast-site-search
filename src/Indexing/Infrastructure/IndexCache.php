<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use FastSiteSearch\Indexing\Application\Contracts\IndexedField;
use FastSiteSearch\Indexing\Application\Contracts\IndexedKind;
use FastSiteSearch\Shared\Infrastructure\Cache;

/**
 * Persistent WordPress object-cache adapter for index primitives (metadata, dictionary lookups, and bounded compressed
 * posting blocks). Every key is scoped to the generation's table name and Cache::GROUP's last_changed salt so writes to
 * unrelated WordPress post types (orders, revisions, drafts) never flush cached index primitives.
 */
final class IndexCache {

	/** Maximum combined compressed bytes (summary + postings) cached per term in external object cache. */
	public const int MAX_POSTINGS_BYTES = 32_768;

	private readonly string $table_tag;
	private readonly bool $use_primitives;
	private readonly int $ttl;

	/**
	 * @param string    $terms_table    The generation's terms table (encodes site prefix + generation number).
	 * @param bool|null $use_primitives Override external object-cache detection for tests; null uses Cache::using_external().
	 */
	public function __construct(
		string $terms_table,
		?bool $use_primitives = null,
	) {
		$this->table_tag      = substr( md5( $terms_table ), 0, 12 );
		$this->use_primitives = $use_primitives ?? Cache::using_external();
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
		if ( ! $this->enabled() ) {
			return null;
		}

		$cached = wp_cache_get( 'b:' . $this->namespace() . ':' . md5( "$beginning\0$limit" ), Cache::GROUP );

		return is_array( $cached ) ? $cached : null;
	}

	/**
	 * @param list<array{int, string, string, int}> $rows
	 */
	public function set_beginning( string $beginning, int $limit, array $rows ): void {
		if ( ! $this->enabled() ) {
			return;
		}

		wp_cache_set( 'b:' . $this->namespace() . ':' . md5( "$beginning\0$limit" ), $rows, Cache::GROUP, $this->ttl );
	}

	/**
	 * @return list<array{int, string, string, int}>|null
	 */
	public function get_near( string $term, int $edits ): ?array {
		if ( ! $this->enabled() ) {
			return null;
		}

		$cached = wp_cache_get( 'n:' . $this->namespace() . ':' . md5( "$term\0$edits" ), Cache::GROUP );

		return is_array( $cached ) ? $cached : null;
	}

	/**
	 * @param list<array{int, string, string, int}> $rows
	 */
	public function set_near( string $term, int $edits, array $rows ): void {
		if ( ! $this->enabled() ) {
			return;
		}

		wp_cache_set( 'n:' . $this->namespace() . ':' . md5( "$term\0$edits" ), $rows, Cache::GROUP, $this->ttl );
	}

	/**
	 * Batched lookup of cached complete raw posting blocks ([first_post, summary, postings]) by term text.
	 *
	 * @param list<string> $terms
	 *
	 * @return array<string, list<array{int, string, string}>> Only terms found in cache.
	 */
	public function get_postings( array $terms ): array {
		if ( ! $this->enabled() || ! $terms ) {
			return array();
		}

		$ns   = $this->namespace();
		$keys = array();

		foreach ( $terms as $term ) {
			$keys[ $term ] = 'p:' . $ns . ':' . md5( $term );
		}

		$raw = $this->get_many( array_values( $keys ) );
		$out = array();

		foreach ( $keys as $term => $key ) {
			if ( isset( $raw[ $key ] ) && is_array( $raw[ $key ] ) ) {
				$out[ $term ] = $raw[ $key ];
			}
		}

		return $out;
	}

	/**
	 * Caches complete raw compressed block lists for terms whose total compressed footprint fits under MAX_POSTINGS_BYTES.
	 *
	 * @param array<string, list<array{int, string, ?string}>> $blocks_by_term
	 */
	public function set_postings( array $blocks_by_term ): void {
		if ( ! $this->enabled() || ! $blocks_by_term ) {
			return;
		}

		$ns    = $this->namespace();
		$items = array();

		foreach ( $blocks_by_term as $term => $blocks ) {
			$bytes = 0;
			$full  = true;

			foreach ( $blocks as $block ) {
				if ( $block[2] === null ) {
					$full = false;
					break;
				}

				$bytes += strlen( $block[1] ) + strlen( $block[2] );

				if ( $bytes > self::MAX_POSTINGS_BYTES ) {
					$full = false;
					break;
				}
			}

			if ( $full ) {
				$items[ 'p:' . $ns . ':' . md5( (string) $term ) ] = $blocks;
			}
		}

		if ( $items ) {
			$this->set_many( $items );
		}
	}

	private function enabled(): bool {
		return $this->use_primitives && function_exists( 'wp_cache_get' ) && function_exists( 'wp_cache_set' );
	}

	private function namespace(): string {
		return $this->table_tag . ':' . Cache::index_version();
	}

	/**
	 * @param list<string> $keys
	 *
	 * @return array<string, mixed>
	 */
	private function get_many( array $keys ): array {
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
		if ( function_exists( 'wp_cache_set_multiple' ) ) {
			wp_cache_set_multiple( $items, Cache::GROUP, $this->ttl );

			return;
		}

		foreach ( $items as $key => $value ) {
			wp_cache_set( $key, $value, Cache::GROUP, $this->ttl );
		}
	}
}
