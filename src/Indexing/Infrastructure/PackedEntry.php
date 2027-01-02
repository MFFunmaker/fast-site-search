<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Domain\DamagedIndex;
use IkesFastSiteSearch\Indexing\Domain\Entry;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use RuntimeException;

/**
 * An entry as it is stored: its postings in eight bytes each, and what is needed to take them out again.
 *
 * The second part is only read when the post changes. It has, one after the other:
 *
 *     the fields that the post has, with their lengths
 *     the numbers of its common words, each as the step from the one before (see CommonWords)
 *     the ways in which a word is in this post, such as "once in the title and three times in the content"
 *     for each word the number of its way, first for the common ones
 *     the other words, spelled out
 */
final readonly class PackedEntry {

	/** The bytes of a posting: four for the post and four for the rest. See Posting. */
	public const int BYTES = 8;

	private const int HIGHEST_ID = 0xFFFFFFFF;

	/** A number below this takes one byte. */
	private const int LARGE = 255;

	/**
	 * @param array<int, int>           $lengths  By field number.
	 * @param array<int|string, string> $postings By term, eight bytes for each field that has it.
	 * @param array<int|string, string> $codes    By term, the same without the post.
	 * @param int                       $hidden   From whom, see Tables.
	 */
	private function __construct(
		public int $post_id,
		public int $kind,
		public string $modified,
		public string $fingerprint,
		public array $lengths,
		public array $postings,
		public array $codes,
		public int $hidden,
	) {}

	public static function of( Entry $entry, Catalog $catalog ): self {
		if ( $entry->post_id > self::HIGHEST_ID ) {
			throw new RuntimeException( 'Post IDs above 4,294,967,295 can not be indexed.' );
		}

		$kind     = $catalog->kind( $entry->type, $entry->status );
		$lengths  = array();
		$postings = array();
		$codes    = array();

		foreach ( $entry->fields as $name => $field ) {
			$number             = $catalog->field( (string) $name );
			$lengths[ $number ] = $field->length;
			$packed             = array();
			$packed_codes       = array();

			foreach ( $field->counts as $term => $count ) {
				if ( ! isset( $packed[ $count ] ) ) {
					$code                   = Posting::code( $kind, $number, $count, $field->length );
					$packed[ $count ]       = pack( 'VV', $entry->post_id, $code );
					$packed_codes[ $count ] = pack( 'V', $code );
				}

				$postings[ $term ] = ( $postings[ $term ] ?? '' ) . $packed[ $count ];
				$codes[ $term ]    = ( $codes[ $term ] ?? '' ) . $packed_codes[ $count ];
			}
		}

		return new self( $entry->post_id, $kind, $entry->modified, $entry->fingerprint, $lengths, $postings, $codes, ( $entry->is_members_only ? Tables::MEMBERS_ONLY : 0 ) | ( $entry->is_kept_out ? Tables::KEPT_OUT : 0 ) );
	}

	/**
	 * @return array{int, int, string, string, string, int} The row of the post: its ID, kind, date, fingerprint, what is needed to
	 *     take it out again, and from whom it is hidden.
	 */
	public function row( CommonWords $common ): array {
		return array( $this->post_id, $this->kind, $this->modified, $this->fingerprint, self::pack( $this->lengths, $this->codes, $common ), $this->hidden );
	}

	/**
	 * @param array{int, int, string, string, string, int} $row From row().
	 *
	 * @return array{int, int, string, string, string, int} The same with other common words.
	 */
	public static function row_with( CommonWords $common, array $row, CommonWords $before ): array {
		$row[4] = self::pack( ...self::unpack( $row[4], $row[1], $before ), common: $common );

		return $row;
	}

	/**
	 * @param list<array{int, int, string, string, string, int}> $rows From row().
	 */
	public static function save( array $rows, Database $db, string $table ): void {
		$db->insert(
			'INSERT INTO %i (post_id, kind_id, modified, fingerprint, entry, hidden)',
			array( $table ),
			'(%d,%d,%s,%b,%b,%d)',
			$rows,
			'ON DUPLICATE KEY UPDATE kind_id = VALUES( kind_id ), modified = VALUES( modified ), fingerprint = VALUES( fingerprint ), entry = VALUES( entry ), hidden = VALUES( hidden )'
		);
	}

	/**
	 * @param array<int, int>           $lengths
	 * @param array<int|string, string> $codes
	 *
	 * @return string Nothing at all for a post without words.
	 */
	private static function pack( array $lengths, array $codes, CommonWords $common ): string {
		if ( ! $lengths ) {
			return '';
		}

		$ways          = array();
		$of_common     = array();
		$others        = array();
		$ways_of_other = array();

		foreach ( $codes as $term => $of_term ) {
			$way    = $ways[ $of_term ] ??= count( $ways );
			$number = $common->number( $term );

			if ( $number === null ) {
				$others[]        = $term;
				$ways_of_other[] = $way;
			} else {
				$of_common[ $number ] = $way;
			}
		}

		ksort( $of_common, SORT_NUMERIC );
		$content = self::number( count( $lengths ) );

		foreach ( $lengths as $field => $length ) {
			$content .= self::number( $field ) . self::number( $length );
		}

		$content .= self::number( count( $of_common ) ) . self::number( count( $others ) ) . self::number( count( $ways ) );
		$last     = 0;

		foreach ( $of_common as $number => $way ) {
			$content .= self::number( $number - $last );
			$last     = $number;
		}

		foreach ( $ways as $way => $number ) {
			$parts    = unpack( 'V*', (string) $way );
			$content .= self::number( count( $parts ) );

			foreach ( $parts as $code ) {
				$posting  = Posting::from( $code );
				$content .= self::number( $posting->field ) . self::number( $posting->frequency );
			}
		}

		return Deflated::pack( $content . pack( count( $ways ) > 256 ? 'V*' : 'C*', ...$of_common, ...$ways_of_other ) . implode( ' ', $others ) );
	}

	/**
	 * @param string $packed What row() has made of the post.
	 * @param int    $kind   The kind that it had then.
	 *
	 * @return array{array<int, int>, array<int|string, string>} The lengths of its fields and the codes of its terms, as above.
	 */
	public static function unpack( string $packed, int $kind, CommonWords $common ): array {
		if ( $packed === '' ) {
			return array( array(), array() );
		}

		if ( $kind < 0 || $kind > Posting::MOST_KINDS ) {
			throw new DamagedIndex( 'What the index has of the post is damaged.' );
		}

		$content = Deflated::unpack( $packed, 8_000_000 );
		$end     = strlen( $content );
		$at      = 0;
		$next    = static function () use ( $content, $end, &$at ): int {
			if ( $at >= $end ) {
				throw new DamagedIndex( 'What the index has of the post is damaged.' );
			}

			$number = ord( $content[ $at++ ] );

			if ( $number === self::LARGE ) {
				if ( $at + 4 > $end ) {
					throw new DamagedIndex( 'What the index has of the post is damaged.' );
				}

				$number = unpack( 'V', $content, $at )[1];
				$at    += 4;
			}

			return $number;
		};

		$lengths = array();
		$terms   = array();
		$ways    = array();
		$fields  = $next();

		if ( $fields > $end ) {
			throw new DamagedIndex( 'What the index has of the post is damaged.' );
		}

		for ( ; $fields > 0; $fields-- ) {
			$field = $next();

			if ( $field > Posting::MOST_FIELDS ) {
				throw new DamagedIndex( 'What the index has of the post is damaged.' );
			}

			$lengths[ $field ] = $next();
		}

		$common_ones = $next();
		$others      = $next();
		$ways_there  = $next();

		if ( $common_ones > $end || $others > $end || $ways_there > $end ) {
			throw new DamagedIndex( 'What the index has of the post is damaged.' );
		}

		$number = 0;

		for ( $i = 0; $i < $common_ones; $i++ ) {
			$number += $next();
			$terms[] = $common->word( $number );
		}

		for ( $i = 0; $i < $ways_there; $i++ ) {
			$way   = '';
			$parts = $next();

			if ( $parts < 1 || $parts > $end ) {
				throw new DamagedIndex( 'What the index has of the post is damaged.' );
			}

			for ( ; $parts > 0; $parts-- ) {
				$field = $next();

				if ( ! isset( $lengths[ $field ] ) ) {
					throw new DamagedIndex( 'What the index has of the post is damaged.' );
				}

				$way .= pack( 'V', Posting::code( $kind, $field, $next(), $lengths[ $field ] ) );
			}

			$ways[] = $way;
		}

		$all      = $common_ones + $others;
		$of_bytes = ( $ways_there > 256 ? 4 : 1 ) * $all;

		if ( $at + $of_bytes > $end ) {
			throw new DamagedIndex( 'What the index has of the post is damaged.' );
		}

		$of_term = $all ? unpack( ( $ways_there > 256 ? 'V' : 'C' ) . $all, $content, $at ) : array();
		$at     += $of_bytes;

		if ( $others ) {
			if ( $at >= $end ) {
				throw new DamagedIndex( 'What the index has of the post is damaged.' );
			}

			array_push( $terms, ...explode( ' ', substr( $content, $at ) ) );
		} elseif ( $at !== $end ) {
			throw new DamagedIndex( 'What the index has of the post is damaged.' );
		}

		if ( count( $terms ) !== $all ) {
			throw new DamagedIndex( 'What the index has of the post is damaged.' );
		}

		$codes = array();

		foreach ( $terms as $i => $term ) {
			$way_index = $of_term[ $i + 1 ] ?? null;

			if ( $way_index === null || ! isset( $ways[ $way_index ] ) ) {
				throw new DamagedIndex( 'What the index has of the post is damaged.' );
			}

			$codes[ $term ] = $ways[ $way_index ];
		}

		return array( $lengths, $codes );
	}

	private static function number( int $number ): string {
		return $number < self::LARGE ? chr( $number ) : pack( 'CV', self::LARGE, $number );
	}
}
