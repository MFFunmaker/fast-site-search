<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use FastSiteSearch\Indexing\Application\Contracts\Field;
use FastSiteSearch\Indexing\Domain\Corpus;
use FastSiteSearch\Indexing\Domain\Document;
use FastSiteSearch\Indexing\Domain\Documents;
use FastSiteSearch\Shared\Infrastructure\Database;
use wpdb;

/**
 * Reads many posts with a few queries, and without filling WordPress's object cache.
 */
final class WpdbDocuments implements Documents {

	/** So much text is read at once at most, or a few very long posts would take all memory. */
	private const int MOST_BYTES = 2_000_000;

	/** Maximum user or taxonomy rows cached in memory during bulk builds to avoid repeated JOINs. */
	private const int MAX_CACHED_USERS = 2000;
	private const int MAX_CACHED_TERMS = 5000;

	/** Maximum inline post_content bytes prefetched directly inside after() to avoid a second wp_posts read. */
	private const int INLINE_CONTENT_BYTES = 8192;

	private readonly SearchablePosts $searchable;

	/** Whether after() has been called, indicating a multi-batch bulk read where upfront table caching pays off. */
	private bool $bulk_mode = false;

	/** @var array<int, int> Content byte lengths fetched by the most recent after() call. */
	private array $known_sizes = array();

	/** @var array<int, array<string, string|null>> Prefetched wp_posts rows from after() (post_content is null when > INLINE_CONTENT_BYTES). */
	private array $prefetched = array();

	/** @var list<string>|null Meta keys from the corpus that actually exist in postmeta; null until probed. */
	private ?array $present_meta_keys = null;

	/** @var array<int, string>|false|null Author display names by user ID; false when too many users to cache. */
	private array|false|null $authors = null;

	/** @var array<int, array{string, string, int}>|false|null [taxonomy, name, term_id] by term_taxonomy_id; false when too many. */
	private array|false|null $term_map = null;

	public function __construct(
		private readonly Database $db,
		private readonly wpdb $wpdb,
		private readonly Corpus $corpus,
		private readonly PostText $text,
	) {
		$this->searchable = new SearchablePosts( $corpus );
	}

	public function read( array $post_ids ): iterable {
		if ( ! $post_ids ) {
			return;
		}

		$sizes = $this->sizes_for( $post_ids );

		/**
		 * Filters which of some posts are indexed. Leave out those that no search should find.
		 *
		 * A post is only looked at again when it changes. If something else decides this, do_action(
		 * 'fast_site_search_reindex', $post_ids ) has the posts looked at.
		 *
		 * @param list<int> $post_ids Posts that every visitor may read, of the types that are indexed.
		 */
		$wanted = function_exists( 'apply_filters' )
			? (array) apply_filters( 'fast_site_search_post_ids', array_keys( $sizes ) )
			: array_keys( $sizes );
		$sizes  = array_intersect_key( $sizes, array_flip( array_map( intval( ... ), $wanted ) ) );
		$group  = array();
		$size   = 0;

		foreach ( $sizes as $post_id => $bytes ) {
			if ( $group && $size + $bytes > self::MOST_BYTES ) {
				yield from $this->read_together( $group );
				$group = array();
				$size  = 0;
			}

			$group[] = $post_id;
			$size   += $bytes;
		}

		if ( $group ) {
			yield from $this->read_together( $group );
		}

		$this->prefetched = array();
	}

	public function after( int $post_id, int $limit ): array {
		$this->bulk_mode   = true;
		$this->known_sizes = array();
		$this->prefetched  = array();

		$rows = $this->db->rows(
			'SELECT p.ID, p.post_type, p.post_status, p.post_modified, p.post_title, p.post_excerpt, p.post_author,
				LENGTH( p.post_content ) AS size,
				CASE WHEN LENGTH( p.post_content ) <= %d THEN p.post_content ELSE NULL END AS post_content
			FROM %i p FORCE INDEX (PRIMARY)
			WHERE p.ID > %d AND ' . $this->searchable->condition . ' ORDER BY p.ID LIMIT %d',
			array( self::INLINE_CONTENT_BYTES, $this->wpdb->posts, $post_id, ...$this->searchable->values, $limit )
		);

		$ids = array();

		foreach ( $rows as $row ) {
			$id                       = (int) $row['ID'];
			$ids[]                    = $id;
			$this->known_sizes[ $id ] = (int) $row['size'];
			$this->prefetched[ $id ]  = $row;
		}

		return $ids;
	}

	public function count(): int {
		return (int) $this->db->value( "SELECT COUNT(*) FROM %i p WHERE {$this->searchable->rough_condition}", array( $this->wpdb->posts, ...$this->searchable->values ) );
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 *
	 * @return array<int, int> Content byte lengths by post ID, in ID order.
	 */
	private function sizes_for( array $post_ids ): array {
		if ( $this->known_sizes && count( $post_ids ) === count( $this->known_sizes ) ) {
			$all_known = true;

			foreach ( $post_ids as $id ) {
				if ( ! isset( $this->known_sizes[ $id ] ) ) {
					$all_known = false;
					break;
				}
			}

			if ( $all_known ) {
				$sizes             = $this->known_sizes;
				$this->known_sizes = array();

				return $sizes;
			}
		}

		$this->known_sizes = array();

		return array_map(
			intval( ... ),
			array_column(
				$this->db->rows(
					'SELECT p.ID, LENGTH( p.post_content ) AS size FROM %i p WHERE p.ID IN (' . Database::marks( $post_ids, '%d' ) . ") AND {$this->searchable->condition} ORDER BY p.ID",
					array( $this->wpdb->posts, ...$post_ids, ...$this->searchable->values )
				),
				'size',
				'ID'
			)
		);
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 *
	 * @return iterable<Document>
	 */
	private function read_together( array $post_ids ): iterable {
		$authors   = $this->bulk_mode ? $this->author_map() : false;
		$posts     = array();
		$need_full = array();
		$need_body = array();

		foreach ( $post_ids as $id ) {
			if ( isset( $this->prefetched[ $id ] ) ) {
				$row = $this->prefetched[ $id ];
				unset( $this->prefetched[ $id ] );
				$posts[ $id ] = $row;

				if ( $row['post_content'] === null ) {
					$need_body[] = $id;
				}
			} else {
				$need_full[] = $id;
			}
		}

		if ( $need_body ) {
			foreach (
				$this->db->rows(
					'SELECT ID, post_content FROM %i WHERE ID IN (' . Database::marks( $need_body, '%d' ) . ')',
					array( $this->wpdb->posts, ...$need_body )
				) as $row
			) {
				$posts[ (int) $row['ID'] ]['post_content'] = (string) $row['post_content'];
			}
		}

		if ( $need_full ) {
			$fetched = $authors !== false
				? $this->db->rows(
					'SELECT p.ID, p.post_type, p.post_status, p.post_modified, p.post_title, p.post_content, p.post_excerpt, p.post_author
					FROM %i p
					WHERE p.ID IN (' . Database::marks( $need_full, '%d' ) . ") AND {$this->searchable->condition} ORDER BY p.ID",
					array( $this->wpdb->posts, ...$need_full, ...$this->searchable->values )
				)
				: $this->db->rows(
					'SELECT p.ID, p.post_type, p.post_status, p.post_modified, p.post_title, p.post_content, p.post_excerpt, p.post_author, u.display_name
					FROM %i p LEFT JOIN %i u ON u.ID = p.post_author
					WHERE p.ID IN (' . Database::marks( $need_full, '%d' ) . ") AND {$this->searchable->condition} ORDER BY p.ID",
					array( $this->wpdb->posts, $this->wpdb->users, ...$need_full, ...$this->searchable->values )
				);

			foreach ( $fetched as $row ) {
				$posts[ (int) $row['ID'] ] = $row;
			}
		}

		ksort( $posts, SORT_NUMERIC );

		// When prefetched rows exist on a site with > MAX_CACHED_USERS, fetch only this batch's author names once.
		$batch_authors = array();

		if ( $authors === false ) {
			$author_ids = array();

			foreach ( $posts as $post ) {
				if ( ! array_key_exists( 'display_name', $post ) ) {
					$uid = (int) ( $post['post_author'] ?? 0 );

					if ( $uid > 0 ) {
						$author_ids[ $uid ] = $uid;
					}
				}
			}

			if ( $author_ids ) {
				$ids = array_values( $author_ids );

				foreach (
					$this->db->rows(
						'SELECT ID, display_name FROM %i WHERE ID IN (' . Database::marks( $ids, '%d' ) . ')',
						array( $this->wpdb->users, ...$ids )
					) as $row
				) {
					$batch_authors[ (int) $row['ID'] ] = (string) $row['display_name'];
				}
			}
		}

		$fields = array_replace_recursive( array_fill_keys( $post_ids, array() ), $this->taxonomy_terms( $post_ids ), $this->meta( $post_ids ) );

		/**
		 * Filters text to index beside what WordPress has of some posts. With this a plugin can load its own data for all
		 * of them at once.
		 *
		 * @param array<int, array<string, string>> $fields   HTML or plain text by post ID and field name.
		 * @param list<int>                         $post_ids The posts.
		 */
		$fields = function_exists( 'apply_filters' )
			? (array) apply_filters( 'fast_site_search_batch_fields', $fields, $post_ids )
			: $fields;

		foreach ( $posts as $post ) {
			$id     = (int) $post['ID'];
			$author = $authors !== false
				? ( $authors[ (int) $post['post_author'] ] ?? '' )
				: ( array_key_exists( 'display_name', $post ) ? (string) $post['display_name'] : ( $batch_authors[ (int) ( $post['post_author'] ?? 0 ) ] ?? '' ) );
			$text   = array_replace(
				array(
					Field::TITLE   => (string) $post['post_title'],
					Field::CONTENT => (string) $post['post_content'],
					Field::EXCERPT => (string) $post['post_excerpt'],
					Field::AUTHOR  => $author,
				),
				(array) ( $fields[ $id ] ?? array() )
			);

			/**
			 * Filters the text to index for a post. Add a field of your own, or change what a field holds.
			 *
			 * @param array<string, string> $text    HTML or plain text by field name: title, content, excerpt, author,
			 *     meta:<key> and taxonomy:<name>.
			 * @param int                   $post_id The post.
			 */
			$text = function_exists( 'apply_filters' )
				? array_filter( (array) apply_filters( 'fast_site_search_fields', $text, $id ), is_scalar( ... ) )
				: $text;

			yield new Document( $id, (string) $post['post_type'], (string) $post['post_status'], (string) $post['post_modified'], array_map( fn ( mixed $html ) => $this->text->of( (string) $html ), $text ) );
		}
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 *
	 * @return array<int, array<string, string>> Term names by post and field.
	 */
	private function taxonomy_terms( array $post_ids ): array {
		if ( ! $this->corpus->taxonomies ) {
			return array();
		}

		$term_map = $this->bulk_mode ? $this->taxonomy_map() : false;

		if ( $term_map !== false ) {
			if ( ! $term_map ) {
				return array();
			}

			$rows = $this->db->rows(
				'SELECT object_id AS post_id, term_taxonomy_id, term_order FROM %i WHERE object_id IN (' . Database::marks( $post_ids, '%d' ) . ') ORDER BY object_id, term_order',
				array( $this->wpdb->term_relationships, ...$post_ids )
			);

			$grouped = array();

			foreach ( $rows as $row ) {
				$tt_id = (int) $row['term_taxonomy_id'];

				if ( ! isset( $term_map[ $tt_id ] ) ) {
					continue;
				}

				[ $taxonomy, $name, $term_id ] = $term_map[ $tt_id ];
				$field_name                    = Field::taxonomy( $taxonomy );

				$grouped[ (int) $row['post_id'] ][ $field_name ][] = array( (int) $row['term_order'], $term_id, $name );
			}

			$fields = array();

			foreach ( $grouped as $post_id => $of_post ) {
				foreach ( $of_post as $field_name => $items ) {
					if ( count( $items ) > 1 ) {
						usort(
							$items,
							static function ( array $a, array $b ): int {
								$by_order = $a[0] <=> $b[0];

								return $by_order !== 0 ? $by_order : ( $a[1] <=> $b[1] );
							}
						);
					}

					$fields[ $post_id ][ $field_name ] = implode( ' ', array_column( $items, 2 ) );
				}
			}

			return $fields;
		}

		return self::joined(
			$this->db->rows(
				'SELECT r.object_id AS post_id, x.taxonomy AS name, t.name AS text FROM %i r
				JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id
				JOIN %i t ON t.term_id = x.term_id
				WHERE r.object_id IN (' . Database::marks( $post_ids, '%d' ) . ') AND x.taxonomy IN (' . Database::marks( $this->corpus->taxonomies, '%s' ) . ')
				ORDER BY r.object_id, r.term_order, t.term_id',
				array( $this->wpdb->term_relationships, $this->wpdb->term_taxonomy, $this->wpdb->terms, ...$post_ids, ...$this->corpus->taxonomies )
			),
			Field::taxonomy( ... )
		);
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 *
	 * @return array<int, array<string, string>> Custom fields by post and field.
	 */
	private function meta( array $post_ids ): array {
		if ( ! $this->corpus->meta_keys ) {
			return array();
		}

		$keys = $this->bulk_mode ? $this->existing_meta_keys() : $this->corpus->meta_keys;

		if ( ! $keys ) {
			return array();
		}

		$rows = $this->db->rows(
			'SELECT post_id, meta_key AS name, meta_value AS text FROM %i
			WHERE post_id IN (' . Database::marks( $post_ids, '%d' ) . ') AND meta_key IN (' . Database::marks( $keys, '%s' ) . ')
			ORDER BY meta_id',
			array( $this->wpdb->postmeta, ...$post_ids, ...$keys )
		);

		// A serialized value is data for a program. The plugin that wrote it can add its text with a filter.
		return self::joined(
			array_filter( $rows, fn ( array $row ) => ! function_exists( 'is_serialized' ) || ! is_serialized( $row['text'] ) ),
			Field::meta( ... )
		);
	}

	/**
	 * Probes each configured meta key with LIMIT 1 so WordPress's prefix index meta_key(191) touches at most one row per
	 * key instead of scanning every matching row in wp_postmeta into a DISTINCT temp table.
	 *
	 * @return list<string>
	 */
	private function existing_meta_keys(): array {
		if ( $this->present_meta_keys === null ) {
			$found = array();

			foreach ( array_chunk( $this->corpus->meta_keys, 50 ) as $chunk ) {
				$branches = array();
				$args     = array();

				foreach ( $chunk as $key ) {
					$branches[] = '(SELECT %s AS meta_key FROM %i WHERE meta_key = %s LIMIT 1)';
					array_push( $args, $key, $this->wpdb->postmeta, $key );
				}

				$sql = count( $branches ) === 1 ? substr( $branches[0], 1, -1 ) : implode( ' UNION ALL ', $branches );

				foreach ( $this->db->column( $sql, $args ) as $present ) {
					if ( is_string( $present ) ) {
						$found[] = $present;
					}
				}
			}

			$this->present_meta_keys = $found;
		}

		return $this->present_meta_keys;
	}

	/**
	 * @return array<int, string>|false
	 */
	private function author_map(): array|false {
		if ( $this->authors !== null ) {
			return $this->authors;
		}

		$count = (int) $this->db->value( 'SELECT COUNT(*) FROM %i', array( $this->wpdb->users ) );

		if ( $count > self::MAX_CACHED_USERS ) {
			$this->authors = false;

			return false;
		}

		$this->authors = array();

		foreach ( $this->db->rows( 'SELECT ID, display_name FROM %i', array( $this->wpdb->users ) ) as $row ) {
			$this->authors[ (int) $row['ID'] ] = (string) $row['display_name'];
		}

		return $this->authors;
	}

	/**
	 * @return array<int, array{string, string, int}>|false
	 */
	private function taxonomy_map(): array|false {
		if ( $this->term_map !== null ) {
			return $this->term_map;
		}

		$count = (int) $this->db->value(
			'SELECT COUNT(*) FROM %i WHERE taxonomy IN (' . Database::marks( $this->corpus->taxonomies, '%s' ) . ')',
			array( $this->wpdb->term_taxonomy, ...$this->corpus->taxonomies )
		);

		if ( $count > self::MAX_CACHED_TERMS ) {
			$this->term_map = false;

			return false;
		}

		$this->term_map = array();

		if ( $count === 0 ) {
			return $this->term_map;
		}

		$rows = $this->db->rows(
			'SELECT x.term_taxonomy_id, x.taxonomy, t.name, t.term_id FROM %i x
			JOIN %i t ON t.term_id = x.term_id
			WHERE x.taxonomy IN (' . Database::marks( $this->corpus->taxonomies, '%s' ) . ')',
			array( $this->wpdb->term_taxonomy, $this->wpdb->terms, ...$this->corpus->taxonomies )
		);

		foreach ( $rows as $row ) {
			$this->term_map[ (int) $row['term_taxonomy_id'] ] = array( (string) $row['taxonomy'], (string) $row['name'], (int) $row['term_id'] );
		}

		return $this->term_map;
	}

	/**
	 * @param array<array{post_id: string, name: string, text: string|null}> $rows
	 * @param callable(string): string                                       $field Makes the field's name.
	 *
	 * @return array<int, array<string, string>>
	 */
	private static function joined( array $rows, callable $field ): array {
		$fields = array();

		foreach ( $rows as $row ) {
			$fields[ (int) $row['post_id'] ][ $field( $row['name'] ) ][] = $row['text'];
		}

		return array_map( fn ( array $of_post ) => array_map( fn ( array $texts ) => implode( ' ', $texts ), $of_post ), $fields );
	}
}
