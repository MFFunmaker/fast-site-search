<?php

namespace IkesFastSiteSearch\Shared\Infrastructure;

/**
 * Tags that don't separate words: "<b>H</b>ello" is one word, but two table cells are not.
 */
final readonly class InlineTags {

	public const string NAMES = 'a|abbr|acronym|b|bdi|bdo|big|cite|code|data|del|dfn|em|font|i|ins|kbd|mark|q|s|samp|small|span|strike|strong|sub|sup|time|tt|u|var|wbr';

	/**
	 * Up to the end of a tag, or of a shortcode with "[]". An end inside quotes is not one. Where another one begins, this one has
	 * no end: if PHP had to look through the rest of the text for it each time, a long one could keep it busy for minutes.
	 */
	public const string ATTRIBUTES = '(?:[^"\'%1$s]++|"[^"]*+"|\'[^\']*+\'|["\'])*+';

	/**
	 * @return string HTML without these tags, where each of the others stands between two words.
	 */
	public static function taken_out( string $html ): string {
		return preg_replace( self::pattern(), '', $html ) ?? $html;
	}

	public static function pattern(): string {
		return '~</?+(?:' . self::NAMES . ')(?![\w:-])' . sprintf( self::ATTRIBUTES, '<>' ) . '>~i';
	}
}
