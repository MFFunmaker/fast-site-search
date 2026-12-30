<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use FastSiteSearch\Indexing\Domain\Generation;
use FastSiteSearch\Indexing\Domain\IndexStates;
use FastSiteSearch\Shared\Infrastructure\Cache;
use FastSiteSearch\Shared\Infrastructure\Database;
use wpdb;

/**
 * Notes that posts have changed, for every index of the site. This happens inside the request that changes them, so it
 * is one quick statement for each index, however many posts there are.
 */
final readonly class ChangeNotes {

	public function __construct(
		private Database $db,
		private wpdb $wpdb,
		private IndexStates $states,
	) {}

	/**
	 * @param list<int> $post_ids Any posts, also of kinds that are not indexed.
	 */
	public function posts( array $post_ids ): void {
		$state = $this->states->latest();

		sort( $post_ids );

		foreach ( array_chunk( $post_ids, 1000 ) as $chunk ) {
			if ( $state->live() ) {
				$tables     = $this->tables( $state->live() );
				$searchable = new SearchablePosts( $state->live()->blueprint->corpus );
				$marks      = Database::marks( $chunk, '%d' );

				// A post that is indexed at this moment moves from the changes to the index, so they are looked at in that order.
				// Selecting first avoids InnoDB shared locks on changes and posts in the opposite order of WpdbIndex::apply().
				$matched = array_map(
					intval( ... ),
					$this->db->column(
						"SELECT post_id FROM ( SELECT post_id FROM %i WHERE post_id IN ($marks)
						UNION SELECT post_id FROM %i WHERE post_id IN ($marks)
						UNION SELECT p.ID FROM %i p WHERE p.ID IN ($marks) AND {$searchable->condition} ) changed ORDER BY post_id",
						array( $tables->changes, ...$chunk, $tables->posts, ...$chunk, $this->wpdb->posts, ...$chunk, ...$searchable->values )
					)
				);

				if ( $matched ) {
					$this->note( $state->live(), 'VALUES ' . Database::marks( $matched, '(%d)' ), $matched );
				}
			}

			if ( $state->next() ) {
				// Whatever is being read into the new index is not in its tables yet, so nothing can be left out.
				$this->note( $state->next(), 'VALUES ' . Database::marks( $chunk, '(%d)' ), $chunk );
			}
		}
	}

	/**
	 * Notes all posts that have this term of a taxonomy.
	 */
	public function with_term( int $term_taxonomy_id ): void {
		$this->indexed_posts( 'JOIN %i r ON r.object_id = p.ID WHERE r.term_taxonomy_id = %d', array( $this->wpdb->term_relationships, $term_taxonomy_id ) );
	}

	public function by_author( int $user_id ): void {
		$this->indexed_posts( 'WHERE p.post_author = %d', array( $user_id ) );
	}

	/**
	 * @return list<int> The posts that have this custom field.
	 */
	public function posts_with_meta( string $key ): array {
		return array_map( intval( ... ), $this->db->column( 'SELECT DISTINCT post_id FROM %i WHERE meta_key = %s', array( $this->wpdb->postmeta, $key ) ) );
	}

	public function has_taxonomy( string $taxonomy ): bool {
		return (bool) array_filter( $this->states->current()->kept(), fn ( Generation $generation ) => in_array( $taxonomy, $generation->blueprint->corpus->taxonomies, true ) );
	}

	public function has_meta( string $key ): bool {
		return (bool) array_filter( $this->states->current()->kept(), fn ( Generation $generation ) => in_array( $key, $generation->blueprint->corpus->meta_keys, true ) );
	}

	/**
	 * @param string           $which A join and a condition on the posts, called p.
	 * @param list<int|string> $args
	 */
	private function indexed_posts( string $which, array $args ): void {
		foreach ( $this->states->latest()->kept() as $generation ) {
			$searchable = new SearchablePosts( $generation->blueprint->corpus );

			$this->note( $generation, "SELECT p.ID FROM %i p $which AND {$searchable->condition}", array( $this->wpdb->posts, ...$args, ...$searchable->values ) );
		}
	}

	/**
	 * @param string           $posts A statement that gives post IDs.
	 * @param list<int|string> $args
	 */
	private function note( Generation $generation, string $posts, array $args ): void {
		$changed = $this->db->run(
			"INSERT INTO %i (post_id) $posts ON DUPLICATE KEY UPDATE revision = revision + 1, is_failed = 0, failure = ''",
			array( $this->tables( $generation )->changes, ...$args )
		);

		if ( $changed > 0 ) {
			Cache::bump_results();
		}
	}

	private function tables( Generation $generation ): Tables {
		return new Tables( $this->db, $this->wpdb->prefix, $generation->number );
	}
}
