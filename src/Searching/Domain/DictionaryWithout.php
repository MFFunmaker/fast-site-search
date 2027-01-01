<?php

namespace IkesFastSiteSearch\Searching\Domain;

/**
 * The same dictionary without some terms, as if no post had them.
 */
final readonly class DictionaryWithout implements Dictionary {

	/**
	 * @param array<int|string, mixed> $left_out Terms, as keys.
	 * @param bool                     $corrects Whether it also says which words are similar.
	 */
	public function __construct(
		private Dictionary $dictionary,
		private array $left_out,
		private bool $corrects,
	) {}

	public function posts(): int {
		return $this->dictionary->posts();
	}

	public function prefetch( array $stems, array $beginnings ): void {
		$this->dictionary->prefetch( $stems, $beginnings );
	}

	public function with_stems( array $stems ): array {
		return $this->others( $this->dictionary->with_stems( $stems ) );
	}

	public function starting_with( string $beginning ): array {
		return $this->others( $this->dictionary->starting_with( $beginning ) );
	}

	public function near( string $term, int $edits ): array {
		return $this->corrects ? $this->others( $this->dictionary->near( $term, $edits ) ) : array();
	}

	/**
	 * @param list<KnownTerm> $terms
	 *
	 * @return list<KnownTerm>
	 */
	private function others( array $terms ): array {
		return array_values( array_filter( $terms, fn ( KnownTerm $term ) => ! isset( $this->left_out[ $term->text ] ) ) );
	}
}
