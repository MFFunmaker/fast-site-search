<?php

namespace FastSiteSearch\Indexing\Infrastructure;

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

	/** @var array<string, string> Regular expressions and what to put in place of what they find. */
	private array $rules;

	private ?string $shortcode;

	/**
	 * @param array<string> $shortcodes The names of those that exist. "[sic]" is text.
	 */
	public function __construct( array $shortcodes ) {
		$attributes  = sprintf( self::ATTRIBUTES, '>' );
		$this->rules = array(
			"~<(script|style|template)\b$attributes>.*?</\\1\s*+>~is" => ' ',
			'~<!--.*?-->~s'            => '',
			'~</?+(?:' . self::INLINE . ")(?![\w:-])$attributes>~i" => '',
			"~</?+[a-z]$attributes>~i" => ' ',
			'~<[!?][^>]*+>~'           => ' ',
		);

		$names           = implode( '|', array_map( fn ( string $name ) => preg_quote( $name, '~' ), $shortcodes ) );
		$this->shortcode = $names === '' ? null : "~\[/?+(?:$names)(?![\w-])(" . sprintf( self::ATTRIBUTES, '\]' ) . ')\]~';
	}

	public function of( ?string $html ): string {
		$text = (string) $html;

		// Most titles and names are only text.
		if ( strpbrk( $text, '<[&' ) === false ) {
			return $text;
		}

		if ( $this->shortcode !== null && str_contains( $text, '[' ) ) {
			$text = preg_replace_callback( $this->shortcode, fn ( array $found ) => ' ' . self::shown_attributes( $found[1] ) . ' ', $text ) ?? $text;
		}

		if ( str_contains( $text, '<' ) ) {
			$fields = self::block_fields( $text );
			$text   = preg_replace( array_keys( $this->rules ), array_values( $this->rules ), $text ) ?? wp_strip_all_tags( $text );
			$text   = $fields === '' ? $text : "$text $fields";
		}

		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	private static function shown_attributes( string $attributes ): string {
		preg_match_all( '~(?<![\w-])(?:' . self::SHOWN . ')\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~i', $attributes, $found );

		return implode( ' ', array_map( fn ( string $double, string $single ) => $double . $single, $found[1], $found[2] ) );
	}

	/**
	 * Advanced Custom Fields keeps what is entered into its blocks in the comment that marks the block.
	 */
	private static function block_fields( string $html ): string {
		if ( ! str_contains( $html, '<!-- wp:acf/' ) ) {
			return '';
		}

		preg_match_all( '~<!-- wp:acf/\S+ (\{.*?\}) /?-->~s', $html, $blocks );
		$texts = array();

		foreach ( $blocks[1] as $block ) {
			foreach ( (array) ( json_decode( $block, true )['data'] ?? array() ) as $name => $value ) {
				// "_heading" says which field "heading" is.
				if ( is_string( $value ) && ! is_numeric( $value ) && ! str_starts_with( (string) $name, '_' ) ) {
					$texts[] = wp_strip_all_tags( str_replace( '<', ' <', $value ) );
				}
			}
		}

		return implode( ' ', $texts );
	}
}
