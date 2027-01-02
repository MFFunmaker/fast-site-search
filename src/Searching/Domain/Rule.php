<?php

namespace IkesFastSiteSearch\Searching\Domain;

use InvalidArgumentException;

/**
 * Something that the owner leaves out of the search.
 *
 * It names a term or a page by its number, so it still means the same after that one got another name or another place.
 */
final readonly class Rule {

	/** Everything in a category or with another term, also in those below it: "term:12". */
	public const string TERM = 'term';

	/** Everything of one kind that is older than so many years: "older:2:post". */
	public const string OLDER = 'older';

	/** A page with all below it: "below:34". */
	public const string BELOW = 'below';

	/**
	 * @param string $kind   One of the three.
	 * @param int    $number The term, the years or the page.
	 * @param string $type   The post type, if it is about the age.
	 */
	private function __construct(
		public string $written,
		public string $kind,
		public int $number,
		public string $type,
	) {}

	/**
	 * @throws InvalidArgumentException When this is no rule.
	 */
	public static function of( string $written ): self {
		if ( ! preg_match( '/^(?:(?:term|below):[1-9]\d{0,17}|older:[1-9]\d?:[a-z0-9_-]{1,20})$/D', $written ) ) {
			throw new InvalidArgumentException( 'This is not a rule.' );
		}

		[ $kind, $number, $type ] = array( ...explode( ':', $written ), '' );

		return new self( $written, $kind, (int) $number, $type );
	}

	/**
	 * @param array<string> $written
	 *
	 * @return list<self> Each one once.
	 *
	 * @throws InvalidArgumentException When one of them is no rule.
	 */
	public static function all( array $written ): array {
		return array_values( array_map( self::of( ... ), array_unique( $written ) ) );
	}
}
