<?php

namespace FastSiteSearch\Searching\Domain;

use InvalidArgumentException;

/**
 * How a site wants its search to work.
 */
final readonly class Engine {

	/** Stands for every field without a weight of its own: all of them, or after "meta:" and "taxonomy:" those. */
	private const string ANY = '*';

	/**
	 * How much a long field is held against its post, from 0 to 1. For text this is the usual value. A long title says
	 * less about how much the post is about a word, and half as much ranked best over four collections of judged searches.
	 */
	private const float LENGTH_CORRECTION = 0.5;

	private const array LENGTH_CORRECTIONS = array(
		'content' => 0.75,
		'excerpt' => 0.75,
	);

	/**
	 * @param array<string, float> $weights        By field name, or "meta:*", "taxonomy:*" and "*" for all others. A field
	 *     with weight 0, or without one, is not searched.
	 * @param Synonyms             $synonyms
	 * @param list<string>         $optional_words Such as "the" and "of". They count when a post has them, but a post can
	 *     do without.
	 */
	public function __construct(
		private array $weights,
		public Synonyms $synonyms,
		private array $optional_words = array(),
	) {
		foreach ( $weights as $weight ) {
			if ( ! is_finite( $weight ) || $weight < 0 ) {
				throw new InvalidArgumentException( 'The weight of a field has to be 0 or more.' );
			}
		}
	}

	/**
	 * What an occurrence is worth, before many of them count for less and less.
	 */
	public function value( Occurrence $occurrence ): float {
		$correction = self::LENGTH_CORRECTIONS[ $occurrence->field ] ?? self::LENGTH_CORRECTION;

		return $this->weight( $occurrence->field ) * $occurrence->frequency / ( 1 - $correction + $correction * $occurrence->length / $occurrence->average_length );
	}

	public function is_optional( string $word ): bool {
		return in_array( $word, $this->optional_words, true );
	}

	/**
	 * The same engine, but it searches only some of the fields.
	 *
	 * @param list<string> $fields
	 */
	public function only( array $fields ): self {
		return new self( array_combine( $fields, array_map( $this->weight( ... ), $fields ) ), $this->synonyms, $this->optional_words );
	}

	private function weight( string $field ): float {
		$group = strstr( $field, ':', true );

		return (float) ( $this->weights[ $field ] ?? $this->weights[ $group . ':' . self::ANY ] ?? $this->weights[ self::ANY ] ?? 0 );
	}
}
