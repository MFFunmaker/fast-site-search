<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Domain\Entry;
use IkesFastSiteSearch\Indexing\Domain\Index;
use IkesFastSiteSearch\Language\Domain\Stemmer;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

final readonly class WpdbIndex implements Index {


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

		( $this->transaction )( fn () => $this->replace( array_keys( $changes ), array_column( $entries, null, 'post_id' ) ) );

		// Not in the transaction. Newer versions of MariaDB end one that comes upon a row which another request has changed since
		// it began, and somebody may have saved one of these posts again. If this process ends before it gets here, the posts are
		// read once more, and the index has them already.
		foreach ( array_chunk( $changes, 200, true ) as $chunk ) {
			$this->db->run(
				'DELETE FROM %i WHERE ' . implode( ' OR ', array_fill( 0, count( $chunk ), '(post_id = %d AND revision = %d)' ) ),
				array( $this->tables->changes, ...array_merge( ...array_map( null, array_keys( $chunk ), $chunk ) ) )
			);
		}
	}

	public function posts(): int {
		return (int) $this->db->value( 'SELECT SUM( posts ) FROM %i', array( $this->tables->kinds ) );
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 * @param array<int, Entry>   $entries  By post.
	 */
	private function replace( array $post_ids, array $entries ): void {
		$catalog       = new Catalog( $this->db, $this->tables );
		$words         = new WordLists( $this->db, $this->tables->words );
		$common        = null;
		$stored        = $this->stored( $post_ids );
		$gone          = array();
		$rows          = array();
		$postings      = array();
		$counts        = array();
		$modified_only = array();

		foreach ( $post_ids as $post_id ) {
			$before = $stored[ $post_id ] ?? null;
			$after  = $entries[ $post_id ] ?? null;

			if ( $before && $after && $before['fingerprint'] === $after->fingerprint ) {
				if ( $before['modified'] !== $after->modified ) {
					$modified_only[ $post_id ] = $after->modified;
				}

				continue;
			}

			if ( ! $before && ! $after ) {
				continue;
			}

			$common ??= $words->common() ?? CommonWords::of( array() );
			$old      = array();
			$entry    = null;

			if ( $before ) {
				[ $lengths, $old ] = PackedEntry::unpack( $before['entry'], (int) $before['kind_id'], $common );
				$catalog->count( (int) $before['kind_id'], $lengths, -1 );
			}

			if ( $after ) {
				$entry  = PackedEntry::of( $after, $catalog );
				$rows[] = $entry->row( $common );
				$catalog->count( $entry->kind, $entry->lengths, 1 );
			} else {
				$gone[] = $post_id;
			}

			// Most words of a post stay as they are. Nothing is read or written for them.
			foreach ( $old as $term => $codes ) {
				if ( ! isset( $entry->codes[ $term ] ) ) {
					$postings[ $term ][ $post_id ] = '';
					$counts[ $term ]               = ( $counts[ $term ] ?? 0 ) - 1;
				} elseif ( $entry->codes[ $term ] !== $codes ) {
					$postings[ $term ][ $post_id ] = $entry->postings[ $term ];
				}
			}

			foreach ( array_diff_key( $entry->postings ?? array(), $old ) as $term => $of_post ) {
				$postings[ $term ][ $post_id ] = $of_post;
				$counts[ $term ]               = ( $counts[ $term ] ?? 0 ) + 1;
			}
		}

		$this->update_modified_dates( $modified_only );

		if ( ! $postings && ! $rows && ! $gone ) {
			return;
		}

		$this->sync_terms_and_blocks( $postings, $counts, $catalog, $words );
		PackedEntry::save( $rows, $this->db, $this->tables->posts );

		if ( $gone ) {
			$this->db->run( 'DELETE FROM %i WHERE post_id IN (' . Database::marks( $gone, '%d' ) . ')', array( $this->tables->posts, ...$gone ) );
		}

		$catalog->save();
	}

	/**
	 * Updates post_modified in batches for posts whose indexed text fingerprint did not change.
	 *
	 * @param array<int, string> $modified_only By post_id => modified DATETIME.
	 */
	private function update_modified_dates( array $modified_only ): void {
		if ( ! $modified_only ) {
			return;
		}

		if ( count( $modified_only ) === 1 ) {
			$post_id = array_key_first( $modified_only );
			$this->db->run( 'UPDATE %i SET modified = %s WHERE post_id = %d', array( $this->tables->posts, $modified_only[ $post_id ], $post_id ) );

			return;
		}

		foreach ( array_chunk( $modified_only, 500, true ) as $chunk ) {
			$cases = array();
			$args  = array( $this->tables->posts );

			foreach ( $chunk as $post_id => $modified ) {
				$cases[] = 'WHEN %d THEN %s';
				array_push( $args, $post_id, $modified );
			}

			$ids = array_keys( $chunk );
			array_push( $args, ...$ids );

			$this->db->run(
				'UPDATE %i SET modified = CASE post_id ' . implode( ' ', $cases ) . ' END WHERE post_id IN (' . Database::marks( $ids, '%d' ) . ')',
				$args
			);
		}
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 *
	 * @return array<int, array<string, string>>
	 */
	private function stored( array $post_ids ): array {
		return array_column(
			$this->db->rows(
				'SELECT post_id, kind_id, modified, fingerprint, entry FROM %i WHERE post_id IN (' . Database::marks( $post_ids, '%d' ) . ')',
				array( $this->tables->posts, ...$post_ids )
			),
			null,
			'post_id'
		);
	}

	/**
	 * Writes the terms of the changed posts, where they occur, and the words that a misspelled one may mean.
	 *
	 * @param array<int|string, array<int, string>> $postings By term and post.
	 * @param array<int|string, int>                $counts   Net change in post count by term.
	 */
	private function sync_terms_and_blocks( array $postings, array $counts, Catalog $catalog, WordLists $words ): void {
		if ( ! $postings && ! $counts ) {
			return;
		}

		$all_terms = array_map( strval( ... ), array_keys( $postings + $counts ) );
		$new       = array();
		$gone      = array();
		$by_id     = array();

		foreach ( Database::portions( $all_terms ) as $terms ) {
			$before = array_column(
				$this->db->rows( 'SELECT id, term, posts FROM %i WHERE term IN (' . Database::marks( $terms, '%s' ) . ')', array( $this->tables->terms, ...$terms ) ),
				null,
				'term'
			);
			$rows   = array();
			$unused = array();

			foreach ( $terms as $term ) {
				$delta     = $counts[ $term ] ?? 0;
				$had       = isset( $before[ $term ] );
				$old_posts = $had ? (int) $before[ $term ]['posts'] : 0;
				$posts     = $old_posts + $delta;

				if ( $posts <= 0 ) {
					if ( $had ) {
						$unused[] = $term;
						$gone[]   = $term;

						if ( isset( $postings[ $term ] ) ) {
							$by_id[ (int) $before[ $term ]['id'] ] = $postings[ $term ];
						}
					}

					continue;
				}

				if ( $had ) {
					$id = (int) $before[ $term ]['id'];

					if ( $delta !== 0 ) {
						$rows[] = array( $id, $term, '', '', $posts );
					}
				} else {
					$id     = $catalog->new_term();
					$new[]  = $term;
					$rows[] = array( $id, $term, $this->stemmer->stem( $term ), mb_substr( $term, 0, 2 ), $posts );
				}

				if ( isset( $postings[ $term ] ) ) {
					$by_id[ $id ] = $postings[ $term ];
				}
			}

			if ( $rows ) {
				$this->db->insert(
					'INSERT INTO %i (id, term, stem, prefix, posts)',
					array( $this->tables->terms ),
					'(%d,%s,%s,%s,%d)',
					$rows,
					'ON DUPLICATE KEY UPDATE posts = VALUES( posts )'
				);
			}

			if ( $unused ) {
				$this->db->run( 'DELETE FROM %i WHERE term IN (' . Database::marks( $unused, '%s' ) . ')', array( $this->tables->terms, ...$unused ) );
			}
		}

		if ( $by_id ) {
			( new Blocks( $this->db, $this->tables->postings ) )->change( $by_id );
		}

		$words->change( $new, $gone );
	}
}
