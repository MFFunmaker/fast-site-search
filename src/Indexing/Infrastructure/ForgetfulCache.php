<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

/**
 * Takes the place of an object cache that outlives the process, such as one in Redis, while posts are printed. What a block
 * or shortcode puts into it then may lack what the index leaves out, and visitors would get it later. So this one has all
 * that the real one has, but it keeps to itself what is new.
 *
 * WordPress's functions for the cache call the methods of whatever object is there.
 */
final class ForgetfulCache {

	/** @var array<string, mixed> By site, group and key. */
	private array $added = array();

	public function __construct(
		private readonly object $cache,
	) {}

	/**
	 * Everything else that such a cache can do.
	 *
	 * @param array<mixed> $given
	 */
	public function __call( string $method, array $given ): mixed {
		return match ( $method ) {
			// The functions of Redis Object Cache use these names.
			'increment' => $this->incr( ...$given ),
			'decrement' => $this->decr( ...$given ),
			default     => $this->cache->$method( ...$given ),
		};
	}

	public function get( mixed $key, mixed $group = '', mixed $force = false, mixed &$found = null ): mixed {
		$name  = self::name( $key, $group );
		$found = array_key_exists( $name, $this->added );

		return $found ? self::copy( $this->added[ $name ] ) : $this->cache->get( $key, $group, $force, $found );
	}

	/**
	 * @param array<int|string> $keys
	 *
	 * @return array<int|string, mixed>
	 */
	public function get_multiple( array $keys, mixed $group = '', mixed $force = false ): array {
		$values = $this->cache->get_multiple( $keys, $group, $force );

		foreach ( $keys as $key ) {
			if ( array_key_exists( self::name( $key, $group ), $this->added ) ) {
				$values[ $key ] = $this->get( $key, $group );
			}
		}

		return $values;
	}

	public function set( mixed $key, mixed $value, mixed $group = '' ): bool {
		$this->added[ self::name( $key, $group ) ] = self::copy( $value );

		return true;
	}

	public function add( mixed $key, mixed $value, mixed $group = '' ): bool {
		$this->get( $key, $group, false, $is_there );

		return ! $is_there && $this->set( $key, $value, $group );
	}

	public function replace( mixed $key, mixed $value, mixed $group = '' ): bool {
		$this->get( $key, $group, false, $is_there );

		return $is_there && $this->set( $key, $value, $group );
	}

	public function incr( mixed $key, mixed $offset = 1, mixed $group = '' ): int|false {
		$value = $this->get( $key, $group, false, $is_there );

		if ( ! $is_there ) {
			return false;
		}

		$value = max( 0, (int) $value + (int) $offset );
		$this->set( $key, $value, $group );

		return $value;
	}

	public function decr( mixed $key, mixed $offset = 1, mixed $group = '' ): int|false {
		return $this->incr( $key, -1 * (int) $offset, $group );
	}

	/**
	 * Also from the real one. Whoever misses it there makes it again.
	 */
	public function delete( mixed $key, mixed $group = '' ): bool {
		$name     = self::name( $key, $group );
		$is_there = array_key_exists( $name, $this->added );
		unset( $this->added[ $name ] );

		return $this->cache->delete( $key, $group ) || $is_there;
	}

	/**
	 * @param array<int|string, mixed> $values
	 *
	 * @return array<int|string, bool>
	 */
	public function set_multiple( array $values, mixed $group = '' ): array {
		foreach ( $values as $key => $value ) {
			$values[ $key ] = $this->set( $key, $value, $group );
		}

		return $values;
	}

	/**
	 * @param array<int|string, mixed> $values
	 *
	 * @return array<int|string, bool>
	 */
	public function add_multiple( array $values, mixed $group = '' ): array {
		foreach ( $values as $key => $value ) {
			$values[ $key ] = $this->add( $key, $value, $group );
		}

		return $values;
	}

	/**
	 * @param array<int|string> $keys
	 *
	 * @return array<int|string, bool>
	 */
	public function delete_multiple( array $keys, mixed $group = '' ): array {
		return array_combine( $keys, array_map( fn ( mixed $key ) => $this->delete( $key, $group ), $keys ) );
	}

	private static function name( mixed $key, mixed $group ): string {
		return implode( ' ', array( get_current_blog_id(), $group === '' ? 'default' : $group, $key ) );
	}

	/**
	 * Whoever changes an object later doesn't mean the one in the cache.
	 */
	private static function copy( mixed $value ): mixed {
		return is_object( $value ) ? clone $value : $value;
	}
}
