<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

/**
 * Gets from the HTML of a post the words that a reader sees.
 */
final readonly class PostText {

	/** Tags that don't separate words: "<b>H</b>ello" is one word, but two table cells are not. */
	private const string INLINE = 'a|abbr|acronym|b|bdi|bdo|big|cite|code|data|del|dfn|em|font|i|ins|kbd|mark|q|s|samp|small|span|strike|strong|sub|sup|time|tt|u|var|wbr';

	/** Shortcode attributes with text that is shown. */
	private const string SHOWN = 'alt|button_text|caption|content|description|heading|label|subheading|subtitle|tagline|text|title';

	/** Up to the end of a tag, or of a shortcode with "]". An end inside quotes is not one. */
	private const string ATTRIBUTES = '(?:[^"\'%1$s]++|"[^"]*+"|\'[^\']*+\'|["\'])*+';

	/** @var array<string, string> Tag-stripping regular expressions that run whenever HTML tags are present. */
	private array $tag_rules;

	private string $invisible_open;

	private ?string $shortcode;

	/**
	 * @param array<string> $shortcodes The names of those that exist. "[sic]" is text.
	 */
	public function __construct( array $shortcodes ) {
		$attributes           = sprintf( self::ATTRIBUTES, '>' );
		$this->invisible_open = "~<(script|style|template)(?![\w:-])$attributes>~i";
		$this->tag_rules      = array(
			'~</?+(?:' . self::INLINE . ")(?![\w:-])$attributes>~i" => '',
			"~</?+[a-z]$attributes>~i" => ' ',
			'~<[!?][^>]*+>~'           => ' ',
		);

		$names           = implode( '|', array_map( fn ( string $name ) => preg_quote( $name, '~' ), array_filter( $shortcodes, fn ( string $name ) => $name !== '' ) ) );
		$this->shortcode = $names === '' ? null : "~\[/?+(?:$names)(?![\w-])(" . sprintf( self::ATTRIBUTES, '\]' ) . ')\]~';
	}

	public function of( ?string $html, bool $with_blocks = true ): string {
		$text = (string) $html;

		// Most titles and names are only text.
		if ( strpbrk( $text, '<[&' ) === false ) {
			return $text;
		}

		// Extract ACF block JSON before shortcodes are rewritten so attributes can't break the JSON.
		$fields = $with_blocks && str_contains( $text, '<' ) ? $this->block_fields( $text ) : '';

		if ( $this->shortcode !== null && str_contains( $text, '[' ) ) {
			$text = preg_replace_callback( $this->shortcode, fn ( array $found ) => ' ' . self::shown_attributes( $found[1] ) . ' ', $text ) ?? $text;
		}

		if ( str_contains( $text, '<' ) ) {
			if ( stripos( $text, '<script' ) !== false || stripos( $text, '<style' ) !== false || stripos( $text, '<template' ) !== false ) {
				$text = $this->strip_invisible( $text );
			}

			if ( str_contains( $text, '<!--' ) ) {
				$text = self::strip_comments( $text );
			}

			$text = preg_replace( array_keys( $this->tag_rules ), array_values( $this->tag_rules ), $text ) ?? wp_strip_all_tags( str_replace( '<', ' <', $text ) );
		}

		if ( str_contains( $text, '&' ) ) {
			$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}

		return $fields === '' ? $text : "$text $fields";
	}

	/**
	 * What a visitor surely sees of a shortcode that is not printed.
	 */
	public static function shown_attributes( string $attributes ): string {
		preg_match_all( '~(?<![\w-])(?:' . self::SHOWN . ')\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~i', $attributes, $found );

		return implode( ' ', array_map( fn ( string $double, string $single ) => $double . $single, $found[1], $found[2] ) );
	}

	/**
	 * The comment in which of() finds what was entered into a block of Advanced Custom Fields.
	 *
	 * @param array<string, mixed> $attributes
	 */
	public static function fields_of( string $block, array $attributes ): string {
		return str_starts_with( $block, 'acf/' ) ? get_comment_delimited_block_content( $block, $attributes, '' ) : '';
	}

	/**
	 * Strips script, style, and template elements in strictly linear time even on unclosed tags.
	 */
	private function strip_invisible( string $html ): string {
		$out    = '';
		$offset = 0;
		$length = strlen( $html );

		while ( $offset < $length && preg_match( $this->invisible_open, $html, $found, PREG_OFFSET_CAPTURE, $offset ) === 1 ) {
			$start     = (int) $found[0][1];
			$after     = $start + strlen( $found[0][0] );
			$tag       = strtolower( $found[1][0] );
			$close_pos = stripos( $html, "</$tag", $after );

			if ( $close_pos === false ) {
				// No closing tag remains anywhere in the string; leave unclosed markup untouched in O(1).
				break;
			}

			$close_end = strpos( $html, '>', $close_pos + 2 + strlen( $tag ) );

			if ( $close_end === false ) {
				break;
			}

			// Verify only optional whitespace stands between </tag and >.
			$between = substr( $html, $close_pos + 2 + strlen( $tag ), $close_end - ( $close_pos + 2 + strlen( $tag ) ) );

			if ( trim( $between ) !== '' ) {
				$out   .= substr( $html, $offset, $after - $offset );
				$offset = $after;
				continue;
			}

			$out   .= substr( $html, $offset, $start - $offset ) . ' ';
			$offset = $close_end + 1;
		}

		return $offset === 0 ? $html : $out . substr( $html, $offset );
	}

	/**
	 * Strips HTML comments in strictly linear time even when input contains thousands of unclosed "<!--" tokens.
	 */
	private static function strip_comments( string $html ): string {
		$out    = '';
		$offset = 0;

		while ( true ) {
			$start = strpos( $html, '<!--', $offset );

			if ( $start === false ) {
				break;
			}

			$end = strpos( $html, '-->', $start + 4 );

			if ( $end === false ) {
				break;
			}

			$out   .= substr( $html, $offset, $start - $offset );
			$offset = $end + 3;
		}

		return $offset === 0 ? $html : $out . substr( $html, $offset );
	}

	/**
	 * Advanced Custom Fields keeps what is entered into its blocks in the comment that marks the block.
	 */
	private function block_fields( string $html ): string {
		if ( ! str_contains( $html, '<!-- wp:acf/' ) ) {
			return '';
		}

		$texts  = array();
		$offset = 0;

		while ( true ) {
			$start = strpos( $html, '<!-- wp:acf/', $offset );

			if ( $start === false ) {
				break;
			}

			$end = strpos( $html, '-->', $start + 12 );

			if ( $end === false ) {
				break;
			}

			$space = strpos( $html, ' ', $start + 12 );
			$json  = $space !== false && $space < $end ? trim( substr( $html, $space + 1, $end - $space - 1 ) ) : '';

			if ( str_ends_with( $json, '/' ) ) {
				$json = rtrim( substr( $json, 0, -1 ) );
			}

			if ( str_starts_with( $json, '{' ) && str_ends_with( $json, '}' ) ) {
				foreach ( (array) ( json_decode( $json, true )['data'] ?? array() ) as $name => $value ) {
					// "_heading" says which field "heading" is.
					if ( is_string( $value ) && ! is_numeric( $value ) && ! str_starts_with( (string) $name, '_' ) ) {
						$texts[] = $this->of( $value, false );
					}
				}
			}

			$offset = $end + 3;
		}

		return implode( ' ', $texts );
	}
}
