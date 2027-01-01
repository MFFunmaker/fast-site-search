<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use RuntimeException;

/**
 * Some postings of one term, as they are stored: small, and still read without a loop over them.
 *
 * A step is how much higher a post's ID is than the one before. In common words nearly all steps fit in one byte, so they get
 * only that, and what the few large ones have above it stands apart. Many postings have the same code, and codes mostly differ
 * only in the length of the field. So a block has each code once, those with the same kind, field and frequency together, and
 * every posting has the number of its code. A block has, one after the other:
 *
 *     1 byte                       its form, see below
 *     3 bytes                      the first post, without its lowest byte, which is the first step
 *     1 byte                       how many large steps there are, if there are any
 *     2 and 2 bytes for each       their places, and then what is above the bytes that each step has
 *     1 byte                       how many groups of codes there are
 *     4 bytes for each group       how many codes it has (less one), and the frequency, field and kind
 *     1 byte for each code         the length of the field
 *     1, 2 or 4 bytes for each     the steps
 *     1 or 2 bytes for each        the numbers of their codes, which start with 1
 *     4 bytes                      a checksum of all these
 *
 * Where that is shorter, there are no groups but the code of each posting, in four bytes. One posting alone has its post and its
 * code. That is every other term.
 *
 * Without the checksum nobody would notice that a row was cut off or changed. Its posts would be missing in every search, and
 * lost for good as soon as somebody saves another post that is in the same row.
 */
final readonly class PostingBlock {

	private const int ONE = 0;

	/** The first two bits of the form say how many bytes a step has. */
	private const int STEPS = 3;

	/** These are added to the form. */
	private const int HAS_LARGE = 4;
	private const int GROUPED   = 8;
	private const int MANY      = 16;

	private const int CHECKSUM = 4;

	/** Bytes of a step, and how unpack() calls them. */
	private const array SIZES = array(
		1 => array( 1, 'C' ),
		2 => array( 2, 'v' ),
		3 => array( 4, 'V' ),
	);

	/**
	 * @param string $postings In eight bytes each, in the order of the posts. See PackedEntry.
	 */
	public static function pack( string $postings ): string {
		$block = strlen( $postings ) === PackedEntry::BYTES ? chr( self::ONE ) . $postings : self::packed( unpack( 'V*', $postings ) );

		return $block . pack( 'V', crc32( $block ) );
	}

	/**
	 * @param non-empty-array<int, int> $parts From 1 on: a post, its code, the next post and so on.
	 *
	 * @return string All but the checksum.
	 */
	private static function packed( array $parts ): string {
		$base  = $parts[1] & 0xFFFFFF00;
		$last  = $base;
		$steps = array();
		$codes = array();

		for ( $i = 1, $end = count( $parts ); $i < $end; $i += 2 ) {
			$steps[] = $parts[ $i ] - $last;
			$codes[] = $parts[ $i + 1 ];
			$last    = $parts[ $i ];
		}

		[ $form, $large, $steps ] = self::packed_steps( $steps );
		$grouped                  = self::grouped( $codes );

		if ( strlen( $grouped[1] . $grouped[2] ) < 4 * count( $codes ) ) {
			$form |= self::GROUPED | $grouped[0];
			$block = $large . $grouped[1] . $steps . $grouped[2];
		} else {
			$block = $large . $steps . pack( 'V*', ...$codes );
		}

		return pack( 'V', $base | $form ) . $block;
	}

	/**
	 * @param non-empty-list<int> $steps
	 *
	 * @return array{int, string, string} What it adds to the form, the large ones, and the lowest bytes of all.
	 */
	private static function packed_steps( array $steps ): array {
		$count = count( $steps );
		$bytes = 4 * $count;
		$form  = 3;
		$large = array();

		foreach ( array( 1, 2 ) as $size ) {
			$above = array_filter( $steps, static fn ( int $step ) => $step >> ( 8 * $size ) > 0 );

			if ( $size * $count + 4 * count( $above ) < $bytes && count( $above ) < 256 && ( ! $above || max( $above ) >> ( 8 * $size ) < 65_536 ) ) {
				$bytes = $size * $count + 4 * count( $above );
				$form  = $size;
				$large = $above;
			}
		}

		if ( ! $large ) {
			return array( $form, '', pack( self::SIZES[ $form ][1] . '*', ...$steps ) );
		}

		$bits   = 8 * $form;
		$places = pack( 'v*', ...array_map( static fn ( int $i ) => $i + 1, array_keys( $large ) ) );
		$rest   = pack( 'v*', ...array_map( static fn ( int $step ) => $step >> $bits, $large ) );
		$lowest = pack( self::SIZES[ $form ][1] . '*', ...array_map( static fn ( int $step ) => $step & ( ( 1 << $bits ) - 1 ), $steps ) );

		return array( $form | self::HAS_LARGE, chr( count( $large ) ) . $places . $rest, $lowest );
	}

	/**
	 * @param non-empty-list<int> $codes
	 *
	 * @return array{int, string, string} What it adds to the form, the groups, and the number of each code.
	 */
	private static function grouped( array $codes ): array {
		$known = array_fill_keys( $codes, 0 );
		ksort( $known, SORT_NUMERIC );
		$number  = 0;
		$lengths = array();

		foreach ( $known as $code => $ignored ) {
			$known[ $code ]          = ++$number;
			$lengths[ $code >> 8 ][] = $code & 255;
		}

		if ( count( $lengths ) > 255 ) {
			return array( 0, '', str_repeat( ' ', 4 * count( $codes ) ) );
		}

		$groups = chr( count( $lengths ) );

		foreach ( $lengths as $of_group => $some ) {
			$groups .= substr( pack( 'V', $of_group << 8 | ( count( $some ) - 1 ) ), 0, 4 );
		}

		$groups .= pack( 'C*', ...array_merge( ...$lengths ) );
		$numbers = array_map( static fn ( int $code ) => $known[ $code ], $codes );

		return $number > 255 ? array( self::MANY, $groups, pack( 'v*', ...$numbers ) ) : array( 0, $groups, pack( 'C*', ...$numbers ) );
	}

	/**
	 * @return array{int, non-empty-array<int, int>, array<int, int>|null, non-empty-array<int, int>} A number that the first
	 *     step leads on from, the steps, the numbers of the codes (or null when each step has its own code), and the codes.
	 */
	public static function unpack( string $block ): array {
		$length = strlen( $block ) - self::CHECKSUM;

		if ( $length < 9 || crc32( substr( $block, 0, $length ) ) !== unpack( 'V', $block, $length )[1] ) {
			throw new RuntimeException( 'A part of the index is damaged.' );
		}

		$form = ord( $block[0] );

		if ( ( $form & ~31 ) !== 0 ) {
			throw new RuntimeException( 'A part of the index is damaged.' );
		}

		if ( $form === self::ONE ) {
			if ( $length !== 9 ) {
				throw new RuntimeException( 'A part of the index is damaged.' );
			}

			[ , $post_id, $code ] = unpack( 'V2', $block, 1 );

			return array( $post_id, array( 1 => 0 ), null, array( 1 => $code ) );
		}

		if ( ( $form & self::STEPS ) === 0 || ( ( $form & self::HAS_LARGE ) && ( $form & self::STEPS ) === 3 ) ) {
			throw new RuntimeException( 'A part of the index is damaged.' );
		}

		$base                 = unpack( 'V', $block )[1] & 0xFFFFFF00;
		$at                   = 4;
		$places               = array();
		[ $of_step, $format ] = self::SIZES[ $form & self::STEPS ];

		if ( $form & self::HAS_LARGE ) {
			if ( $at >= $length ) {
				throw new RuntimeException( 'A part of the index is damaged.' );
			}

			$large = ord( $block[ $at ] );

			if ( $large < 1 || $at + 1 + 4 * $large > $length ) {
				throw new RuntimeException( 'A part of the index is damaged.' );
			}

			$places = unpack( "v$large", $block, $at + 1 );
			$above  = unpack( "v$large", $block, $at + 1 + 2 * $large );
			$at    += 1 + 4 * $large;
		}

		if ( $form & self::GROUPED ) {
			if ( $at >= $length ) {
				throw new RuntimeException( 'A part of the index is damaged.' );
			}

			$groups = ord( $block[ $at++ ] );

			if ( $groups < 1 || $at + 4 * $groups > $length ) {
				throw new RuntimeException( 'A part of the index is damaged.' );
			}

			$lengths_at = $at + 4 * $groups;
			$codes      = '';

			for ( ; $groups > 0; $groups--, $at += 4 ) {
				$of_group = ord( $block[ $at ] ) + 1;

				if ( $lengths_at + $of_group > $length ) {
					throw new RuntimeException( 'A part of the index is damaged.' );
				}

				// Each length, and after it the frequency, field and kind of the group: that is the code in four bytes.
				$codes      .= chunk_split( substr( $block, $lengths_at, $of_group ), 1, substr( $block, $at + 1, 3 ) );
				$lengths_at += $of_group;
			}

			$at        = $lengths_at;
			$codes     = unpack( 'V*', $codes );
			$of_number = $form & self::MANY ? 2 : 1;
			$count     = self::many( $length - $at, $of_step + $of_number );
			$steps     = unpack( "$format$count", $block, $at );
			$numbers   = unpack( ( $of_number === 1 ? 'C' : 'v' ) . $count, $block, $at + $count * $of_step );

			if ( ! $codes || min( $numbers ) < 1 || max( $numbers ) > count( $codes ) ) {
				throw new RuntimeException( 'A part of the index is damaged.' );
			}
		} else {
			$count   = self::many( $length - $at, $of_step + 4 );
			$steps   = unpack( "$format$count", $block, $at );
			$numbers = null;
			$codes   = unpack( "V$count", $block, $at + $count * $of_step );
		}

		foreach ( $places as $i => $place ) {
			if ( $place < 1 || $place > $count ) {
				throw new RuntimeException( 'A part of the index is damaged.' );
			}

			$steps[ $place ] += $above[ $i ] << ( 8 * $of_step );
		}

		return array( $base, $steps, $numbers, $codes );
	}

	private static function many( int $bytes, int $of_each ): int {
		if ( $bytes < $of_each || $bytes % $of_each !== 0 ) {
			throw new RuntimeException( 'A part of the index is damaged.' );
		}

		return intdiv( $bytes, $of_each );
	}

	/**
	 * @param string $postings As pack() takes them.
	 *
	 * @return array{int, non-empty-array<int, int>, null, non-empty-array<int, int>} The same as unpack() gives for them.
	 */
	public static function list( string $postings ): array {
		$parts = unpack( 'V*', $postings );
		$last  = 0;
		$steps = array();
		$codes = array();

		for ( $i = 1, $end = count( $parts ); $i < $end; $i += 2 ) {
			$steps[] = $parts[ $i ] - $last;
			$codes[] = $parts[ $i + 1 ];
			$last    = $parts[ $i ];
		}

		return array( 0, $steps, null, $codes );
	}

	/**
	 * @return string The postings, as pack() takes them.
	 */
	public static function postings( string $block ): string {
		[ $post_id, $steps, $numbers, $codes ] = self::unpack( $block );
		$parts                                 = array();

		foreach ( $steps as $i => $step ) {
			$post_id += $step;
			$parts[]  = $post_id;
			$parts[]  = $codes[ $numbers === null ? $i : $numbers[ $i ] ];
		}

		return pack( 'V*', ...$parts );
	}
}
