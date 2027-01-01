<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use stdClass;

/**
 * Takes the place of WordPress's object cache while a post is printed. What a block or shortcode puts into, deletes from,
 * or flushes from the cache then may lack what the index leaves out, and visitors (or subsequent posts in the batch) would
 * see those mutations. So this wrapper reads through to the real cache, keeps every write/delete/flush strictly local, and
 * never mutates the underlying cache store.
 */
final class ForgetfulCache {

	/** @var array<int, array<string, array<string, mixed>>> Local values and delete tombstones by blog, group, and key. */
	private array $added = array();

	/** @var array<string, true> Groups flushed locally during this post print. */
	private array $flushed_groups = array();

	/** @var array<string, true> Global groups registered locally during this post print. */
	private array $local_global_groups = array();

	/** @var array<string, mixed> Local property overrides so direct property mutations never touch the real cache. */
	private array $properties = array();

	private bool $flushed_all = false;

	private readonly stdClass $deleted;

	public function __construct(
		private readonly object $cache,
	) {
		$this->deleted = new stdClass();
	}

	/**
	 * Reads properties from local overrides first, falling back to the underlying cache object.
	 */
	public function __get( string $name ): mixed {
		if ( array_key_exists( $name, $this->properties ) ) {
			return $this->properties[ $name ];
		}

		return $this->cache->$name ?? null;
	}

	/**
	 * Keeps dynamic property writes local so the underlying cache object is never mutated.
	 */
	public function __set( string $name, mixed $value ): void {
		$this->properties[ $name ] = $value;
	}

	public function __isset( string $name ): bool {
		return array_key_exists( $name, $this->properties ) ? $this->properties[ $name ] !== null : isset( $this->cache->$name );
	}

	/**
	 * Maps common drop-in aliases locally and blocks unknown write/eviction methods from touching the real cache.
	 *
	 * @param array<mixed> $given
	 */
	public function __call( string $method, array $given ): mixed {
		$lower = strtolower( $method );

		return match ( $lower ) {
			// Redis Object Cache and Memcached drop-ins expose these names.
			'increment' => $this->incr( ...$given ),
			'decrement' => $this->decr( ...$given ),
			'add_global_groups' => $this->register_global_groups( $given ),
			'add_non_persistent_groups', 'switch_to_blog', 'stats', 'get_stats' => method_exists( $this->cache, $method ) ? $this->cache->$method( ...$given ) : null,
			default => $this->call_fallback( $method, $lower, $given ),
		};
	}

	public function get( mixed $key, mixed $group = '', mixed $force = false, mixed &$found = null ): mixed {
		$grp  = self::group( $group );
		$blog = $this->blog_key( $grp );
		$name = (string) $key;

		if ( array_key_exists( $name, $this->added[ $blog ][ $grp ] ?? array() ) ) {
			$value = $this->added[ $blog ][ $grp ][ $name ];

			if ( $value === $this->deleted ) {
				$found = false;

				return false;
			}

			$found = true;

			return self::copy( $value );
		}

		if ( $this->flushed_all || isset( $this->flushed_groups[ $grp ] ) ) {
			$found = false;

			return false;
		}

		return $this->cache->get( $key, $group, $force, $found );
	}

	/**
	 * @param array<int|string> $keys
	 *
	 * @return array<int|string, mixed>
	 */
	public function get_multiple( array $keys, mixed $group = '', mixed $force = false ): array {
		$grp     = self::group( $group );
		$blog    = $this->blog_key( $grp );
		$flushed = $this->flushed_all || isset( $this->flushed_groups[ $grp ] );
		$local   = $this->added[ $blog ][ $grp ] ?? array();
		$missing = array();

		foreach ( $keys as $key ) {
			$name = (string) $key;

			if ( ! array_key_exists( $name, $local ) && ! $flushed ) {
				$missing[] = $key;
			}
		}

		$fetched = $missing ? $this->cache->get_multiple( $missing, $group, $force ) : array();
		$values  = array();

		foreach ( $keys as $key ) {
			$name = (string) $key;

			if ( array_key_exists( $name, $local ) ) {
				$value          = $local[ $name ];
				$values[ $key ] = $value === $this->deleted ? false : self::copy( $value );
			} elseif ( $flushed ) {
				$values[ $key ] = false;
			} else {
				$values[ $key ] = $fetched[ $key ] ?? false;
			}
		}

		return $values;
	}

	public function set( mixed $key, mixed $value, mixed $group = '', mixed $expire = 0 ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Matches WP_Object_Cache signature.
		$grp  = self::group( $group );
		$blog = $this->blog_key( $grp );
		$this->added[ $blog ][ $grp ][ (string) $key ] = self::copy( $value );

		return true;
	}

	public function add( mixed $key, mixed $value, mixed $group = '', mixed $expire = 0 ): bool {
		$this->get( $key, $group, false, $is_there );

		return ! $is_there && $this->set( $key, $value, $group, $expire );
	}

	public function replace( mixed $key, mixed $value, mixed $group = '', mixed $expire = 0 ): bool {
		$this->get( $key, $group, false, $is_there );

		return $is_there && $this->set( $key, $value, $group, $expire );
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
	 * Marks a key deleted locally without ever evicting it from the underlying cache.
	 */
	public function delete( mixed $key, mixed $group = '' ): bool {
		$this->get( $key, $group, false, $is_there );

		if ( ! $is_there ) {
			return false;
		}

		$grp  = self::group( $group );
		$blog = $this->blog_key( $grp );
		$this->added[ $blog ][ $grp ][ (string) $key ] = $this->deleted;

		return true;
	}

	/**
	 * @param array<int|string, mixed> $values
	 *
	 * @return array<int|string, bool>
	 */
	public function set_multiple( array $values, mixed $group = '', mixed $expire = 0 ): array {
		foreach ( $values as $key => $value ) {
			$values[ $key ] = $this->set( $key, $value, $group, $expire );
		}

		return $values;
	}

	/**
	 * @param array<int|string, mixed> $values
	 *
	 * @return array<int|string, bool>
	 */
	public function add_multiple( array $values, mixed $group = '', mixed $expire = 0 ): array {
		foreach ( $values as $key => $value ) {
			$values[ $key ] = $this->add( $key, $value, $group, $expire );
		}

		return $values;
	}

	/**
	 * @param array<int|string> $keys
	 *
	 * @return array<int|string, bool>
	 */
	public function delete_multiple( array $keys, mixed $group = '' ): array {
		$results = array();

		foreach ( $keys as $key ) {
			$results[ $key ] = $this->delete( $key, $group );
		}

		return $results;
	}

	public function flush(): bool {
		$this->flushed_all    = true;
		$this->added          = array();
		$this->flushed_groups = array();

		return true;
	}

	public function flush_runtime(): bool {
		return $this->flush();
	}

	public function flush_group( mixed $group ): bool {
		$grp                          = self::group( $group );
		$this->flushed_groups[ $grp ] = true;

		foreach ( $this->added as $blog => $groups ) {
			unset( $this->added[ $blog ][ $grp ] );
		}

		return true;
	}

	public function delete_group( mixed $group ): bool {
		return $this->flush_group( $group );
	}

	public function supports( string $feature ): bool {
		if ( in_array( $feature, array( 'add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple', 'flush_runtime', 'flush_group' ), true ) ) {
			return true;
		}

		return method_exists( $this->cache, 'supports' ) ? (bool) $this->cache->supports( $feature ) : false;
	}

	/**
	 * @param array<mixed> $given
	 */
	private function register_global_groups( array $given ): mixed {
		$groups = (array) ( $given[0] ?? array() );

		foreach ( $groups as $group ) {
			$this->local_global_groups[ self::group( $group ) ] = true;
		}

		return method_exists( $this->cache, 'add_global_groups' ) ? $this->cache->add_global_groups( ...$given ) : null;
	}

	private function blog_key( string $group ): int {
		if ( isset( $this->local_global_groups[ $group ] ) ) {
			return 0;
		}

		$globals = $this->cache->global_groups ?? array();

		if ( is_array( $globals ) && ( isset( $globals[ $group ] ) || in_array( $group, $globals, true ) ) ) {
			return 0;
		}

		return get_current_blog_id();
	}

	private static function group( mixed $group ): string {
		return $group === '' || $group === null ? 'default' : (string) $group;
	}

	/**
	 * @param array<mixed> $given
	 */
	private function call_fallback( string $method, string $lower, array $given ): mixed {
		if ( self::is_mutating_method( $lower ) || ! is_callable( array( $this->cache, $method ) ) ) {
			return false;
		}

		return $this->cache->$method( ...$given );
	}

	private static function is_mutating_method( string $method ): bool {
		return preg_match( '/^(?:cas|append|prepend|set|add|replace|delete|flush|reset|clear|incr|decr|touch|store|write|remove|evict|put|push|pop)(?:_|$)/', $method ) === 1;
	}

	/**
	 * Whoever changes an object later doesn't mean the one in the cache.
	 */
	private static function copy( mixed $value ): mixed {
		return is_object( $value ) ? clone $value : $value;
	}
}
