<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Application\Contracts\Field;
use WP_Block_Type_Registry;

/**
 * Gets from the fields of posts the words that a visitor sees who is not logged in.
 *
 * Nearly always all of them are stored in the post. Only where a block or shortcode decides what is seen, it has to be
 * printed, and only a process in the background can do that as for a visitor. Any other one takes what everybody surely
 * sees, and leaves the rest to the background.
 */
final readonly class ShownText {

	/** The fields that have blocks and shortcodes. Custom fields may come from visitors, who must not run any. */
	private const array PRINTED = array(
		Field::CONTENT => true,
		Field::EXCERPT => true,
	);

	/** So many posts are prepared for printing at once. */
	private const int AT_ONCE = 20;

	/** Bytes of printed text. If the index had more words of a post, PHP might not have the memory to take them out again. */
	private const int MOST_BYTES = 1_000_000;

	/** Settings of blocks that keep nobody from seeing them. */
	private const array HARMLESS = array(
		'align'             => true,
		'alt'               => true,
		'aspectRatio'       => true,
		'backgroundColor'   => true,
		'borderColor'       => true,
		'categories'        => true,
		'columns'           => true,
		'dimRatio'          => true,
		'dropCap'           => true,
		'fontFamily'        => true,
		'fontSize'          => true,
		'gradient'          => true,
		'height'            => true,
		'id'                => true,
		'isStackedOnMobile' => true,
		'layout'            => true,
		'level'             => true,
		'linkDestination'   => true,
		'linkTo'            => true,
		'mediaId'           => true,
		'mediaLink'         => true,
		'mediaType'         => true,
		'metadata'          => true,
		'minHeight'         => true,
		'name'              => true,
		'ordered'           => true,
		'overlayColor'      => true,
		'patternName'       => true,
		'sizeSlug'          => true,
		'style'             => true,
		'tagName'           => true,
		'textAlign'         => true,
		'textColor'         => true,
		'url'               => true,
		'verticalAlignment' => true,
		'width'             => true,
	);

	private PostText $stored;

	private PostText $printed;

	/**
	 * @param PostPrinter|null $printer      Null when this process can't print posts as a visitor sees them.
	 * @param bool             $hides_blocks Whether a plugin of the site can hide any block from visitors.
	 */
	public function __construct(
		private PrintedNames $names,
		private ?PostPrinter $printer,
		private bool $hides_blocks,
	) {
		$this->stored = new PostText( array_keys( $GLOBALS['shortcode_tags'] ?? array() ) );
		// What still is in brackets after that, visitors see in brackets.
		$this->printed = new PostText( array() );
	}

	/**
	 * @param array<int, array<string, scalar>> $posts HTML or plain text by post ID and field name.
	 *
	 * @return iterable<int, array{array<string, string>, bool}> By post ID: plain text by field name, and whether that is all
	 *     of it.
	 */
	public function of( array $posts ): iterable {
		$unfinished = array_filter( array_map( $this->with_more( ... ), $posts ) );
		$chunks     = array_chunk( array_keys( $unfinished ), self::AT_ONCE );

		try {
			foreach ( $posts as $post_id => $fields ) {
				$html = $unfinished[ $post_id ] ?? array();

				if ( $this->printer && $html && $post_id === ( $chunks[0][0] ?? null ) ) {
					$this->printer->prepare( array_shift( $chunks ) );
				}

				$printed = $html ? $this->printer?->print( $post_id, $html ) : null;

				foreach ( $fields as $name => $value ) {
					$fields[ $name ] = isset( $html[ $name ] ) ? $this->text( $html[ $name ], $printed[ $name ] ?? null ) : $this->stored->of( (string) $value );
				}

				yield $post_id => array( $fields, $this->printer !== null || ! $html );

				// A very long text could still have ended PHP while somebody cut it into words.
				$this->printer?->went_well();
			}
		} finally {
			// Who reads the posts may stop at any of them.
			$this->printer?->finish();
		}
	}

	/**
	 * @param array<string, scalar> $fields
	 *
	 * @return array<string, string> Those with more text than what is stored in them.
	 */
	private function with_more( array $fields ): array {
		return array_filter(
			array_map( strval( ... ), array_intersect_key( $fields, self::PRINTED ) ),
			fn ( string $html ) => $this->names->are_in( $html )
				|| ( $this->hides_blocks && str_contains( $html, '<!-- wp:' ) )
				|| ( ! $this->printer && $this->names->are_missing_in( $html ) )
		);
	}

	/**
	 * @param string      $html    As it is stored.
	 * @param string|null $printed The same, printed. Null when that is not possible.
	 */
	private function text( string $html, ?string $printed ): string {
		$text = $this->printed->of( $printed );

		if ( $printed !== null && strlen( $text ) <= self::MOST_BYTES ) {
			return $text;
		}

		// What is stored may come after all that a shortcode prints.
		return mb_strcut( $text, 0, self::MOST_BYTES ) . ' ' . $this->stored->of( $this->surely_seen( $html ) );
	}

	/**
	 * Leaves out what a block or shortcode may keep from visitors.
	 */
	private function surely_seen( string $html ): string {
		preg_match_all( '~\[/([^\s\[\]<>&/="\']+)\]~', $html, $closed );
		$names = array_diff( array_unique( $closed[1] ), PrintedNames::STORED );

		// The process that can print posts knows all shortcodes, and any others are only text.
		if ( $this->printer ) {
			$names = array_filter( $names, shortcode_exists( ... ) );
		}

		if ( str_contains( $html, '<!-- wp:' ) ) {
			$html = $this->surely_seen_in( parse_blocks( $html ), $names );
		}

		// Strip enclosing shortcodes completely (including attributes) so hidden attributes cannot leak before background printing.
		$html = $names
			? (string) preg_replace_callback( '/' . get_shortcode_regex( $names ) . '/s', fn ( array $found ) => $found[1] . $found[6] === '[]' ? $found[0] : ' ', $html )
			: $html;

		// One without an end may keep its settings from visitors as well. Without "=" it is more likely a remark in brackets.
		return (string) preg_replace_callback(
			'~\[([^\s\[\]<>&/="\']++)\s(?:"[^"]*+"|\'[^\']*+\'|[^\]"\'])*+\]~',
			fn ( array $found ) => in_array( $found[1], PrintedNames::STORED, true ) || ! str_contains( $found[0], '=' ) ? $found[0] : ' ',
			$html
		);
	}

	/**
	 * @param array<array<string, mixed>> $blocks As parse_blocks() gives them.
	 * @param array<string>               $names  Of the shortcodes that may hide what is between their tags.
	 */
	private function surely_seen_in( array $blocks, array $names ): string {
		$html = '';

		foreach ( $blocks as $block ) {
			$name     = (string) $block['blockName'];
			$settings = (array) $block['attrs'];
			$all      = $settings + (array) ( $settings['metadata'] ?? array() );
			// What stands between two blocks has no name.
			$is_of_a_plugin = $name !== '' && ! PrintedNames::is_stored( $name );

			if ( isset( $all['bindings'] ) || isset( $all['blockVisibility'] ) || ( $this->hides_blocks && ( $is_of_a_plugin || array_diff_key( $all, self::HARMLESS ) ) ) ) {
				$html .= self::tags_in( $block, $names );
				continue;
			}

			$type = WP_Block_Type_Registry::get_instance()->get_registered( $name );

			// Such a block may show what is inside of it to some visitors only. Some plugins don't tell the admin that they have one.
			if ( $is_of_a_plugin && ( $type ? $type->is_dynamic() : is_admin() ) ) {
				$html .= self::tags_in( $block, $names );
				continue;
			}

			foreach ( $block['innerContent'] as $part ) {
				$html .= $part ?? $this->surely_seen_in( array( array_shift( $block['innerBlocks'] ) ), $names );
			}
		}

		return $html;
	}

	/**
	 * What stays of a block that is left out: a shortcode may start in it, end in another one, and hide all that is between.
	 *
	 * @param array<string, mixed> $block
	 * @param array<string>        $names Of these shortcodes.
	 */
	private static function tags_in( array $block, array $names ): string {
		preg_match_all( '~\[/?([^\s\[\]<>&/="\']+)~', serialize_block( $block ), $tags );

		return implode( array_map( fn ( string $tag ) => "$tag]", array_intersect_key( $tags[0], array_intersect( $tags[1], $names ) ) ) );
	}
}
