<?php

namespace IkesFastSiteSearch\Searching\Infrastructure;

/**
 * What an SQL condition says about post types and statuses. Most searches ask for nothing else, and then nobody has to
 * ask the database about every single post.
 *
 * It understands comparisons of these columns with texts, and AND, OR, NOT and parentheses around them. Whatever else
 * there is counts as unknown, so the answer for a kind of post is yes, no or perhaps.
 */
final class KindCondition {

	/** A list of numbers in parentheses is one token, because it can be a list of all products of a shop. */
	private const string TOKEN = '~\s*+(\([\d,\s]++\)|\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'|"(?:[^"\\\\]++|\\\\.|"")*+"|/\*.*?\*/|--[^\n]*|#[^\n]*|`[^`]*+`(?:\.`[^`]*+`)?+|[\w.{}@]++|\|\||&&|<>|!=|<=|>=|\S)~s';

	/** @var array<string, self> Bounded static memoization of parsed immutable WHERE trees across repeated queries. */
	private static array $cache = array();

	/**
	 * @param array<mixed>      $tree       Of these: array( 'and', list of trees ), array( 'or', list of trees ), array( 'not', tree ),
	 *     array( 'is', column, list of texts ) or array( 'known', bool|null ).
	 * @param array<int, string> $others    By where each begins.
	 * @param list<string>|null $kinds_sql  Top-level SQL parts that depend only on post_type and post_status; null until computed lazily.
	 * @param string            $source_sql Original SQL string for lazy kinds_sql() extraction.
	 * @param string            $posts      The posts table name for lazy kinds_sql() extraction.
	 */
	private function __construct(
		private readonly array $tree,
		private readonly array $others,
		private ?array $kinds_sql = null,
		private readonly string $source_sql = '',
		private readonly string $posts = '',
	) {}

	/**
	 * @param string $sql   A condition.
	 * @param string $posts The name of the posts table.
	 */
	public static function of( string $sql, string $posts ): self {
		$key = $posts . "\0" . $sql;

		if ( isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}

		preg_match_all( self::TOKEN, $sql, $found, PREG_OFFSET_CAPTURE );
		$tokens = array_column( $found[1], 0 );

		if ( ! $tokens ) {
			$result = new self( array( 'known', null ), array(), array() );
		} else {
			$at   = 0;
			$tree = self::alternatives( $tokens, $at, $posts );
			$tree = $at === count( $tokens ) ? $tree : array( 'known', null );

			if ( self::is_understood( $tree ) ) {
				// Avoid a second pass over tokens via split_parts() unless kinds_sql() is actually requested.
				$result = new self( $tree, array(), null, $sql, $posts );
			} else {
				[ $others, $kinds_sql ] = self::split_parts( $sql, $found[1], $posts );
				$result                 = new self( $tree, $others, $kinds_sql );
			}
		}

		if ( count( self::$cache ) >= 32 ) {
			array_shift( self::$cache );
		}

		self::$cache[ $key ] = $result;

		return $result;
	}

	/**
	 * @param list<array{string, int}> $found Each token and where it is.
	 *
	 * @return array{array<int, string>, list<string>} Unknown conditions by where each begins, and understood post_type/post_status
	 *     conditions.
	 */
	private static function split_parts( string $sql, array $found, string $posts ): array {
		$tokens    = array_column( $found, 0 );
		$others    = array();
		$kinds_sql = array();
		$at        = 0;

		do {
			$start = $at;
			$node  = self::condition( $tokens, $at, $posts );

			if ( $at === $start ) {
				return array( array( $sql ), array() );
			}

			$end  = $found[ $at - 1 ][1] + strlen( $tokens[ $at - 1 ] );
			$part = substr( $sql, $found[ $start ][1], $end - $found[ $start ][1] );
			$part = str_starts_with( $tokens[ $at - 1 ], '--' ) || str_starts_with( $tokens[ $at - 1 ], '#' ) ? "$part\n" : $part;

			if ( ! self::is_understood( $node ) ) {
				$others[ $found[ $start ][1] ] = $part;
			} elseif ( self::is_kind_only( $node ) ) {
				$kinds_sql[] = $part;
			}

			$next = strtoupper( $tokens[ $at ] ?? '' );
			++$at;
		} while ( $next === 'AND' );

		// With an OR between them, or a parenthesis too many, they are no parts that all have to be met.
		return $next === '' ? array( $others, $kinds_sql ) : array( array( $sql ), array() );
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
	 * @return array<int, string> What it asks beside that: conditions that all have to be met, by where each begins.
	 */
	public function others(): array {
		return $this->others;
	}

	/**
	 * @return list<string> Top-level SQL conditions on post_type and post_status alone, for composite index seeks.
	 */
	public function kinds_sql(): array {
		if ( $this->kinds_sql === null ) {
			preg_match_all( self::TOKEN, $this->source_sql, $found, PREG_OFFSET_CAPTURE );
			$this->kinds_sql = self::split_parts( $this->source_sql, $found[1], $this->posts )[1];
		}

		return $this->kinds_sql;
	}

	/**
	 * Fast O(|AST|) sound check for whether every satisfiable (post_type, post_status) pair lies strictly inside the
	 * allowed sets. Returns true only when guaranteed covered; false means the caller should verify with allows().
	 *
	 * @param array<string, true> $allowed_types    Lowercase type names as keys.
	 * @param array<string, true> $allowed_statuses Lowercase status names as keys.
	 */
	public function allows_only( array $allowed_types, array $allowed_statuses ): bool {
		[ $types_ok, $statuses_ok ] = self::bounded_by( $this->tree, $allowed_types, $allowed_statuses );

		return $types_ok && $statuses_ok;
	}

	/**
	 * Sound bottom-up abstract interpretation returning [types_bounded, statuses_bounded].
	 *
	 * @param array<mixed>        $node
	 * @param array<string, true> $allowed_types
	 * @param array<string, true> $allowed_statuses
	 *
	 * @return array{bool, bool}
	 */
	private static function bounded_by( array $node, array $allowed_types, array $allowed_statuses ): array {
		switch ( $node[0] ) {
			case 'known':
				return $node[1] === false ? array( true, true ) : array( false, false );

			case 'is':
				$set = $node[1] === 'post_type' ? $allowed_types : $allowed_statuses;

				foreach ( $node[2] as $value ) {
					if ( ! isset( $set[ $value ] ) ) {
						return array( false, false );
					}
				}

				return $node[1] === 'post_type' ? array( true, false ) : array( false, true );

			case 'and':
				$types_ok    = false;
				$statuses_ok = false;

				foreach ( $node[1] as $child ) {
					[ $ct, $cs ] = self::bounded_by( $child, $allowed_types, $allowed_statuses );
					$types_ok    = $types_ok || $ct;
					$statuses_ok = $statuses_ok || $cs;

					if ( $types_ok && $statuses_ok ) {
						return array( true, true );
					}
				}

				return array( $types_ok, $statuses_ok );

			case 'or':
				$types_ok    = true;
				$statuses_ok = true;

				foreach ( $node[1] as $child ) {
					[ $ct, $cs ] = self::bounded_by( $child, $allowed_types, $allowed_statuses );
					$types_ok    = $types_ok && $ct;
					$statuses_ok = $statuses_ok && $cs;

					if ( ! $types_ok && ! $statuses_ok ) {
						return array( false, false );
					}
				}

				return array( $types_ok, $statuses_ok );

			default:
				return array( false, false );
		}
	}

	/**
	 * Exact (post_type, post_status) pairs when the condition constrains both columns to finite positive sets.
	 * Enables splitting IN (...) queries into per-pair UNION ALL seeks on type_status_date with zero filesort.
	 *
	 * @return list<array{string, string}>|null Null when either column is unconstrained, negated, or exceeds $limit pairs.
	 */
	public function pairs( int $limit = 12 ): ?array {
		$conjuncts = $this->tree[0] === 'and' ? $this->tree[1] : array( $this->tree );
		$types     = null;
		$statuses  = null;

		foreach ( $conjuncts as $node ) {
			if ( ! self::is_kind_only( $node ) ) {
				continue;
			}

			$extracted = self::positive_column_values( $node );

			if ( $extracted === null ) {
				return null;
			}

			[ $column, $values ] = $extracted;

			if ( $column === 'post_type' ) {
				$types = $types === null ? $values : array_values( array_intersect( $types, $values ) );
			} else {
				$statuses = $statuses === null ? $values : array_values( array_intersect( $statuses, $values ) );
			}
		}

		if ( ! $types || ! $statuses || count( $types ) * count( $statuses ) > $limit ) {
			return null;
		}

		$pairs = array();

		foreach ( $types as $type ) {
			foreach ( $statuses as $status ) {
				$pairs[] = array( $type, $status );
			}
		}

		return $pairs;
	}

	/**
	 * Extracts [column, unique positive values] from a pure post_type or post_status node (e.g. col IN (...) or col = a OR col = b).
	 *
	 * @param array<mixed> $node
	 *
	 * @return array{string, list<string>}|null
	 */
	private static function positive_column_values( array $node ): ?array {
		if ( $node[0] === 'is' ) {
			return array( (string) $node[1], array_values( array_unique( $node[2] ) ) );
		}

		if ( $node[0] === 'or' ) {
			$column = null;
			$values = array();

			foreach ( $node[1] as $branch ) {
				$part = self::positive_column_values( $branch );

				if ( $part === null || ( $column !== null && $part[0] !== $column ) ) {
					return null;
				}

				$column = $part[0];
				array_push( $values, ...$part[1] );
			}

			return $column === null ? null : array( $column, array_values( array_unique( $values ) ) );
		}

		return null;
	}

	/**
	 * Whether a parsed node depends only on post_type/post_status (never post_password or constant checks).
	 *
	 * @param array<mixed> $tree
	 */
	private static function is_kind_only( array $tree ): bool {
		return match ( $tree[0] ) {
			'is'        => true,
			'not'       => self::is_kind_only( $tree[1] ),
			'and', 'or' => count( array_filter( $tree[1], self::is_kind_only( ... ) ) ) === count( $tree[1] ),
			default     => false,
		};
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
			$token  = strtoupper( $tokens[ $at ] );
			$depth += array(
				'('    => 1,
				')'    => -1,
				'CASE' => 1,
				'END'  => -1,
			)[ $token ] ?? 0;

			if ( $depth < 0 ) {
				break;
			}

			if ( $depth === 0 ) {
				if ( $token === 'BETWEEN' ) {
					$is_between = true;
				} elseif ( $token === 'AND' ) {
					$is_between = false;
				}
			}

			++$at;
		}

		return self::comparison( array_slice( $tokens, $start, $at - $start ), $posts );
	}

	private static function is_end( string $token ): bool {
		return in_array( strtoupper( $token ), array( '', 'AND', 'OR', 'XOR', '||', '&&', ')' ), true );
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

		$column     = strtolower( str_replace( '`', '', $column ) );
		$column     = str_starts_with( $column, strtolower( $posts ) . '.' ) ? substr( $column, strlen( $posts ) + 1 ) : $column;
		$raw_values = array_values( $texts );
		$texts      = array_map( self::text( ... ), $raw_values );

		if ( ! $is_clear || in_array( null, $texts, true ) ) {
			return array( 'known', null );
		}

		$all_digits = count( array_filter( $raw_values, ctype_digit( ... ) ) ) === count( $raw_values );
		$is         = match ( true ) {
			$column === 'post_type', $column === 'post_status' => array( 'is', $column, $texts ),
			// The index has no posts with a password.
			$column === 'post_password'                        => array( 'known', in_array( '', $texts, true ) ),
			// Such as "1 = 1".
			ctype_digit( $column ) && $all_digits              => array( 'known', in_array( (int) $column, array_map( intval( ... ), $raw_values ), true ) ),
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
