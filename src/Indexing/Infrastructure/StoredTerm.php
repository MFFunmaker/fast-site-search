<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Domain\DamagedIndex;

/**
 * What the index has of a term. It may also be only the stem of other terms, and then no post has it.
 */
final readonly class StoredTerm {

	/**
	 * @param int          $posts    In how many posts it is.
	 * @param int          $id       The number of its blocks when it has many postings (see Blocks), or 0.
	 * @param string       $postings All of them otherwise, in eight bytes each. See PackedEntry.
	 * @param list<string> $forms    All terms that have this one as their stem, and often that is one of them. They are written
	 *     as form() does it.
	 */
	public function __construct(
		public int $posts = 0,
		public int $id = 0,
		public string $postings = '',
		public array $forms = array(),
	) {}

	/**
	 * Writes a term by what is different from its stem: "flies" is "0es" when the stem is "fli", and "fly" is "1y".
	 */
	public static function form( string $term, string $stem ): string {
		$same = strspn( $term ^ $stem, "\0" );

		// Terms have up to 64 letters, which can have four bytes each. Fewer are ever taken away from a stem, but a stemmer may do anything.
		return strlen( $stem ) - $same < 64 ? chr( 48 + strlen( $stem ) - $same ) . substr( $term, $same ) : "\x7F$term";
	}

	public static function from_form( string $form, string $stem ): string {
		if ( $form === '' ) {
			throw new DamagedIndex( 'A part of the index is damaged.' );
		}

		if ( $form[0] === "\x7F" ) {
			return substr( $form, 1 );
		}

		$drop = ord( $form[0] ) - 48;

		if ( $drop < 0 || $drop >= 64 || $drop > strlen( $stem ) ) {
			throw new DamagedIndex( 'A part of the index is damaged.' );
		}

		return substr( $stem, 0, strlen( $stem ) - $drop ) . substr( $form, 1 );
	}

	/**
	 * @param list<string> $forms
	 */
	public function with_forms( array $forms ): self {
		return new self( $this->posts, $this->id, $this->postings, $forms );
	}
}
