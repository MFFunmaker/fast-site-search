<?php

namespace Tests\Fakes;

use Closure;
use IkesFastSiteSearch\Language\Domain\Analysis;
use IkesFastSiteSearch\Searching\Domain\Dictionary;
use IkesFastSiteSearch\Searching\Domain\Eligibility;
use IkesFastSiteSearch\Searching\Domain\Engine;
use IkesFastSiteSearch\Searching\Domain\KnownTerm;
use IkesFastSiteSearch\Searching\Domain\Occurrence;
use IkesFastSiteSearch\Searching\Domain\Occurrences;

/**
 * The index of a few posts, in memory.
 */
final class SmallLibrary implements Dictionary, Occurrences {

	/** @var array<string, KnownTerm> */
	private array $terms = array();

	/** @var array<string, array<int, int>> Lists as Occurrences gives them, by term. */
	private array $occurrences = array();

	/** @var list<Occurrence> By code. */
	private array $meanings = array();

	/** @var list<string> Every beginning that was asked for. */
	public array $beginnings = array();

	/**
	 * @param array<int, array<string, string>|string> $posts Text by post and field, or only the content. "type" and
	 *     "status" are not fields.
	 */
	public function __construct( private readonly array $posts, private readonly Analysis $analysis ) {
		$counts  = array();
		$lengths = array();

		foreach ( $posts as $post_id => $post ) {
			foreach ( array_diff_key( is_string( $post ) ? array( 'content' => $post ) : $post, array( 'type' => 1, 'status' => 1 ) ) as $field => $text ) {
				$counts[ $post_id ][ $field ] = $analysis->tokenizer->count( $text );
				$lengths[ $field ][]          = $counts[ $post_id ][ $field ]->length;
			}
		}

		ksort( $counts );
		$with = array();

		foreach ( $counts as $post_id => $fields ) {
			foreach ( $fields as $field => $found ) {
				foreach ( $found->counts as $term => $frequency ) {
					$this->occurrences[ "t$term" ][] = $post_id;
					$this->occurrences[ "t$term" ][] = count( $this->meanings );
					$this->meanings[]                = new Occurrence( $posts[ $post_id ]['type'] ?? 'post', $posts[ $post_id ]['status'] ?? 'publish', $field, $frequency, $found->length, array_sum( $lengths[ $field ] ) / count( $lengths[ $field ] ) );
					$with[ "t$term" ][ $post_id ]    = true;
				}
			}
		}

		foreach ( $with as $key => $of_term ) {
			$term                = substr( $key, 1 );
			$this->terms[ $key ] = new KnownTerm( $term, $analysis->stemmer->stem( $term ), count( $of_term ) );
		}
	}

	public function posts(): int {
		return count( $this->posts );
	}

	public function prefetch( array $stems, array $beginnings ): void {}

	public function with_stems( array $stems ): array {
		return $this->where( fn ( KnownTerm $term ) => in_array( $term->stem, $stems, true ) );
	}

	public function starting_with( string $beginning ): array {
		$this->beginnings[] = $beginning;

		return $this->where( fn ( KnownTerm $term ) => str_starts_with( $term->text, $beginning ) );
	}

	/**
	 * All of them. Whoever asks has to compare them, as with the real index.
	 */
	public function near( string $term, int $edits ): array {
		return array_values( $this->terms );
	}

	/**
	 * Very small ones. So every test also shows whether what is found in the parts is put together well.
	 */
	public function parts( array $terms, int $most ): array {
		$post_ids = array_keys( $this->posts );
		$parts    = array();
		$first    = 0;
		sort( $post_ids );

		foreach ( array_chunk( $post_ids, 2 ) as $some ) {
			$parts[] = array( $first, max( $some ) );
			$first   = max( $some ) + 1;
		}

		$parts[] = array( $first, PHP_INT_MAX );

		return $parts;
	}

	public function load( array $terms, ?array $only = null, int $first = 0, int $last = PHP_INT_MAX ): void {}

	public function of( array $terms, ?array $only = null, int $first = 0, int $last = PHP_INT_MAX ): iterable {
		foreach ( $terms as $term ) {
			$pairs = array_filter( array_chunk( $this->occurrences[ "t$term" ] ?? array(), 2 ), fn ( array $pair ) => $pair[0] >= $first && $pair[0] <= $last );

			// In two lists, because the real index gives many.
			foreach ( array_chunk( $pairs, max( 1, intdiv( count( $pairs ), 2 ) ) ) as $some ) {
				$post_id = $some[0][0] - 1;
				$steps   = array();
				$codes   = array();

				foreach ( $some as $i => [ $of_pair, $code ] ) {
					$steps[ $i + 1 ] = $of_pair - ( $some[ $i - 1 ][0] ?? $post_id );
					$codes[ $i + 1 ] = $code;
				}

				yield $term => array( $post_id, $steps, null, $codes );
			}
		}
	}

	public function evaluate_codes( array $codes, Engine $engine, Eligibility $eligibility ): array {
		$out = array();

		foreach ( $codes as $code ) {
			$occurrence   = $this->meanings[ $code ];
			$out[ $code ] = $eligibility->allows( $occurrence->type, $occurrence->status ) ? $engine->value( $occurrence ) : 0.0;
		}

		return $out;
	}

	public function count_posts( array $terms ): int {
		$posts = array();

		foreach ( $this->of( $terms ) as [ $post_id, $steps ] ) {
			foreach ( $steps as $step ) {
				$post_id          += $step;
				$posts[ $post_id ] = true;
			}
		}

		return count( $posts );
	}

	public function release(): void {}

	public function meaning( int $code ): Occurrence {
		return $this->meanings[ $code ];
	}

	/**
	 * @return list<KnownTerm>
	 */
	private function where( Closure $condition ): array {
		return array_values( array_filter( $this->terms, $condition ) );
	}
}
