<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Domain\DamagedIndex;

/**
 * Numbers for the most used words of a site, so that what the index has of a post doesn't need to spell them out.
 *
 * They are taken from the first posts of a new index, and stay as they are until there is another one. Nothing looks for words
 * here. A word that isn't among them is spelled out, so it doesn't matter when the site writes about other things later.
 */
final readonly class CommonWords {

	/** With twice as many, the index would be one percent smaller. */
	public const int MOST = 8_192;

	/** A word that only a few posts have is none of them. Spelling it out costs less, and it may be a secret of these posts. */
	public const int LEAST_POSTS = 5;

	/**
	 * @param list<string>           $words   The most common one first.
	 * @param array<int|string, int> $numbers
	 */
	private function __construct(
		private array $words,
		private array $numbers,
	) {}

	/**
	 * @param list<string> $words The most common one first.
	 */
	public static function of( array $words ): self {
		return new self( $words, array_flip( $words ) );
	}

	public static function from( string $packed ): self {
		$words = $packed === '' ? '' : Deflated::unpack( $packed, 4_000_000 );

		return self::of( $words === '' ? array() : explode( "\n", $words ) );
	}

	public function is_empty(): bool {
		return $this->words === array();
	}

	public function packed(): string {
		return Deflated::pack( implode( "\n", $this->words ) );
	}

	public function number( int|string $word ): ?int {
		return $this->numbers[ $word ] ?? null;
	}

	public function word( int $number ): string {
		return $this->words[ $number ] ?? throw new DamagedIndex( 'A part of the index is damaged.' );
	}
}
