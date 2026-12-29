<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use FastSiteSearch\Indexing\Domain\Corpus;
use FastSiteSearch\Indexing\Domain\Document;
use FastSiteSearch\Indexing\Domain\Documents;
use FastSiteSearch\Indexing\Domain\Field;
use FastSiteSearch\Shared\Infrastructure\Database;
use wpdb;

/**
 * Reads many posts with a few queries, and without filling WordPress's object cache.
 */
final readonly class WpdbDocuments implements Documents {

	/** So much text is read at once at most, or a few very long posts would take all memory. */
	private const int MOST_BYTES = 2_000_000;

	private SearchablePosts $searchable;

	public function __construct(
		private Database $db,
		private wpdb $wpdb,
		private Corpus $corpus,
		private PostText $text,
	) {
		$this->searchable = new SearchablePosts( $corpus );
	}

	public function read( array $post_ids ): iterable {
		$sizes = $post_ids ? array_column(
			$this->db->rows(
				'SELECT p.ID, LENGTH( p.post_content ) AS size FROM %i p WHERE p.ID IN (' . Database::marks( $post_ids, '%d' ) . ") AND {$this->searchable->condition} ORDER BY p.ID",
				array( $this->wpdb->posts, ...$post_ids, ...$this->searchable->values )
			),
			'size',
			'ID'
		) : array();

		/**
		 * Filters which of some posts are indexed. Leave out those that no search should find.
		 *
		 * A post is only looked at again when it changes. If something else decides this, do_action(
		 * 'fast_site_search_reindex', $post_ids ) has the posts looked at.
		 *
		 * @param list<int> $post_ids Posts that every visitor may read, of the types that are indexed.
		 */
		$wanted = (array) apply_filters( 'fast_site_search_post_ids', array_keys( $sizes ) );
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
	}

	public function after( int $post_id, int $limit ): array {
		return array_map(
			intval( ... ),
			$this->db->column(
				"SELECT p.ID FROM %i p FORCE INDEX (PRIMARY) WHERE p.ID > %d AND {$this->searchable->condition} ORDER BY p.ID LIMIT %d",
				array( $this->wpdb->posts, $post_id, ...$this->searchable->values, $limit )
			)
		);
	}

	public function count(): int {
		return (int) $this->db->value( "SELECT COUNT(*) FROM %i p WHERE {$this->searchable->condition}", array( $this->wpdb->posts, ...$this->searchable->values ) );
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 *
	 * @return iterable<Document>
	 */
	private function read_together( array $post_ids ): iterable {
		$posts = $this->db->rows(
			'SELECT p.ID, p.post_type, p.post_status, p.post_modified, p.post_title, p.post_content, p.post_excerpt, u.display_name
			FROM %i p LEFT JOIN %i u ON u.ID = p.post_author
			WHERE p.ID IN (' . Database::marks( $post_ids, '%d' ) . ") AND {$this->searchable->condition} ORDER BY p.ID",
			array( $this->wpdb->posts, $this->wpdb->users, ...$post_ids, ...$this->searchable->values )
		);

		$fields = array_replace_recursive( array_fill_keys( $post_ids, array() ), $this->taxonomy_terms( $post_ids ), $this->meta( $post_ids ) );

		/**
		 * Filters text to index beside what WordPress has of some posts. With this a plugin can load its own data for all
		 * of them at once.
		 *
		 * @param array<int, array<string, string>> $fields   HTML or plain text by post ID and field name.
		 * @param list<int>                         $post_ids The posts.
		 */
		$fields = (array) apply_filters( 'fast_site_search_batch_fields', $fields, $post_ids );

		foreach ( $posts as $post ) {
			$id   = (int) $post['ID'];
			$text = array(
				Field::TITLE   => $post['post_title'],
				Field::CONTENT => $post['post_content'],
				Field::EXCERPT => $post['post_excerpt'],
				Field::AUTHOR  => (string) $post['display_name'],
				...(array) ( $fields[ $id ] ?? array() ),
			);

			/**
			 * Filters the text to index for a post. Add a field of your own, or change what a field holds.
			 *
			 * @param array<string, string> $text    HTML or plain text by field name: title, content, excerpt, author,
			 *     meta:<key> and taxonomy:<name>.
			 * @param int                   $post_id The post.
			 */
			$text = array_filter( (array) apply_filters( 'fast_site_search_fields', $text, $id ), is_scalar( ... ) );

			yield new Document( $id, $post['post_type'], $post['post_status'], $post['post_modified'], array_map( fn ( mixed $html ) => $this->text->of( (string) $html ), $text ) );
		}
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 *
	 * @return array<int, array<string, string>> Term names by post and field.
	 */
	private function taxonomy_terms( array $post_ids ): array {
		return $this->corpus->taxonomies ? self::joined(
			$this->db->rows(
				'SELECT r.object_id AS post_id, x.taxonomy AS name, t.name AS text FROM %i r
				JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id
				JOIN %i t ON t.term_id = x.term_id
				WHERE r.object_id IN (' . Database::marks( $post_ids, '%d' ) . ') AND x.taxonomy IN (' . Database::marks( $this->corpus->taxonomies, '%s' ) . ')
				ORDER BY r.object_id, r.term_order, t.term_id',
				array( $this->wpdb->term_relationships, $this->wpdb->term_taxonomy, $this->wpdb->terms, ...$post_ids, ...$this->corpus->taxonomies )
			),
			Field::taxonomy( ... )
		) : array();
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

		$rows = $this->db->rows(
			'SELECT post_id, meta_key AS name, meta_value AS text FROM %i
			WHERE post_id IN (' . Database::marks( $post_ids, '%d' ) . ') AND meta_key IN (' . Database::marks( $this->corpus->meta_keys, '%s' ) . ')
			ORDER BY meta_id',
			array( $this->wpdb->postmeta, ...$post_ids, ...$this->corpus->meta_keys )
		);

		// A serialized value is data for a program. The plugin that wrote it can add its text with a filter.
		return self::joined( array_filter( $rows, fn ( array $row ) => ! is_serialized( $row['text'] ) ), Field::meta( ... ) );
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
