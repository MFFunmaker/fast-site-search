<?php

namespace Tests\Fakes;

use PhpToken;

/**
 * Everything outside of itself that a PHP file names: classes, functions, constants and global variables.
 *
 * PHP looks for a function or a constant without a namespace in the global one too, so such a name is given as it is
 * written. A class is given in full.
 */
final class UsedNames {

	private const array SUPERGLOBALS = array( '$GLOBALS', '$_SERVER', '$_GET', '$_POST', '$_FILES', '$_COOKIE', '$_SESSION', '$_REQUEST', '$_ENV' );

	/** Functions that call another one by its name. */
	private const array CALLERS = array( 'array_map', 'array_filter', 'array_reduce', 'array_walk', 'usort', 'uasort', 'uksort', 'array_udiff', 'array_uintersect', 'preg_replace_callback', 'iterator_apply', 'call_user_func', 'call_user_func_array', 'is_callable', 'function_exists', 'class_exists', 'defined', 'constant' );

	/** What PHP itself means by these. */
	private const array RESERVED = array( 'self', 'parent', 'static', 'true', 'false', 'null', 'int', 'float', 'string', 'bool', 'mixed', 'void', 'never', 'iterable', 'object', 'enum' );

	/** @var list<PhpToken> Without spaces and comments. */
	private array $tokens;

	private string $namespace = '';

	/** @var array<string, string> Full names by alias in lowercase. */
	private array $imports = array();

	/** @var array<string, true> */
	private array $names = array();

	/**
	 * @return list<string>
	 */
	public static function in( string $code ): array {
		$file = new self();

		$file->tokens = array_values( array_filter( PhpToken::tokenize( $code ), fn ( PhpToken $token ) => ! $token->isIgnorable() ) );
		$file->read();

		return array_keys( $file->names );
	}

	private function read(): void {
		$depth = 0;

		for ( $i = 0, $end = count( $this->tokens ); $i < $end; $i++ ) {
			$token = $this->tokens[ $i ];

			if ( $token->is( T_NAMESPACE ) ) {
				$this->namespace = $this->tokens[ ++$i ]->text;
			} elseif ( $token->is( T_USE ) && $depth === 0 && ! $this->is( $i - 1, ')' ) ) {
				$i = $this->read_import( $i + 1 );
			} elseif ( $token->is( array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ) ) || $token->text === '{' ) {
				++$depth;
			} elseif ( $token->text === '}' ) {
				--$depth;
			} elseif ( $token->is( T_GLOBAL ) || in_array( $token->text, self::SUPERGLOBALS, true ) ) {
				$this->add( $token->text );
			} elseif ( $token->is( array( T_EVAL, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE ) ) ) {
				$this->add( $token->text );
			} elseif ( $token->is( T_NAME_FULLY_QUALIFIED ) ) {
				$this->add( ltrim( $token->text, '\\' ) );
			} elseif ( $token->is( T_NAME_QUALIFIED ) ) {
				[ $first, $rest ] = explode( '\\', $token->text, 2 );
				$this->add( ( $this->imports[ strtolower( $first ) ] ?? "$this->namespace\\$first" ) . "\\$rest" );
			} elseif ( $token->is( T_STRING ) ) {
				$this->read_word( $i );
			}
		}
	}

	/**
	 * @return int Where the import ends.
	 */
	private function read_import( int $i ): int {
		$group = '';
		$name  = '';

		for ( ; ! $this->is( $i, ';' ); $i++ ) {
			$token = $this->tokens[ $i ];

			if ( $token->is( array( T_FUNCTION, T_CONST ) ) ) {
				continue;
			}

			if ( $this->is( $i, '{' ) ) {
				$group = $name;
			} elseif ( $token->is( T_AS ) ) {
				$this->imports[ strtolower( $this->tokens[ ++$i ]->text ) ] = $group . $name;
			} elseif ( $token->is( array( T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED ) ) ) {
				$name = ltrim( $token->text, '\\' ) . ( $this->is( $i + 1, '\\' ) ? '\\' : '' );

				if ( ! str_ends_with( $name, '\\' ) ) {
					$this->add( $group . $name );
					$this->imports[ strtolower( substr( strrchr( "\\$name", '\\' ), 1 ) ) ] = $group . $name;
				}
			}
		}

		return $i;
	}

	private function read_word( int $i ): void {
		$word = $this->tokens[ $i ]->text;

		$is_member   = $i > 0 && $this->tokens[ $i - 1 ]->is( array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON ) );
		$is_declared = $this->is_declaration( $i );
		$is_argument = $this->is( $i + 1, ':' ) && ( $this->is( $i - 1, '(' ) || $this->is( $i - 1, ',' ) );

		if ( $is_member || $is_declared || $is_argument || in_array( strtolower( $word ), self::RESERVED, true ) ) {
			return;
		}

		if ( $this->is( $i + 1, '(' ) && ! $this->tokens[ $i - 1 ]->is( T_NEW ) ) {
			$this->add( $this->imports[ strtolower( $word ) ] ?? $word );

			if ( in_array( strtolower( $word ), self::CALLERS, true ) ) {
				$this->read_called_names( $i + 2 );
			}

			return;
		}

		if ( isset( $this->imports[ strtolower( $word ) ] ) ) {
			return;
		}

		// By the usual rule for names, one in capitals is a constant.
		$this->add( strtoupper( $word ) === $word || self::is_native( $word ) ? $word : "$this->namespace\\$word" );
	}

	private function is_declaration( int $i ): bool {
		$before = $this->tokens[ $i - 1 ];

		return $before->is( array( T_FUNCTION, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_CONST ) )
			|| $this->is( $i + 1, '=' )
			|| ( $before->is( T_CASE ) && $this->is( $i + 1, ';' ) )
			|| ( $before->text === '&' && $this->tokens[ $i - 2 ]->is( T_FUNCTION ) );
	}

	/**
	 * Names of functions as text: array_map( 'trim', $texts ).
	 */
	private function read_called_names( int $i ): void {
		for ( $depth = 1; $depth > 0; $i++ ) {
			$text   = $this->tokens[ $i ]->text;
			$depth += array( '(' => 1, '[' => 1, ')' => -1, ']' => -1 )[ $text ] ?? 0;

			if ( $depth === 1 && $this->tokens[ $i ]->is( T_CONSTANT_ENCAPSED_STRING ) && preg_match( '/^.\\\\?([a-z_]\w*).$/i', $text, $found ) ) {
				$this->add( $found[1] );
			}
		}
	}

	private function is( int $i, string $text ): bool {
		return ( $this->tokens[ $i ] ?? null )?->text === $text;
	}

	private function add( string $name ): void {
		$this->names[ $name ] = true;
	}

	/**
	 * Whether PHP itself has a class, function or constant of this name.
	 */
	public static function is_native( string $name ): bool {
		static $functions = null, $constants = null;

		$functions ??= array_flip( get_defined_functions()['internal'] );
		$constants ??= array_merge( ...array_values( array_diff_key( get_defined_constants( true ), array( 'user' => true ) ) ) );

		if ( isset( $functions[ strtolower( $name ) ] ) || array_key_exists( $name, $constants ) || str_starts_with( $name, '__' ) ) {
			return true;
		}

		return ( class_exists( $name, false ) || interface_exists( $name, false ) ) && ( new \ReflectionClass( $name ) )->isInternal();
	}
}
