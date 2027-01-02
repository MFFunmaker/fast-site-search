<?php

namespace IkesFastSiteSearch\Searching\Domain;

/**
 * Tells why a search has found a post: what speaks for it, whatever its fields are worth.
 */
final readonly class Findings {

	public function __construct(
		private Occurrences $occurrences,
	) {}

	/**
	 * With this and the rarity of each clause, posts can be ranked for other weights without the index: a clause counts by
	 * its best reading, and in a reading the nearest term that a searched field has decides how near it is.
	 *
	 * @param list<int> $post_ids Some of the posts in the ranking.
	 * @param Engine    $engine   With any weights.
	 *
	 * @return array<int, array<int, array<int, array<string, array<string, float>>>>> By post, clause, reading, closeness
	 *     of the terms and field: how much of them there is. Also in fields that are worth nothing now.
	 */
	public function evidence( Ranking $ranking, array $post_ids, Engine $engine ): array {
		if ( ! $post_ids || ! $ranking->clauses ) {
			return array_fill_keys( $post_ids, array() );
		}

		$evidence = array_fill_keys( $post_ids, array() );
		$this->occurrences->load( $ranking->terms(), $evidence );
		$amounts = array();

		foreach ( $ranking->clauses as $c => $clause ) {
			foreach ( $clause->readings as $r => $reading ) {
				$weights = $reading->weights();

				foreach ( $this->occurrences->of( array_map( strval( ... ), array_keys( $weights ) ), $evidence ) as $term => [ $post_id, $steps, $numbers, $codes ] ) {
					$is_plain = $reading->is_plain_word( (string) $term );

					foreach ( $steps as $i => $step ) {
						$post_id += $step;

						if ( ! isset( $evidence[ $post_id ] ) ) {
							continue;
						}

						$code = $codes[ $numbers === null ? $i : $numbers[ $i ] ];

						if ( ! isset( $amounts[ $code ] ) ) {
							$occurrence       = $this->occurrences->meaning( $code );
							$amounts[ $code ] = array( $occurrence->field, Engine::amount( $occurrence ) );
						}

						[ $field, $worth ] = $amounts[ $code ];
						$amount            = &$evidence[ $post_id ][ $c ][ $r ][ (string) $weights[ $term ] ][ $field ];
						$amount            = ( $amount ?? 0 ) + $worth * ( $is_plain ? $engine->share_of_plain_word( $field ) : 1 );
						unset( $amount );
					}
				}
			}
		}

		return $evidence;
	}

	/**
	 * Where posts have the words that were looked for instead of misspelled ones.
	 *
	 * @param list<int> $post_ids Some of the posts in the ranking.
	 * @param Engine    $engine   The one that found them. What it gives no weight doesn't count.
	 *
	 * @return array<int|string, array<int|string, array<string, array<int, true>>>> By misspelled word, by what may be meant,
	 *     the most likely first, and by field: the posts.
	 */
	public function corrections( Ranking $ranking, array $post_ids, Engine $engine ): array {
		// A word that a post can do without, such as "with", is not one that somebody has misspelled.
		$needed  = array_column( array_slice( $ranking->clauses, 0, $ranking->needed ), 'word' );
		$guesses = array_intersect_key( $ranking->corrections(), array_flip( $needed ) );
		$posts   = array_fill_keys( $post_ids, true );
		$found   = array();

		if ( ! $posts || ! $guesses ) {
			return array();
		}

		$this->occurrences->load( array_values( array_unique( array_merge( ...array_values( $guesses ) ) ) ), $posts );

		foreach ( $guesses as $word => $terms ) {
			foreach ( $this->occurrences->of( $terms, $posts ) as $term => [ $post_id, $steps, $numbers, $codes ] ) {
				foreach ( $steps as $i => $step ) {
					$post_id += $step;

					if ( isset( $posts[ $post_id ] ) ) {
						$field = $this->occurrences->meaning( $codes[ $numbers === null ? $i : $numbers[ $i ] ] )->field;

						if ( $engine->weight( $field ) > 0 ) {
							$found[ $word ][ $term ][ $field ][ $post_id ] = true;
						}
					}
				}
			}
		}

		return $found;
	}

	/**
	 * @param array<int, array<int, array<int, array<string, array<string, float>>>>> $evidence
	 *
	 * @return list<string> The names of all fields in it.
	 */
	public static function fields( array $evidence ): array {
		$fields = array();

		foreach ( $evidence as $clauses ) {
			foreach ( $clauses as $readings ) {
				foreach ( $readings as $terms ) {
					foreach ( $terms as $amounts ) {
						$fields += $amounts;
					}
				}
			}
		}

		return array_map( strval( ... ), array_keys( $fields ) );
	}
}
