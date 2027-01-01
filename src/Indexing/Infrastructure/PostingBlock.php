<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use RuntimeException;

/**
 * Some postings of one term, as they are stored: nearly as small as if they were compressed, and read four times as fast.
 *
 * A step is how much higher a post's ID is than the one before. In common words the steps are small, so each takes only as
 * many bytes as the largest one needs. Many postings also have the same code. Where that is shorter, a block has each code
 * once, and every posting has the number of its code. A block has, one after the other:
 *
 *     1 byte                   how long a step is, and 16 more if the codes are numbered
 *     4 bytes                  the first post
 *     1 byte                   how many codes there are, if they are numbered
 *     4 bytes for each code
 *     1, 2 or 4 for each step  the first one is 0
 *     1 byte for each number   if there are any, and they start with 1
 *     4 bytes                  a checksum of all these
 *
 * Without the checksum nobody would notice that a row was cut off or changed. Its posts would be missing in every search, and
 * lost for good as soon as somebody saves another post that is in the same row.
 */
final readonly class PostingBlock {

	private const int NUMBERED = 16;
	private const int CHECKSUM = 4;

	private const array FORMATS = array(
		1 => 'C',
		2 => 'v',
		4 => 'V',
	);

	/**
	 * @param string $postings In eight bytes each, in the order of the posts. See PackedEntry.
	 */
	public static function pack( string $postings ): string {
		$block = self::packed( $postings );

		return $block . pack( 'V', crc32( $block ) );
	}

	/**
	 * @return string All but the checksum.
	 */
	private static function packed( string $postings ): string {
		// Every other term is in one field of one post.
		if ( strlen( $postings ) === PackedEntry::BYTES ) {
			return "\x01$postings\x00";
		}

		$parts   = unpack( 'V*', $postings );
		$post_id = $parts[1];
		$steps   = array();
		$codes   = array();
		$known   = array();
		$numbers = array();

		for ( $i = 1, $end = count( $parts ); $i < $end; $i += 2 ) {
			$code      = $parts[ $i + 1 ];
			$steps[]   = $parts[ $i ] - $post_id;
			$codes[]   = $code;
			$numbers[] = $known[ $code ] ??= count( $known ) + 1;
			$post_id   = $parts[ $i ];
		}

		$highest = max( $steps );
		$of_step = match ( true ) {
			$highest < 256    => 1,
			$highest < 65_536 => 2,
			default           => 4,
		};
		$steps = pack( self::FORMATS[ $of_step ] . '*', ...$steps );

		if ( count( $known ) > 255 || 1 + 4 * count( $known ) + count( $codes ) >= 4 * count( $codes ) ) {
			return pack( 'CVV*', $of_step, $parts[1], ...$codes ) . $steps;
		}

		return pack( 'CVCV*', self::NUMBERED + $of_step, $parts[1], count( $known ), ...array_keys( $known ) ) . $steps . pack( 'C*', ...$numbers );
	}

	/**
	 * @return array{int, non-empty-array<int, int>, array<int, int>|null, non-empty-array<int, int>} The first post, the
	 *     steps, the palette numbers (or null when unnumbered so each step index matches its code index), and the codes.
	 */
	public static function unpack( string $block ): array {
		$length = strlen( $block ) - self::CHECKSUM;

		if ( $length < 5 || crc32( substr( $block, 0, $length ) ) !== unpack( 'V', $block, $length )[1] ) {
			throw new RuntimeException( 'A part of the index is damaged.' );
		}

		$form        = ord( $block[0] );
		$is_numbered = $form >= self::NUMBERED;
		$of_step     = $is_numbered ? $form - self::NUMBERED : $form;

		if ( ! isset( self::FORMATS[ $of_step ] ) ) {
			throw new RuntimeException( 'A part of the index is damaged.' );
		}

		if ( $is_numbered ) {
			if ( $length < 6 ) {
				throw new RuntimeException( 'A part of the index is damaged.' );
			}

			$known = ord( $block[5] );

			if ( $known < 1 ) {
				throw new RuntimeException( 'A part of the index is damaged.' );
			}

			$at      = 6 + 4 * $known;
			$stride  = $of_step + 1;
			$payload = $length - $at;

			if ( $payload <= 0 || $payload % $stride !== 0 ) {
				throw new RuntimeException( 'A part of the index is damaged.' );
			}

			$count   = intdiv( $payload, $stride );
			$post_id = unpack( 'V', $block, 1 )[1];
			$steps   = unpack( self::FORMATS[ $of_step ] . $count, $block, $at );
			$numbers = unpack( "C$count", $block, $at + $count * $of_step );
			$codes   = unpack( "V$known", $block, 6 );

			if ( ! $steps || ! $numbers || ! $codes || min( $numbers ) < 1 || max( $numbers ) > $known ) {
				throw new RuntimeException( 'A part of the index is damaged.' );
			}

			return array( $post_id, $steps, $numbers, $codes );
		}

		$at      = 5;
		$stride  = $of_step + 4;
		$payload = $length - $at;

		if ( $payload <= 0 || $payload % $stride !== 0 ) {
			throw new RuntimeException( 'A part of the index is damaged.' );
		}

		$count   = intdiv( $payload, $stride );
		$post_id = unpack( 'V', $block, 1 )[1];
		$steps   = unpack( self::FORMATS[ $of_step ] . $count, $block, $at + 4 * $count );
		$codes   = unpack( "V$count", $block, $at );

		if ( ! $steps || ! $codes ) {
			throw new RuntimeException( 'A part of the index is damaged.' );
		}

		return array( $post_id, $steps, null, $codes );
	}

	/**
	 * @return string The postings, as pack() takes them.
	 */
	public static function postings( string $block ): string {
		[ $post_id, $steps, $numbers, $codes ] = self::unpack( $block );
		$parts                                 = array();

		if ( $numbers === null ) {
			foreach ( $steps as $i => $step ) {
				$post_id += $step;
				$parts[]  = $post_id;
				$parts[]  = $codes[ $i ];
			}
		} else {
			foreach ( $steps as $i => $step ) {
				$post_id += $step;
				$parts[]  = $post_id;
				$parts[]  = $codes[ $numbers[ $i ] ];
			}
		}

		return pack( 'V*', ...$parts );
	}
}
