<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use FastSiteSearch\Indexing\Domain\Entry;
use FastSiteSearch\Indexing\Domain\Index;
use FastSiteSearch\Language\Domain\Stemmer;
use FastSiteSearch\Shared\Infrastructure\Database;

final readonly class WpdbIndex implements Index {

	/** The object cache group whose last change is that of the index. */
	public const string CACHE_GROUP = 'fast-site-search';

	public function __construct(
		private Database $db,
		private Tables $tables,
		private IndexTransaction $transaction,
		private Stemmer $stemmer,
	) {}

	public function apply( array $changes, array $entries ): void {
		if ( ! $changes ) {
			return;
		}

		( $this->transaction )(
			function () use ( $changes, $entries ): void {
				$this->replace( array_keys( $changes ), array_column( $entries, null, 'post_id' ) );

				// Last, because a request that notes one of these posts meanwhile waits from here on.
				foreach ( array_chunk( $changes, 200, true ) as $chunk ) {
					$this->db->run(
						'DELETE FROM %i WHERE ' . implode( ' OR ', array_fill( 0, count( $chunk ), '(post_id = %d AND revision = %d)' ) ),
						array( $this->tables->changes, ...array_merge( ...array_map( null, array_keys( $chunk ), $chunk ) ) )
					);
				}
			}
		);

		wp_cache_set_last_changed( self::CACHE_GROUP );
	}

	public function posts(): int {
		return (int) $this->db->value( 'SELECT SUM( posts ) FROM %i', array( $this->tables->kinds ) );
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 * @param array<int, Entry>   $entries  By post.
	 */
	private function replace( array $post_ids, array $entries ): void {
		$catalog  = new Catalog( $this->db, $this->tables );
		$stored   = $this->stored( $post_ids );
		$gone     = array();
		$rows     = array();
		$postings = array();
		$counts   = array();

		foreach ( $post_ids as $post_id ) {
			$before = $stored[ $post_id ] ?? null;
			$after  = $entries[ $post_id ] ?? null;

			if ( $before && $after && bin2hex( $before['fingerprint'] ) === $after->fingerprint ) {
				$this->db->run( 'UPDATE %i SET modified = %s WHERE post_id = %d', array( $this->tables->posts, $after->modified, $post_id ) );
				continue;
			}

			if ( $before ) {
				$catalog->count( (int) $before['kind_id'], PackedEntry::lengths( $before['lengths'] ), -1 );

				foreach ( PackedEntry::terms( $before['terms'] ) as $term ) {
					$postings[ $term ][ $post_id ] = '';
					$counts[ $term ]               = ( $counts[ $term ] ?? 0 ) - 1;
				}
			}

			if ( $after ) {
				$entry  = PackedEntry::of( $after, $catalog );
				$rows[] = $entry->row();
				$catalog->count( $entry->kind, $entry->lengths, 1 );

				foreach ( $entry->postings as $term => $of_post ) {
					$postings[ $term ][ $post_id ] = $of_post;
					$counts[ $term ]               = ( $counts[ $term ] ?? 0 ) + 1;
				}
			} elseif ( $before ) {
				$gone[] = $post_id;
			}
		}

		( new Blocks( $this->db, $this->tables->postings ) )->change( $postings );
		$this->count_terms( array_filter( $counts ) );
		PackedEntry::save( $rows, $this->db, $this->tables->posts );

		if ( $gone ) {
			$this->db->run( 'DELETE FROM %i WHERE post_id IN (' . Database::marks( $gone, '%d' ) . ')', array( $this->tables->posts, ...$gone ) );
		}

		$catalog->save();
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 *
	 * @return array<int, array<string, string>>
	 */
	private function stored( array $post_ids ): array {
		return array_column(
			$this->db->rows(
				'SELECT post_id, kind_id, fingerprint, lengths, terms FROM %i WHERE post_id IN (' . Database::marks( $post_ids, '%d' ) . ')',
				array( $this->tables->posts, ...$post_ids )
			),
			null,
			'post_id'
		);
	}

	/**
	 * @param array<int|string, int> $counts In how many more or fewer posts each term is.
	 */
	private function count_terms( array $counts ): void {
		$new  = array();
		$gone = array();

		foreach ( array_chunk( $counts, 1000, true ) as $chunk ) {
			$terms  = array_map( strval( ... ), array_keys( $chunk ) );
			$before = array_column(
				$this->db->rows( 'SELECT term, posts FROM %i WHERE term IN (' . Database::marks( $terms, '%s' ) . ')', array( $this->tables->terms, ...$terms ) ),
				'posts',
				'term'
			);
			$rows   = array();
			$unused = array();

			foreach ( $terms as $term ) {
				$posts = ( $before[ $term ] ?? 0 ) + $chunk[ $term ];

				if ( $posts <= 0 ) {
					$unused[] = $term;
					continue;
				}

				$rows[] = array( $term, $this->stemmer->stem( $term ), $posts );

				if ( ! isset( $before[ $term ] ) ) {
					$new[] = $term;
				}
			}

			$this->db->insert( 'INSERT INTO %i (term, stem, posts)', array( $this->tables->terms ), '(%s,%s,%d)', $rows, 'ON DUPLICATE KEY UPDATE posts = VALUES( posts )' );

			if ( $unused ) {
				$this->db->run( 'DELETE FROM %i WHERE term IN (' . Database::marks( $unused, '%s' ) . ')', array( $this->tables->terms, ...$unused ) );
				array_push( $gone, ...$unused );
			}
		}

		( new NearbyWords( $this->db, $this->tables->nearby ) )->change( $new, $gone );
	}
}
