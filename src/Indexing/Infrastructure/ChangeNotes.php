<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Domain\Generation;
use IkesFastSiteSearch\Indexing\Domain\IndexStates;
use IkesFastSiteSearch\Shared\Infrastructure\Cache;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use IkesFastSiteSearch\Shared\Infrastructure\RiskyWork;
use wpdb;

/**
 * Notes that posts have changed, for every index of the site. This happens inside the request that changes them, so it
 * is one quick statement for each index, however many posts there are.
 */
final readonly class ChangeNotes {

	/** So many posts are compared at once. */
	private const int COMPARED = 500;

	/**
	 * The revision of a post that only shows something that has changed, such as a pattern or the name of a category. One that
	 * somebody has changed gets the time, and those with the highest are indexed first.
	 */
	private const int SHOWS_A_CHANGE = 1;

	/**
	 * @param RiskyWork $printing Which posts are not printed because they have ended PHP.
	 */
	public function __construct(
		private Database $db,
		private wpdb $wpdb,
		private IndexStates $states,
		private RiskyWork $printing,
	) {}

	/**
	 * @param list<int> $post_ids   Any posts, also of kinds that are not indexed.
	 * @param int|null  $revision   The time, if it is not given.
	 * @param bool      $noted_next Set to true when a building next generation also received changes.
	 *
	 * @return list<int> Post IDs that matched the live index (or searchable corpus) and were queued.
	 */
	public function posts( array $post_ids, ?int $revision = null, bool &$noted_next = false ): array {
		$noted_next = false;

		if ( ! $post_ids ) {
			return array();
		}

		$state = $this->states->latest();

		if ( ! $state->live() && ! $state->next() ) {
			return array();
		}

		$revision ??= time();
		$all_found = array();
		$try_again = array();

		sort( $post_ids );

		// Each of them is in one statement three times.
		foreach ( Database::portions( $post_ids, 20 ) as $chunk ) {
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
					array_push( $all_found, ...$matched );
					array_push( $try_again, ...$matched );
					$this->note( $state->live(), 'VALUES ' . Database::marks( $matched, "(%d,$revision)" ), $matched );
				}
			}

			if ( $state->next() ) {
				// Whatever is being read into the new index is not in its tables yet, so nothing can be left out.
				$noted_next = true;
				array_push( $try_again, ...$chunk );
				$this->note( $state->next(), 'VALUES ' . Database::marks( $chunk, "(%d,$revision)" ), $chunk );
			}
		}

		if ( $try_again ) {
			$this->printing->try_again( array_values( array_unique( $try_again ) ) );
		}

		return $all_found;
	}

	/**
	 * Notes those of the next posts that only members may read now and everybody could before, or the other way round.
	 *
	 * @param int               $after       The last post that was looked at.
	 * @param array<Generation> $generations The indexes that say how it was before.
	 *
	 * @return int|null The last post that it looked at, or null when there are no more.
	 */
	public function opened_and_protected( int $after, MembersOnly $members_only, array $generations ): ?int {
		$lists = array();
		$args  = array();

		foreach ( $generations as $generation ) {
			// When nobody keeps posts for members, only those can have changed that were for members before.
			foreach ( $members_only->has_anyone_to_ask() ? array( 0, 1 ) : array( 1 ) as $was ) {
				$lists[] = '( SELECT post_id, members_only FROM %i WHERE members_only = %d AND post_id > %d ORDER BY post_id LIMIT %d )';
				array_push( $args, $this->tables( $generation )->posts, $was, $after, self::COMPARED );
			}
		}

		$before = $lists ? $this->db->rows(
			'SELECT post_id, MIN( members_only ) AS lowest, MAX( members_only ) AS highest FROM ( ' . implode( ' UNION ALL ', $lists ) . ' ) indexed GROUP BY post_id ORDER BY post_id LIMIT %d',
			array( ...$args, self::COMPARED )
		) : array();

		if ( ! $before ) {
			return null;
		}

		$post_ids = array_map( intval( ... ), array_column( $before, 'post_id' ) );
		$are      = array_flip( $members_only->among( $post_ids ) );
		$changed  = array_filter( $before, fn ( array $post ) => isset( $are[ $post['post_id'] ] ) ? $post['lowest'] === '0' : $post['highest'] === '1' );

		if ( $changed ) {
			$this->posts( array_map( intval( ... ), array_column( $changed, 'post_id' ) ) );
		}

		return max( $post_ids );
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
	 * Notes all posts with one of these texts, and those that show such a post as a synced pattern. Narrowed to indexed
	 * post types/statuses plus synced patterns (wp_block) and scanned in ID-keyset chunks to avoid scanning unrelated
	 * post types (orders, actions, attachments) or holding long table locks.
	 *
	 * @param list<string> $texts
	 */
	public function with_text( array $texts ): void {
		$kept = $this->states->latest()->kept();

		if ( ! $texts || ! $kept ) {
			return;
		}

		$post_types    = array( 'wp_block' );
		$post_statuses = array( 'publish' );

		foreach ( $kept as $generation ) {
			array_push( $post_types, ...$generation->blueprint->corpus->types );
			array_push( $post_statuses, ...$generation->blueprint->corpus->statuses );
		}

		$post_types    = array_values( array_unique( $post_types ) );
		$post_statuses = array_values( array_unique( $post_statuses ) );
		$type_marks    = Database::marks( $post_types, '%s' );
		$status_marks  = Database::marks( $post_statuses, '%s' );
		$types         = array();
		$chunk_size    = 5000;

		while ( $texts ) {
			$new_blocks = array();
			$like_pairs = array_map(
				static function ( string $text ): array {
					$like = '%' . addcslashes( $text, '_%\\' ) . '%';

					return array( $like, $like );
				},
				$texts
			);

			foreach ( Database::portions( $like_pairs, 64 ) as $pair_portion ) {
				$like_args = array_merge( ...$pair_portion );
				$like_sql  = implode( ' OR ', array_fill( 0, count( $pair_portion ), 'post_content LIKE %s OR post_excerpt LIKE %s' ) );
				$last_id   = 0;

				do {
					$found       = $this->db->rows(
						"SELECT ID, post_type FROM %i WHERE ID > %d AND post_type IN ($type_marks) AND post_status IN ($status_marks) AND ($like_sql) ORDER BY ID LIMIT %d",
						array( $this->wpdb->posts, $last_id, ...$post_types, ...$post_statuses, ...$like_args, $chunk_size )
					);
					$found_count = count( $found );

					foreach ( $found as $row ) {
						$id        = (int) $row['ID'];
						$post_type = (string) $row['post_type'];
						$last_id   = $id;

						if ( ! isset( $types[ $id ] ) ) {
							$types[ $id ] = $post_type;

							if ( $post_type === 'wp_block' ) {
								$new_blocks[] = $id;
							}
						}
					}
				} while ( $found_count === $chunk_size );
			}

			$texts = $new_blocks ? array_merge( ...array_map( self::of_pattern( ... ), $new_blocks ) ) : array();
		}

		$this->posts( array_keys( $types ), self::SHOWS_A_CHANGE );
	}

	/**
	 * @return list<string> A post that shows this synced pattern has one of them in its text.
	 */
	public static function of_pattern( int $pattern_id ): array {
		return array( "\"ref\":$pattern_id}", "\"ref\":$pattern_id," );
	}

	/**
	 * Notes the posts that have ended PHP when they were printed.
	 *
	 * @return list<string> Any other post with one of these texts was read without the block or shortcode that did it.
	 */
	public function unprinted(): array {
		$given_up = $this->printing->given_up();

		if ( $given_up ) {
			$ids = array_keys( $given_up );
			$this->printing->try_again( $ids );
			$this->posts( $ids, self::SHOWS_A_CHANGE );
		}

		return array_merge( ...array_map( fn ( string $name ) => array( "[$name", '<!-- wp:' . strip_core_block_namespace( $name ) ), PostPrinter::dangerous( $given_up ) ) );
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

			$this->note( $generation, 'SELECT p.ID, ' . self::SHOWS_A_CHANGE . " FROM %i p $which AND {$searchable->condition}", array( $this->wpdb->posts, ...$args, ...$searchable->values ) );
		}
	}

	/**
	 * @param string           $posts A statement that gives post IDs, each with a revision.
	 * @param list<int|string> $args
	 */
	private function note( Generation $generation, string $posts, array $args ): void {
		$changed = $this->db->run(
			"INSERT INTO %i (post_id, revision) $posts ON DUPLICATE KEY UPDATE revision = GREATEST( revision + 1, VALUES( revision ) ), is_failed = 0, failure = ''",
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
