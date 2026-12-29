<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use FastSiteSearch\Core\Infrastructure\Database;
use FastSiteSearch\Indexing\Domain\Document;
use FastSiteSearch\Indexing\Domain\Documents;
use FastSiteSearch\Indexing\Domain\Field;
use wpdb;

/**
 * Reads many posts in three queries, without filling WordPress's object cache with them.
 */
final readonly class WpdbDocuments implements Documents {

	public function __construct(
		private Database $db,
		private wpdb $wpdb,
		private SearchablePosts $searchable,
	) {}

	public function read( array $post_ids ): array {
		$posts = $this->db->rows(
			"SELECT p.ID, p.post_type, p.post_title, p.post_content, p.post_excerpt, u.display_name
			FROM {$this->wpdb->posts} p LEFT JOIN {$this->wpdb->users} u ON u.ID = p.post_author
			WHERE p.ID IN ({$this->db->ids( $post_ids )}) AND {$this->searchable->condition( 'p' )}"
		);

		if ( ! $posts ) {
			return array();
		}

		$found     = array_map( intval( ... ), array_column( $posts, 'ID' ) );
		$more      = array_replace_recursive( $this->taxonomy_terms( $found ), $this->meta( $found ) );
		$documents = array();

		foreach ( $posts as $post ) {
			$id     = (int) $post['ID'];
			$fields = array(
				Field::TITLE   => $this->text( $post['post_title'] ),
				Field::CONTENT => $this->text( $post['post_content'] ),
				Field::EXCERPT => $this->text( $post['post_excerpt'] ),
				Field::AUTHOR  => (string) $post['display_name'],
				...$more[ $id ] ?? array(),
			);

			/**
			 * Filters the text indexed for a post. Add a field of your own, or change what a field holds.
			 *
			 * @param array<string, string> $fields  Plain text by field name: title, content, excerpt, author, meta:<key>
			 *     and taxonomy:<name>.
			 * @param int                   $post_id The post.
			 */
			$fields = (array) apply_filters( 'fast_site_search_fields', $fields, $id );

			$documents[] = new Document( $id, $post['post_type'], array_map( strval( ... ), $fields ) );
		}

		return $documents;
	}

	/**
	 * @param list<int> $post_ids
	 *
	 * @return array<int, array<string, string>> Term names by post and field.
	 */
	private function taxonomy_terms( array $post_ids ): array {
		$fields = array();

		foreach ( $this->db->rows(
			"SELECT r.object_id, x.taxonomy, t.name FROM {$this->wpdb->term_relationships} r
			JOIN {$this->wpdb->term_taxonomy} x ON x.term_taxonomy_id = r.term_taxonomy_id
			JOIN {$this->wpdb->terms} t ON t.term_id = x.term_id
			WHERE r.object_id IN ({$this->db->ids( $post_ids )}) AND x.taxonomy IN ({$this->db->strings( $this->searchable->taxonomies() )})"
		) as $row ) {
			$text = &$fields[ (int) $row['object_id'] ][ Field::taxonomy( $row['taxonomy'] ) ];
			$text = trim( $text . ' ' . $this->text( $row['name'] ) );
			unset( $text );
		}

		return $fields;
	}

	/**
	 * @param list<int> $post_ids
	 *
	 * @return array<int, array<string, string>> Custom fields by post and field.
	 */
	private function meta( array $post_ids ): array {
		$fields = array();
		$keys   = $this->searchable->meta_keys();

		foreach ( $keys ? $this->db->rows(
			"SELECT post_id, meta_key, meta_value FROM {$this->wpdb->postmeta}
			WHERE post_id IN ({$this->db->ids( $post_ids )}) AND meta_key IN ({$this->db->strings( $keys )})"
		) : array() as $row ) {
			// A serialized value is data for a program. The plugin that wrote it can add its text with the filter above.
			if ( ! is_serialized( $row['meta_value'] ) ) {
				$text = &$fields[ (int) $row['post_id'] ][ Field::meta( $row['meta_key'] ) ];
				$text = trim( $text . ' ' . $this->text( $row['meta_value'] ) );
				unset( $text );
			}
		}

		return $fields;
	}

	/**
	 * The words a reader sees. Shortcodes lose their tags but keep what is between them, which page builders need.
	 */
	private function text( ?string $html ): string {
		$html = (string) $html;

		if ( str_contains( $html, '[' ) && $GLOBALS['shortcode_tags'] ) {
			$names = implode( '|', array_map( preg_quote( ... ), array_keys( $GLOBALS['shortcode_tags'] ) ) );
			$html  = preg_replace( "~\[/?(?:$names)(?![\w-])[^\]]*\]~", ' ', $html ) ?? $html;
		}

		// Tags become spaces, so the words of two table cells don't run together.
		return html_entity_decode( wp_strip_all_tags( str_replace( '<', ' <', $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
