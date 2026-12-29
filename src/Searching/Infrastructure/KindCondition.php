<?php

namespace FastSiteSearch\Searching\Infrastructure;

/**
 * What an SQL condition says about post types and statuses. Most searches ask for nothing else, and then nobody has to
 * ask the database about every single post.
 *
 * It understands comparisons of these columns with texts, and AND, OR, NOT and parentheses around them. Whatever else
 * there is counts as unknown, so the answer for a kind of post is yes, no or perhaps.
 */
final readonly class KindCondition {

	private const string TOKEN = '~\s*+(\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'|"(?:[^"\\\\]++|\\\\.|"")*+"|`[^`]*+`(?:\.`[^`]*+`)?+|[\w.{}@]++|<>|!=|<=|>=|\S)~s';

	/**
	 * @param array<mixed> $tree Of these: array( 'and', list of trees ), array( 'or', list of trees ), array( 'not', tree ),
	 *     array( 'is', column, list of texts ) or array( 'known', bool|null ).
	 * @param list<string> $others
	 */
	private function __construct(
		private array $tree,
		private array $others,
	) {}

	/**
	 * @param string $sql   A condition.
	 * @param string $posts The name of the posts table.
	 */
	public static function of( string $sql, string $posts ): self {
		preg_match_all( self::TOKEN, $sql, $found, PREG_OFFSET_CAPTURE );
		$tokens = array_column( $found[1], 0 );
		$at     = 0;
		$tree   = self::alternatives( $tokens, $at, $posts );
		$tree   = $at === count( $tokens ) ? $tree : array( 'known', null );

		return new self( $tree, self::is_understood( $tree ) ? array() : self::unknown_parts( $sql, $found[1], $posts ) );
	}

	/**
	 * @param list<array{string, int}> $found Each token and where it is.
	 *
	 * @return list<string>
	 */
	private static function unknown_parts( string $sql, array $found, string $posts ): array {
		$tokens = array_column( $found, 0 );
		$parts  = array();
		$at     = 0;

		do {
			$start = $at;

			if ( ! self::is_understood( self::condition( $tokens, $at, $posts ) ) ) {
				$end     = $found[ $at - 1 ][1] + strlen( $tokens[ $at - 1 ] );
				$parts[] = substr( $sql, $found[ $start ][1], $end - $found[ $start ][1] );
			}

			$next = strtoupper( $tokens[ $at ] ?? '' );
			++$at;
		} while ( $next === 'AND' );

		// With an OR between them, or a parenthesis too many, they are no parts that all have to be met.
		return $next === '' ? $parts : array( $sql );
	}

	/**
	 * @return bool|null Whether posts of this kind meet it; null when that depends on something else.
	 */
	public function allows( string $type, string $status ): ?bool {
		return self::evaluated(
			$this->tree,
			array(
				'post_type'   => strtolower( $type ),
				'post_status' => strtolower( $status ),
			)
		);
	}

	/**
	 * @return list<string> What it asks beside that: conditions that all have to be met.
	 */
	public function others(): array {
		return $this->others;
	}

	/**
	 * @param array<mixed>          $tree
	 * @param array<string, string> $kind By column.
	 */
	private static function evaluated( array $tree, array $kind ): ?bool {
		switch ( $tree[0] ) {
			case 'known':
				return $tree[1];

			case 'is':
				return in_array( $kind[ $tree[1] ], $tree[2], true );

			case 'not':
				$result = self::evaluated( $tree[1], $kind );
				return $result === null ? null : ! $result;
		}

		// One "no" decides an AND, and one "yes" an OR.
		$decisive = $tree[0] === 'or';
		$result   = ! $decisive;

		foreach ( $tree[1] as $part ) {
			$value = self::evaluated( $part, $kind );

			if ( $value === $decisive ) {
				return $decisive;
			}

			if ( $value === null ) {
				$result = null;
			}
		}

		return $result;
	}

	/**
	 * @param array<mixed> $tree
	 */
	private static function is_understood( array $tree ): bool {
		return match ( $tree[0] ) {
			'known'     => $tree[1] !== null,
			'is'        => true,
			'not'       => self::is_understood( $tree[1] ),
			'and', 'or' => count( array_filter( $tree[1], self::is_understood( ... ) ) ) === count( $tree[1] ),
		};
	}

	/**
	 * @param list<string> $tokens
	 *
	 * @return array<mixed>
	 */
	private static function alternatives( array $tokens, int &$at, string $posts ): array {
		$parts = array( self::requirements( $tokens, $at, $posts ) );

		while ( strtoupper( $tokens[ $at ] ?? '' ) === 'OR' ) {
			++$at;
			$parts[] = self::requirements( $tokens, $at, $posts );
		}

		return count( $parts ) === 1 ? $parts[0] : array( 'or', $parts );
	}

	/**
	 * @param list<string> $tokens
	 *
	 * @return array<mixed>
	 */
	private static function requirements( array $tokens, int &$at, string $posts ): array {
		$parts = array( self::condition( $tokens, $at, $posts ) );

		while ( strtoupper( $tokens[ $at ] ?? '' ) === 'AND' ) {
			++$at;
			$parts[] = self::condition( $tokens, $at, $posts );
		}

		return count( $parts ) === 1 ? $parts[0] : array( 'and', $parts );
	}

	/**
	 * @param list<string> $tokens
	 *
	 * @return array<mixed>
	 */
	private static function condition( array $tokens, int &$at, string $posts ): array {
		if ( strtoupper( $tokens[ $at ] ?? '' ) === 'NOT' ) {
			++$at;

			return array( 'not', self::condition( $tokens, $at, $posts ) );
		}

		$start = $at;

		if ( ( $tokens[ $at ] ?? '' ) === '(' ) {
			++$at;
			$group = self::alternatives( $tokens, $at, $posts );

			if ( ( $tokens[ $at ] ?? '' ) === ')' && self::is_end( $tokens[ $at + 1 ] ?? '' ) ) {
				++$at;

				return $group;
			}

			// It was the start of something like "( a + b ) > c".
			$at = $start;
		}

		$depth      = 0;
		$is_between = false;

		while ( isset( $tokens[ $at ] ) && ( $depth > 0 || $is_between || ! self::is_end( $tokens[ $at ] ) ) ) {
			$token      = strtoupper( $tokens[ $at ] );
			$depth     += array(
				'(' => 1,
				')' => -1,
			)[ $token ] ?? 0;
			$is_between = $depth === 0 && ( $token === 'BETWEEN' || ( $is_between && $token !== 'AND' ) );
			++$at;
		}

		return self::comparison( array_slice( $tokens, $start, $at - $start ), $posts );
	}

	private static function is_end( string $token ): bool {
		return in_array( strtoupper( $token ), array( '', 'AND', 'OR', ')' ), true );
	}

	/**
	 * @param list<string> $tokens
	 *
	 * @return array<mixed>
	 */
	private static function comparison( array $tokens, string $posts ): array {
		$column = array_shift( $tokens ) ?? '';
		$is_not = strtoupper( $tokens[0] ?? '' ) === 'NOT';

		if ( $is_not ) {
			array_shift( $tokens );
		}

		$operator = strtoupper( array_shift( $tokens ) ?? '' );

		if ( $operator === 'IN' && array_shift( $tokens ) === '(' && array_pop( $tokens ) === ')' ) {
			$separators = array_filter( $tokens, fn ( int $i ) => $i % 2 === 1, ARRAY_FILTER_USE_KEY );
			$texts      = array_diff_key( $tokens, $separators );
			$is_clear   = count( $tokens ) % 2 === 1 && ! array_diff( $separators, array( ',' ) );
		} else {
			$is_not   = $operator !== '=';
			$texts    = $tokens;
			$is_clear = in_array( $operator, array( '=', '<>', '!=' ), true ) && count( $tokens ) === 1;
		}

		$column = strtolower( str_replace( '`', '', $column ) );
		$column = str_starts_with( $column, strtolower( $posts ) . '.' ) ? substr( $column, strlen( $posts ) + 1 ) : $column;
		$texts  = array_map( self::text( ... ), array_values( $texts ) );

		if ( ! $is_clear || in_array( null, $texts, true ) ) {
			return array( 'known', null );
		}

		$is = match ( true ) {
			$column === 'post_type', $column === 'post_status' => array( 'is', $column, $texts ),
			// The index has no posts with a password.
			$column === 'post_password'                        => array( 'known', in_array( '', $texts, true ) ),
			// Such as "1 = 1".
			ctype_digit( $column )                             => array( 'known', in_array( $column, $texts, true ) ),
			default                                            => array( 'known', null ),
		};

		return $is_not ? array( 'not', $is ) : $is;
	}

	/**
	 * @return string|null What a token stands for if it is a text or a number. The database doesn't mind upper and lower
	 *     case here.
	 */
	private static function text( string $token ): ?string {
		if ( ctype_digit( $token ) ) {
			return $token;
		}

		$is_text = strlen( $token ) > 1 && in_array( $token[0], array( "'", '"' ), true ) && ! str_contains( $token, '\\' );

		return $is_text ? strtolower( substr( $token, 1, -1 ) ) : null;
	}
}
