<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Domain\Entry;
use IkesFastSiteSearch\Indexing\Domain\Index;
use IkesFastSiteSearch\Language\Domain\Stemmer;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

final readonly class WpdbIndex implements Index {

	/** So many bytes of what the index has of posts are read at once, however small they are packed. */
	private const int MOST_BYTES = 200_000;

	/**
	 * With more changes than this, one for each term of each post, the other posts wait for the next transaction. Posts that come in
	 * with new texts seldom have as many together, see IndexChanges.
	 */
	private const int MOST_TERMS = 20_000;

	/** So many terms are written at once. Each needs about a kilobyte of memory, and a single post can have very many. */
	private const int WRITTEN = 5000;

	public function __construct(
		private Database $db,
		private Tables $tables,
		private IndexTransaction $transaction,
		private Stemmer $stemmer,
	) {}

	public function apply( array $changes, array $entries ): void {
		$entries = array_column( $entries, null, 'post_id' );

		foreach ( $this->portions( $changes ) as $portion ) {
			while ( $portion ) {
				$done = 0;
				( $this->transaction )(
					function () use ( $portion, $entries, &$done ): void {
						$done = $this->replace( array_keys( $portion ), array_intersect_key( $entries, $portion ) );
					}
				);

				// Not in the transaction. Newer versions of MariaDB end one that comes upon a row which another request has changed since
				// it began, and somebody may have saved one of these posts again. If this process ends before it gets here, the posts are
				// read once more, and the index has them already.
				foreach ( array_chunk( array_slice( $portion, 0, $done, true ), 200, true ) as $chunk ) {
					$this->db->run(
						'DELETE FROM %i WHERE ' . implode( ' OR ', array_fill( 0, count( $chunk ), '(post_id = %d AND revision = %d)' ) ),
						array( $this->tables->changes, ...array_merge( ...array_map( null, array_keys( $chunk ), $chunk ) ) )
					);
				}

				$portion = array_slice( $portion, $done, null, true );
			}
		}
	}

	/**
	 * What the index has of some posts may be too much for the memory, for example when many long ones are deleted at once.
	 *
	 * @param array<int, int> $changes
	 *
	 * @return list<non-empty-array<int, int>>
	 */
	private function portions( array $changes ): array {
		if ( count( $changes ) < 2 ) {
			return $changes ? array( $changes ) : array();
		}

		$sizes    = array_column(
			$this->db->rows( 'SELECT post_id, LENGTH( entry ) AS size FROM %i WHERE post_id IN (' . Database::marks( $changes, '%d' ) . ')', array( $this->tables->posts, ...array_keys( $changes ) ) ),
			'size',
			'post_id'
		);
		$portions = array( array() );
		$size     = 0;

		foreach ( $changes as $post_id => $revision ) {
			$bytes = (int) ( $sizes[ $post_id ] ?? 0 );

			if ( $size > 0 && $size + $bytes > self::MOST_BYTES ) {
				$portions[] = array();
				$size       = 0;
			}

			$portions[ array_key_last( $portions ) ][ $post_id ] = $revision;

			$size += $bytes;
		}

		return $portions;
	}

	public function posts(): int {
		return (int) $this->db->value( 'SELECT SUM( posts ) FROM %i', array( $this->tables->kinds ) );
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 * @param array<int, Entry>   $entries  By post.
	 *
	 * @return positive-int How many of the posts are done, beginning with the first one.
	 */
	private function replace( array $post_ids, array $entries ): int {
		$catalog       = new Catalog( $this->db, $this->tables );
		$words         = new WordLists( $this->db, $this->tables->words );
		$common        = null;
		$stored        = $this->stored( $post_ids );
		$gone          = array();
		$rows          = array();
		$postings      = array();
		$counts        = array();
		$modified_only = array();
		$done          = 0;
		$size          = 0;

		foreach ( $post_ids as $post_id ) {
			$before = $stored[ $post_id ] ?? null;
			$after  = $entries[ $post_id ] ?? null;

			if ( $before && $after && $before['fingerprint'] === $after->fingerprint ) {
				if ( $before['modified'] !== $after->modified ) {
					$modified_only[ $post_id ] = $after->modified;
				}

				++$done;
				continue;
			}

			if ( ! $before && ! $after ) {
				++$done;
				continue;
			}

			$common ??= $words->common() ?? CommonWords::of( array() );

			[ $lengths, $old ] = $before ? PackedEntry::unpack( $before['entry'], (int) $before['kind_id'], $common ) : array( array(), array() );

			$entry = $after ? PackedEntry::of( $after, $catalog ) : null;
			$lost  = array_diff_key( $old, $entry->codes ?? array() );
			$new   = array_diff_key( $entry->postings ?? array(), $old );

			if ( $size > 0 && $size + count( $lost ) + count( $new ) > self::MOST_TERMS ) {
				break;
			}

			++$done;

			if ( $before ) {
				$catalog->count( (int) $before['kind_id'], $lengths, -1 );
			}

			if ( $entry ) {
				$rows[] = $entry->row( $common );
				$catalog->count( $entry->kind, $entry->lengths, 1 );
			} else {
				$gone[] = $post_id;
			}

			foreach ( $lost as $term => $codes ) {
				$postings[ $term ][ $post_id ] = '';
				$counts[ $term ]               = ( $counts[ $term ] ?? 0 ) - 1;
			}

			foreach ( $new as $term => $of_post ) {
				$postings[ $term ][ $post_id ] = $of_post;
				$counts[ $term ]               = ( $counts[ $term ] ?? 0 ) + 1;
			}

			$size += count( $lost ) + count( $new );

			// Most words of a post stay as they are. Nothing is read or written for them.
			foreach ( array_diff_key( $old, $lost ) as $term => $codes ) {
				if ( $entry->codes[ $term ] !== $codes ) {
					$postings[ $term ][ $post_id ] = $entry->postings[ $term ];
					++$size;
				}
			}
		}

		$this->update_modified_dates( $modified_only );

		if ( ! $postings && ! $rows && ! $gone ) {
			return $done;
		}

		unset( $stored, $before, $old, $entry, $lost, $new );

		if ( count( $postings ) > self::WRITTEN ) {
			// Those that are next to each other in the alphabet are stored together.
			ksort( $postings, SORT_STRING );
		}

		foreach ( array_chunk( $postings, self::WRITTEN, true ) as $some ) {
			$this->write( $some, $counts, $catalog, $words );
		}

		PackedEntry::save( $rows, $this->db, $this->tables->posts );

		if ( $gone ) {
			$this->db->run( 'DELETE FROM %i WHERE post_id IN (' . Database::marks( $gone, '%d' ) . ')', array( $this->tables->posts, ...$gone ) );
		}

		$catalog->save();

		return $done;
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
	 * @param non-empty-array<int|string, array<int, string>> $postings By term and post: those that the post should have now, or an
	 *     empty string.
	 * @param array<int|string, int>                          $counts   By term: in how many more posts it is.
	 */
	private function write( array $postings, array $counts, Catalog $catalog, WordLists $words ): void {
		$pages      = new TermPages( $this->db, $this->tables->terms );
		$blocks     = new Blocks( $this->db, $this->tables->postings );
		$new        = array();
		$gone       = array();
		$in_blocks  = array();
		$new_blocks = array();

		$pages->change(
			array_map( strval( ... ), array_keys( $postings ) ),
			function ( string $term, StoredTerm $before ) use ( $postings, $counts, $catalog, &$new, &$gone, &$in_blocks, &$new_blocks ): StoredTerm {
				$posts = $before->posts + ( $counts[ $term ] ?? 0 );

				if ( $before->id ) {
					$in_blocks[ $before->id ] = $postings[ $term ];
				}

				if ( $posts <= 0 ) {
					if ( $before->posts > 0 ) {
						$gone[] = $term;
					}

					return new StoredTerm( forms: $before->forms );
				}

				if ( $before->posts === 0 ) {
					$new[] = $term;
				}

				if ( $before->id ) {
					return $posts === $before->posts ? $before : new StoredTerm( $posts, $before->id, '', $before->forms );
				}

				$after = Blocks::merge( $before->postings, $postings[ $term ] );

				if ( strlen( $after ) > TermPage::FEW * PackedEntry::BYTES ) {
					$id                = $catalog->new_term();
					$new_blocks[ $id ] = $after;
					$after             = '';
				}

				return new StoredTerm( $posts, $id ?? 0, $after, $before->forms );
			}
		);

		if ( $in_blocks ) {
			$blocks->change( $in_blocks );
		}

		if ( $new_blocks ) {
			$blocks->add( $new_blocks );
		}

		if ( $new || $gone ) {
			$this->change_forms( $pages, $new, $gone );
			$words->change( $new, $gone );
		}
	}

	/**
	 * @param list<string> $added   Terms that had no posts before.
	 * @param list<string> $removed Terms that have none any more.
	 */
	private function change_forms( TermPages $pages, array $added, array $removed ): void {
		$forms = array();

		foreach ( array( array( $added, true ), array( $removed, false ) ) as [ $terms, $is_there ] ) {
			foreach ( $terms as $term ) {
				$stem = $this->stemmer->stem( $term );

				$forms[ $stem ][ StoredTerm::form( $term, $stem ) ] = $is_there;
			}
		}

		$pages->change(
			array_map( strval( ... ), array_keys( $forms ) ),
			function ( string $stem, StoredTerm $before ) use ( $forms ): StoredTerm {
				$after = array_diff( $before->forms, array_map( strval( ... ), array_keys( $forms[ $stem ] ) ) );

				return $before->with_forms( array( ...$after, ...array_map( strval( ... ), array_keys( array_filter( $forms[ $stem ] ) ) ) ) );
			}
		);
	}
}
