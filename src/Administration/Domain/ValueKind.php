<?php

namespace IkesFastSiteSearch\Administration\Domain;

/**
 * What the values of a custom field are like.
 */
enum ValueKind: string {

	case TEXT   = 'text';
	case CODE   = 'code';
	case NUMBER = 'number';
	case DATE   = 'date';
	case SWITCH = 'switch';
	case LINK   = 'link';
	case DATA   = 'data';

	/** As many digits as a bar code has. Those with ten are more often a time. */
	private const string BAR_CODE_PATTERN = '/^(\d{8}|\d{12,14})$/';

	/** With a digit, and in one or two parts. More of them are a sentence. */
	private const string CODE_PATTERN = '/^(?=.*\d)[\p{L}\d]+([-_.\/][\p{L}\d]+){0,4}( [\p{L}\d]+([-_.\/][\p{L}\d]+){0,4})?$/u';

	public static function of( string $value ): self {
		$value = trim( $value );

		return match ( true ) {
			in_array( strtolower( $value ), array( '0', '1', 'yes', 'no', 'on', 'off', 'true', 'false' ), true ) => self::SWITCH,
			(bool) preg_match( '/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])([T ][\d:.+Z-]+)?$|^(19|20)\d\d(0[1-9]|1[0-2])(0[1-9]|[12]\d|3[01])$/', $value ) => self::DATE,
			(bool) preg_match( self::BAR_CODE_PATTERN, $value ) => self::CODE,
			(bool) preg_match( '/^[+-]?(?:\d[\d,]*(?:\.\d+)?|\.\d+)$/', $value ) => self::NUMBER,
			(bool) preg_match( '~^(https?:)?//\S+$~i', $value ) => self::LINK,
			(bool) preg_match( '/^(?:[aOs]:\d+:|b:[01];|i:-?\d+;|d:-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?;|\{\s*"|\{\s*\}|\[\s*[\[{"]|\[\s*\]|\[\s*-?\d+(?:\.\d+)?\s*,)/s', $value ) => self::DATA,
			(bool) preg_match( self::CODE_PATTERN, $value ) && ! preg_match( '/\p{L}{5}/u', $value ) => self::CODE,
			default => self::TEXT,
		};
	}

	/**
	 * Whether visitors type such values into a search.
	 */
	public function is_searched_for(): bool {
		return $this === self::TEXT || $this === self::CODE;
	}
}
