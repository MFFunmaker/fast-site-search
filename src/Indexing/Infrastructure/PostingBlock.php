<?php

namespace FastSiteSearch\Indexing\Infrastructure;

use FastSiteSearch\Indexing\Application\Contracts\BlockSummary;
use FastSiteSearch\Indexing\Domain\Posting;
use RuntimeException;

/**
 * Binary Layout 5 codec for one posting block, storing the uncompressed summary header separately from the SoA body so
 * database-level Block-Max WAND can inspect headers without reading or transferring compressed posting BLOBs:
 *
 * Uncompressed summary header (12 + 7 * F bytes, stored in postings.summary VARBINARY(1800)):
 *   uint8  flags       (bit 0: 1 = body is gzdeflate-compressed, 0 = raw SoA body)
 *   uint16 count       (number of postings N in this block)
 *   uint32 first_post  (lowest post ID in this block)
 *   uint32 last_post   (highest post ID in this block)
 *   uint8  field_count (distinct fields F in this block, up to 254; 255 means header stats omitted for oversized sets)
 *   F x (uint16 field_id, uint8 max_frequency, float32 max_density)
 *
 * Body (SoA, optionally gzdeflate level 1, stored in postings.postings BLOB):
 *   N x uint32 delta-encoded post IDs (d[0] = 0, d[k] = id[k] - id[k-1])
 *   N x uint32 posting codes
 */
final readonly class PostingBlock {

	private const int HEADER_BASE       = 12;
	private const int FIELD_ENTRY_BYTES = 7;
	private const int FLAG_COMPRESSED   = 1;
	private const int COMPRESS_MIN      = 24;
	private const int MAX_HEADER_FIELDS = 254;

	/**
	 * Encodes sorted raw 8-byte (post_id, code) pairs into separate [summary, body] blobs.
	 *
	 * @return array{string, string} [uncompressed summary header, optional gzdeflate SoA body]
	 */
	public static function encode_parts( string $raw_pairs ): array {
		$byte_length = strlen( $raw_pairs );

		if ( $byte_length === 0 || $byte_length % PackedEntry::BYTES !== 0 ) {
			throw new RuntimeException( 'Posting block input is empty or misaligned.' );
		}

		$count = $byte_length >> 3;

		if ( $count > 65535 ) {
			throw new RuntimeException( 'Posting block exceeds 65,535 entries.' );
		}

		$ints       = unpack( 'V*', $raw_pairs );
		$first_post = $ints[1];
		$last_post  = $ints[ ( $count << 1 ) - 1 ];
		$deltas     = array();
		$codes      = array();
		$field_max  = array();
		$prev_id    = $first_post;

		for ( $i = 1, $end = $count << 1; $i <= $end; $i += 2 ) {
			$post_id  = $ints[ $i ];
			$code     = $ints[ $i + 1 ];
			$deltas[] = $post_id - $prev_id;
			$codes[]  = $code;
			$prev_id  = $post_id;

			$posting = Posting::from( $code );
			$field   = $posting->field;
			$freq    = $posting->frequency;
			$density = $posting->length > 0.0 ? $freq / $posting->length : INF;

			if ( ! isset( $field_max[ $field ] ) ) {
				$field_max[ $field ] = array( $freq, $density );
			} else {
				if ( $freq > $field_max[ $field ][0] ) {
					$field_max[ $field ][0] = $freq;
				}

				if ( $density > $field_max[ $field ][1] ) {
					$field_max[ $field ][1] = $density;
				}
			}
		}

		$body  = pack( 'V*', ...$deltas ) . pack( 'V*', ...$codes );
		$flags = 0;

		if ( $count >= self::COMPRESS_MIN && function_exists( 'gzdeflate' ) ) {
			$compressed = gzdeflate( $body, 1 );

			if ( $compressed !== false && strlen( $compressed ) + 16 < strlen( $body ) ) {
				$body  = $compressed;
				$flags = self::FLAG_COMPRESSED;
			}
		}

		if ( count( $field_max ) > self::MAX_HEADER_FIELDS ) {
			$header = pack( 'CvVVC', $flags, $count, $first_post, $last_post, 255 );
		} else {
			ksort( $field_max, SORT_NUMERIC );
			$header = pack( 'CvVVC', $flags, $count, $first_post, $last_post, count( $field_max ) );

			foreach ( $field_max as $field_id => [ $max_freq, $max_density ] ) {
				$header .= pack( 'vCg', $field_id, $max_freq, $max_density );
			}
		}

		return array( $header, $body );
	}

	/**
	 * Encodes sorted raw 8-byte (post_id, code) pairs into a combined header+body blob.
	 */
	public static function encode( string $raw_pairs ): string {
		[ $header, $body ] = self::encode_parts( $raw_pairs );

		return $header . $body;
	}

	/**
	 * Reads only the uncompressed block header without inflating the body.
	 */
	public static function summary( string $header ): BlockSummary {
		if ( strlen( $header ) < self::HEADER_BASE ) {
			throw new RuntimeException( 'Posting block header is damaged.' );
		}

		$meta        = unpack( 'Cflags/vcount/Vfirst/Vlast/Cfields', $header );
		$field_count = $meta['fields'];
		$field_max   = array();

		if ( $field_count <= self::MAX_HEADER_FIELDS ) {
			$need = self::HEADER_BASE + $field_count * self::FIELD_ENTRY_BYTES;

			if ( strlen( $header ) < $need ) {
				throw new RuntimeException( 'Posting block header is truncated.' );
			}

			for ( $i = 0, $at = self::HEADER_BASE; $i < $field_count; $i++, $at += self::FIELD_ENTRY_BYTES ) {
				$entry                        = unpack( 'vfield/Cfreq/gdensity', $header, $at );
				$field_max[ $entry['field'] ] = array( $entry['freq'], $entry['density'] );
			}
		}

		return new BlockSummary( $meta['first'], $meta['last'], $field_max );
	}

	/**
	 * Reads just [first_post, last_post] from the uncompressed header in O(1).
	 *
	 * @return array{int, int}
	 */
	public static function bounds( string $header ): array {
		if ( strlen( $header ) < self::HEADER_BASE ) {
			throw new RuntimeException( 'Posting block header is damaged.' );
		}

		$meta = unpack( 'Vfirst/Vlast', $header, 3 );

		return array( $meta['first'], $meta['last'] );
	}

	/**
	 * Decodes a Layout 5 block into a zero-copy SoA tuple [first_post, count, unpacked_ints] where slots 1..count are
	 * delta-encoded post IDs and slots (count+1)..(2*count) are posting codes.
	 *
	 * @param string      $header Uncompressed summary header (or combined header+body blob when $body is null).
	 * @param string|null $body   Separate SoA body blob, or null when combined in $header.
	 *
	 * @return array{int, int, array<int, int>} [first_post, count, SoA uint32 array 1..(2*count)]
	 */
	public static function decode_soa_tuple( string $header, ?string $body = null ): array {
		[ $count, $first_post, $ints ] = self::decode_soa( $header, $body );

		return array( $first_post, $count, $ints );
	}

	/**
	 * Decodes a block into an IndexReader occurrence list ([1 => post_id, 2 => code, ...]).
	 *
	 * @return array<int, int>
	 */
	public static function decode_occurrences( string $header, ?string $body = null ): array {
		[ $count, $first_post, $ints ] = self::decode_soa( $header, $body );

		$out     = array();
		$idx     = 0;
		$post_id = $first_post;

		for ( $i = 1; $i <= $count; $i++ ) {
			$post_id      += $ints[ $i ];
			$out[ ++$idx ] = $post_id;
			$out[ ++$idx ] = $ints[ $i + $count ];
		}

		return $out;
	}

	/**
	 * Decodes a block back into interleaved 8-byte (post_id, code) pairs for incremental block merging.
	 */
	public static function decode_raw_pairs( string $header, ?string $body = null ): string {
		if ( $header === '' ) {
			return '';
		}

		return pack( 'V*', ...array_values( self::decode_occurrences( $header, $body ) ) );
	}

	/**
	 * Matches sorted target post IDs against one block, checking uncompressed header bounds before decompressing.
	 *
	 * @param list<int>       $targets Sorted ascending.
	 * @param array<int, int> $matched Output list indexed from 1.
	 */
	public static function search( string $header, ?string $body, array $targets, int &$t, int $t_count, array &$matched, int &$index ): void {
		[ $first_post, $last_post ] = self::bounds( $header );

		while ( $t < $t_count && $targets[ $t ] < $first_post ) {
			++$t;
		}

		if ( $t >= $t_count || $targets[ $t ] > $last_post ) {
			return;
		}

		[ $count, , $ints ] = self::decode_soa( $header, $body );
		$post_id            = $first_post;

		for ( $i = 1; $i <= $count && $t < $t_count; $i++ ) {
			$post_id += $ints[ $i ];

			while ( $t < $t_count && $targets[ $t ] < $post_id ) {
				++$t;
			}

			if ( $t < $t_count && $targets[ $t ] === $post_id ) {
				$matched[ ++$index ] = $post_id;
				$matched[ ++$index ] = $ints[ $i + $count ];
			}
		}

		// Advance past any target equal to the last post ID in this block.
		while ( $t < $t_count && $targets[ $t ] <= $last_post ) {
			++$t;
		}
	}

	/**
	 * @return array{int, int, array<int, int>} [count, first_post, unpacked SoA uint32 array 1..(2*count)]
	 */
	private static function decode_soa( string $header, ?string $body ): array {
		if ( strlen( $header ) < self::HEADER_BASE ) {
			throw new RuntimeException( 'Posting block header is damaged.' );
		}

		if ( $body === null ) {
			$meta        = unpack( 'Cflags/vcount/Vfirst/Vlast/Cfields', $header );
			$field_count = $meta['fields'] <= self::MAX_HEADER_FIELDS ? $meta['fields'] : 0;
			$offset      = self::HEADER_BASE + $field_count * self::FIELD_ENTRY_BYTES;
			$body        = substr( $header, $offset );
		} else {
			// Layout 5 split columns: only flags, count, and first_post (7 bytes) are needed to decode the body.
			$meta = unpack( 'Cflags/vcount/Vfirst', $header );
		}

		if ( ( $meta['flags'] & self::FLAG_COMPRESSED ) !== 0 ) {
			if ( ! function_exists( 'gzinflate' ) ) {
				throw new RuntimeException( 'This server needs the PHP extension "zlib" to read compressed index blocks.' );
			}

			$body = @gzinflate( $body ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Checked below and turned into an exception.

			if ( $body === false ) {
				throw new RuntimeException( 'Posting block body is damaged.' );
			}
		}

		$count = $meta['count'];

		if ( strlen( $body ) !== $count * PackedEntry::BYTES ) {
			throw new RuntimeException( 'Posting block body has an unexpected length.' );
		}

		return array( $count, $meta['first'], unpack( 'V*', $body ) );
	}
}
