<?php

namespace IkesFastSiteSearch\Indexing\Domain;

use InvalidArgumentException;

/**
 * That a term is in a field of a post, and how often. The index has one for each term, post and field, so it has to be
 * small: beside the post it takes 32 bits.
 *
 * Six bits tell the kind of post, ten the field, eight how often the term is there and eight how long the field is. The
 * length is rounded to steps of five percent, and a term that is there more than 255 times counts as 255. Over four
 * collections of judged searches, neither changed the ranking measurably.
 */
final readonly class Posting {

	public const int MOST_KINDS  = 63;
	public const int MOST_FIELDS = 1023;

	private const int MOST_FREQUENT = 255;

	/** Steps for each time that the length doubles. */
	private const int LENGTH_STEPS = 15;

	public function __construct(
		public int $kind,
		public int $field,
		public int $frequency,
		public float $length,
	) {}

	public static function code( int $kind, int $field, int $frequency, int $length ): int {
		if ( $kind < 0 || $kind > self::MOST_KINDS || $field < 0 || $field > self::MOST_FIELDS ) {
			throw new InvalidArgumentException( 'A posting kind or field is out of range.' );
		}

		return $kind << 26 | $field << 16 | min( self::MOST_FREQUENT, max( 0, $frequency ) ) << 8 | min( 255, (int) round( self::LENGTH_STEPS * log( max( 0, $length ) + 1, 2 ) ) );
	}

	public static function from( int $code ): self {
		return new self( ( $code >> 26 ) & self::MOST_KINDS, ( $code >> 16 ) & self::MOST_FIELDS, ( $code >> 8 ) & self::MOST_FREQUENT, self::length( $code & 255 ) );
	}

	public static function length( int $bucket ): float {
		static $lengths = array();

		return $lengths[ $bucket ] ??= 2 ** ( $bucket / self::LENGTH_STEPS ) - 1;
	}
}
