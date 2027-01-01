<?php

namespace IkesFastSiteSearch\Searching\Domain;

use InvalidArgumentException;

/**
 * How the owner of a site has set its search. It remembers only what they changed, so everything else follows when
 * better values are found.
 */
final readonly class Tuning {

	/** The most that a field can be worth. */
	public const int MOST = 10;

	/**
	 * What fields are worth on a site whose owner has changed nothing. Only the title's weight comes from measurements: 5
	 * ranked best over four collections of judged searches, which had no other fields.
	 */
	private const array WEIGHTS = array(
		'title'      => 5.0,
		'meta:_sku'  => 5.0,
		'taxonomy:*' => 3.0,
		'excerpt'    => 2.0,
		'meta:*'     => 1.0,
		'content'    => 1.0,
		'author'     => 1.0,
		'*'          => 1.0,
	);

	/** @var array<string, float> What the owner has changed, by field. */
	public array $changed_weights;

	/** @var list<list<string>> Sets of words that mean the same, as the owner wrote them. */
	public array $synonyms;

	/** @var list<Rule> What visitors don't find. */
	public array $rules;

	/** @var array<string, float> What fields are worth as long as the owner hasn't changed it. */
	private array $usual;

	/**
	 * @param array<string, float|int> $weights  By field, from 0, which leaves it out, to MOST.
	 * @param array<array<string>>     $synonyms Sets of words that mean the same. A word alone in its set means nothing.
	 * @param array<string, float>     $usual    What the fields are worth that other plugins add, as long as the owner hasn't
	 *     changed it.
	 * @param list<Rule>               $rules    What visitors don't find.
	 */
	public function __construct( array $weights = array(), array $synonyms = array(), array $usual = array(), array $rules = array() ) {
		$this->usual = self::WEIGHTS + array_map( self::normalize_usual( ... ), $usual );
		$this->rules = $rules;
		$normalized  = array();

		foreach ( $weights as $field => $weight ) {
			if ( ! is_finite( $weight ) || $weight < 0 || $weight > self::MOST ) {
				throw new InvalidArgumentException( 'The weight of a field has to be from 0 to ' . (int) self::MOST . '.' );
			}

			$normalized[ (string) $field ] = (float) $weight;
		}

		$untouched = new Engine( $this->usual, Synonyms::none() );
		$wildcards = array_filter( $normalized, fn ( string $field ) => $field === '*' || str_ends_with( $field, ':*' ), ARRAY_FILTER_USE_KEY );
		$baseline  = $wildcards ? new Engine( $wildcards + $this->usual, Synonyms::none() ) : $untouched;
		$changed   = array();

		foreach ( $normalized as $field => $weight ) {
			$reference = isset( $wildcards[ $field ] ) ? $untouched : $baseline;

			if ( $weight !== $reference->weight( $field ) ) {
				$changed[ $field ] = $weight;
			}
		}

		$this->changed_weights = $changed;
		$this->synonyms        = array_values( array_filter( array_map( self::words( ... ), $synonyms ), fn ( array $words ) => count( $words ) > 1 ) );
	}

	/**
	 * Applies changes while keeping saved weights for fields not mentioned here (e.g. from an inactive plugin).
	 *
	 * @param array<string, float|int> $weights
	 * @param array<array<string>>     $synonyms
	 * @param list<Rule>               $rules
	 */
	public function with( array $weights, array $synonyms, array $rules ): self {
		return new self( $weights + $this->changed_weights, $synonyms, $this->usual, $rules );
	}

	/**
	 * As it is on a site whose owner has changed nothing.
	 */
	public function untouched(): self {
		return new self( usual: $this->usual );
	}

	/**
	 * @return array<string, float> By field, and by "meta:*", "taxonomy:*" and "*" for all others.
	 */
	public function weights(): array {
		return $this->changed_weights + $this->usual;
	}

	/**
	 * @return array<int|string, list<string>> By word: what else to look for.
	 */
	public function others(): array {
		$others = array();

		foreach ( $this->synonyms as $words ) {
			foreach ( $words as $word ) {
				$others[ $word ] = array_values( array_unique( array( ...( $others[ $word ] ?? array() ), ...array_diff( $words, array( $word ) ) ) ) );
			}
		}

		return $others;
	}

	/**
	 * Clamps a default field weight to the valid range [0, MOST], keeping non-finite/negative values at 0.0.
	 */
	private static function normalize_usual( float $weight ): float {
		if ( ! is_finite( $weight ) || $weight <= 0.0 ) {
			return 0.0;
		}

		return min( (float) self::MOST, $weight );
	}

	/**
	 * @param array<string> $written
	 *
	 * @return list<string>
	 */
	private static function words( array $written ): array {
		return array_values( array_unique( array_filter( array_map( trim( ... ), $written ), fn ( string $word ) => $word !== '' ) ) );
	}
}
