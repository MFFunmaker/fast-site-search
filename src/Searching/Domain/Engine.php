<?php

namespace IkesFastSiteSearch\Searching\Domain;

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
	 * How much of its weight a product number has for a plain word. Somebody who types "bag" finds BAG-104 with it, but that
	 * may be a pad, so the bags come first. A product with a hundred variations has a hundred such numbers, and not even all
	 * of them together should count as much as one "bag" in a text. With a power of two the browser calculates exactly the same.
	 */
	private const float PLAIN_WORD_IN_CODE = 1 / 4096;

	/**
	 * @param array<string, float> $weights        By field name, or "meta:*", "taxonomy:*" and "*" for all others. A field
	 *     with weight 0, or without one, is not searched.
	 * @param Synonyms             $synonyms
	 * @param list<string>         $optional_words Such as "the" and "of". They count when a post has them, but a post can
	 *     do without.
	 * @param list<string>         $code_fields    Those with product numbers.
	 * @param bool                 $corrects       Whether it looks for similar words when the site doesn't have one.
	 */
	public function __construct(
		private array $weights,
		public Synonyms $synonyms,
		private array $optional_words = array(),
		private array $code_fields = array(),
		public bool $corrects = true,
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
		return $this->weight( $occurrence->field ) * self::amount( $occurrence );
	}

	/**
	 * How much of the field's weight counts for a plain word, from 0 to 1.
	 */
	public function share_of_plain_word( string $field ): float {
		return in_array( $field, $this->code_fields, true ) ? self::PLAIN_WORD_IN_CODE : 1.0;
	}

	/**
	 * The same engine, as it values plain words.
	 */
	public function for_plain_words(): self {
		return $this->with_weights( array_combine( $this->code_fields, array_map( fn ( string $field ) => $this->weight( $field ) * $this->share_of_plain_word( $field ), $this->code_fields ) ) );
	}

	/**
	 * How much a long field is held against its post (BM25F b_f parameter).
	 */
	public function length_correction( string $field ): float {
		return self::LENGTH_CORRECTIONS[ $field ] ?? self::LENGTH_CORRECTION;
	}

	/**
	 * How much of a word there is in a field, corrected for the field's length. This is all of an occurrence's worth that
	 * doesn't depend on what the field is worth.
	 */
	public static function amount( Occurrence $occurrence ): float {
		$correction = self::LENGTH_CORRECTIONS[ $occurrence->field ] ?? self::LENGTH_CORRECTION;

		return $occurrence->frequency / ( 1 - $correction + $correction * $occurrence->length / max( 1.0, $occurrence->average_length ) );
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
		return new self( array_combine( $fields, array_map( $this->weight( ... ), $fields ) ), $this->synonyms, $this->optional_words, $this->code_fields, $this->corrects );
	}

	/**
	 * The same engine, but of one group of fields, such as "meta", it searches only some.
	 *
	 * @param list<string> $fields With the name of the group in front.
	 */
	public function only_of_group( string $group, array $fields ): self {
		$of_group = array_filter( array_keys( $this->weights ), fn ( string $field ) => str_starts_with( $field, "$group:" ) );

		return $this->with_weights( array_combine( $fields, array_map( $this->weight( ... ), $fields ) ) + array_fill_keys( array( $group . ':' . self::ANY, ...$of_group ), 0.0 ) );
	}

	/**
	 * The same engine, but one field is worth something else.
	 */
	public function with( string $field, float $weight ): self {
		return $this->with_weights( array( $field => $weight ) );
	}

	/**
	 * The same engine, with several field weights overridden at once.
	 *
	 * @param array<string, float> $weights
	 */
	public function with_weights( array $weights ): self {
		return new self( $weights + $this->weights, $this->synonyms, $this->optional_words, $this->code_fields, $this->corrects );
	}

	/**
	 * What a field is worth, by its own name or as one of a group.
	 */
	public function weight( string $field ): float {
		$group = strstr( $field, ':', true );

		return (float) ( $this->weights[ $field ] ?? ( $group !== false ? $this->weights[ $group . ':' . self::ANY ] ?? null : null ) ?? $this->weights[ self::ANY ] ?? 0 );
	}

	/**
	 * Deterministic compact fingerprint of all that an engine is made of, for cache keying without serializing objects.
	 */
	public function signature(): string {
		$weights = $this->weights;
		ksort( $weights, SORT_STRING );
		$weight_parts = array();

		foreach ( $weights as $field => $weight ) {
			$weight_parts[] = $field . ':' . $weight;
		}

		return md5( implode( '|', $weight_parts ) . "\0" . $this->synonyms->signature() . "\0" . implode( ',', $this->optional_words ) . "\0" . implode( "\0", $this->code_fields ) . "\0" . (int) $this->corrects );
	}
}
