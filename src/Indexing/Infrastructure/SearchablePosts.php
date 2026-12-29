<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use FastSiteSearch\Core\Infrastructure\Database;
use wpdb;

/**
 * Which posts, taxonomies and custom fields are indexed.
 */
final readonly class SearchablePosts {

	public function __construct(
		private Database $db,
		private wpdb $wpdb,
	) {}

	/**
	 * @return list<string>
	 */
	public function types(): array {
		$types = array_diff( get_post_types( array( 'exclude_from_search' => false ) ), array( 'attachment' ) );

		/**
		 * Filters the post types that are indexed. Rebuild the index after a change.
		 *
		 * @param list<string> $types By default those WordPress searches, except media.
		 */
		return array_values( (array) apply_filters( 'fast_site_search_post_types', array_values( $types ) ) );
	}

	/**
	 * @return list<string>
	 */
	public function meta_keys(): array {
		/**
		 * Filters the custom fields that are indexed. Rebuild the index after a change.
		 *
		 * @param list<string> $keys Meta keys. By default only the product code that shops use.
		 */
		return array_values( (array) apply_filters( 'fast_site_search_meta_keys', array( '_sku' ) ) );
	}

	/**
	 * @return list<string>
	 */
	public function taxonomies(): array {
		/**
		 * Filters the taxonomies whose terms are indexed with their posts. Rebuild the index after a change.
		 *
		 * @param list<string> $taxonomies By default the public ones.
		 */
		return array_values( (array) apply_filters( 'fast_site_search_taxonomies', array_values( get_taxonomies( array( 'public' => true ) ) ) ) );
	}

	/**
	 * @return list<int> The posts that have this custom field.
	 */
	public function with_meta( string $key ): array {
		return array_map( intval( ... ), $this->db->column( "SELECT DISTINCT p.ID FROM {$this->wpdb->postmeta} m JOIN {$this->wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = {$this->db->string( $key )} AND {$this->condition( 'p' )}" ) );
	}

	/**
	 * @return list<int>
	 */
	public function by_author( int $user_id ): array {
		return array_map( intval( ... ), $this->db->column( "SELECT p.ID FROM {$this->wpdb->posts} p WHERE p.post_author = $user_id AND {$this->condition( 'p' )}" ) );
	}

	/**
	 * The condition on the posts table. A post with a password is left out, because results would give its text away.
	 */
	public function condition( string $table ): string {
		return "$table.post_status = 'publish' AND $table.post_password = '' AND $table.post_type IN ({$this->db->strings( $this->types() )})";
	}
}
