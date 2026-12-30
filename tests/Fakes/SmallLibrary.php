<?php

namespace Tests\Fakes;

use Closure;
use FastSiteSearch\Language\Domain\Analysis;
use FastSiteSearch\Searching\Domain\Dictionary;
use FastSiteSearch\Searching\Domain\KnownTerm;
use FastSiteSearch\Searching\Domain\Occurrence;
use FastSiteSearch\Searching\Domain\Occurrences;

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

	public function load( array $terms, ?array $only = null ): void {}

	public function of( string $term, ?array $only = null ): iterable {
		$list = $this->occurrences[ "t$term" ] ?? array();

		// In two lists, because the real index gives many.
		foreach ( array_chunk( $list, max( 2, 2 * intdiv( count( $list ), 4 ) ) ) as $some ) {
			yield array_combine( range( 1, count( $some ) ), $some );
		}
	}

	public function release( array $terms = array() ): void {}

	public function load_summaries( array $terms ): void {}

	public function load_range( array $terms, int $min_post, int $max_post ): void {}

	public function blocks( string $term ): array {
		return array();
	}

	public function of_range( string $term, int $min_post, int $max_post ): iterable {
		$list = $this->occurrences[ "t$term" ] ?? array();

		if ( ! $list ) {
			return;
		}

		$count  = count( $list ) >> 1;
		$first  = $list[0];
		$prev   = $first;
		$values = array();
		$codes  = array();

		for ( $i = 0, $end = count( $list ); $i < $end; $i += 2 ) {
			$values[] = $list[ $i ] - $prev;
			$prev     = $list[ $i ];
			$codes[]  = $list[ $i + 1 ];
		}

		$combined = array_merge( $values, $codes );

		yield array( $first, $count, array_combine( range( 1, count( $combined ) ), $combined ) );
	}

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
