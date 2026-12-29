<?php

use FastSiteSearch\Language\Domain\AccentFolder;
use FastSiteSearch\Language\Domain\EnglishStemmer;
use FastSiteSearch\Language\Domain\Tokenizer;
use FastSiteSearch\Searching\Application\PlanSearch;
use FastSiteSearch\Searching\Domain\Clause;
use FastSiteSearch\Searching\Domain\Dictionary;
use FastSiteSearch\Searching\Domain\Engine;
use FastSiteSearch\Searching\Domain\KnownTerm;
use FastSiteSearch\Searching\Domain\Plan;
use FastSiteSearch\Searching\Domain\Spelling;

/**
 * A dictionary of a site with 100 posts.
 */
final class SmallDictionary implements Dictionary {

	/** @var list<KnownTerm> */
	private array $terms = array();

	/**
	 * @param array<string, int> $posts       In how many posts each term is.
	 * @param bool               $is_together Whether some post has all the words that are asked for.
	 */
	public function __construct( array $posts, private readonly bool $is_together = true ) {
		foreach ( $posts as $text => $count ) {
			$this->terms[] = new KnownTerm( count( $this->terms ) + 1, (string) $text, ( new EnglishStemmer() )->stem( (string) $text ), $count );
		}
	}

	public function posts(): int {
		return 100;
	}

	public function with_stems( array $stems ): array {
		return $this->where( fn ( KnownTerm $term ) => in_array( $term->stem, $stems, true ) );
	}

	public function starting_with( string $beginning ): array {
		return $this->where( fn ( KnownTerm $term ) => str_starts_with( $term->text, $beginning ) );
	}

	public function resembling( string $term, int $edits ): array {
		return $this->terms;
	}

	public function has_post_with( array $clauses, Engine $engine, array $post_types ): bool {
		return $this->is_together;
	}

	public function text( int $id ): string {
		return $this->terms[ $id - 1 ]->text;
	}

	private function where( Closure $condition ): array {
		return array_values( array_filter( $this->terms, $condition ) );
	}
}

function plan( string $search, SmallDictionary $dictionary, array $synonyms = array() ): Plan {
	$accents = new class() implements AccentFolder {
		public function fold( string $text ): string {
			return $text;
		}
	};

	return ( new PlanSearch( new Tokenizer( $accents ), new EnglishStemmer(), $dictionary, new Spelling() ) )( $search, new Engine( array(), $synonyms ) );
}

/**
 * @param list<Clause> $clauses
 *
 * @return list<array<string, float>> Of each clause, the terms with their weights.
 */
function terms_of( array $clauses, SmallDictionary $dictionary ): array {
	return array_map(
		function ( Clause $clause ) use ( $dictionary ) {
			$terms = array();

			foreach ( $clause->term_ids_by_weight() as $weight => $ids ) {
				foreach ( $ids as $id ) {
					$terms[ $dictionary->text( $id ) ] = (float) $weight;
				}
			}

			ksort( $terms );
			return $terms;
		},
		$clauses
	);
}

it( 'looks for a word, its other forms and what it may be the beginning of', function () {
	$dictionary = new SmallDictionary( array( 'cabinet' => 5, 'cabinets' => 3, 'cabinetry' => 1, 'oak' => 4 ) );

	expect( terms_of( plan( 'cabinet', $dictionary )->clauses, $dictionary ) )
		->toBe( array( array( 'cabinet' => 1.0, 'cabinetry' => 0.5, 'cabinets' => 0.8 ) ) );
} );

it( 'takes only the last word as unfinished', function () {
	$dictionary = new SmallDictionary( array( 'oak' => 4, 'oakley' => 2, 'cab' => 2, 'cabinet' => 5 ) );

	expect( terms_of( plan( 'oak cab', $dictionary )->clauses, $dictionary ) )
		->toBe( array( array( 'oak' => 1.0 ), array( 'cab' => 1.0, 'cabinet' => 0.5 ) ) );
} );

it( 'does not take a single letter as the beginning of every word with it', function () {
	$dictionary = new SmallDictionary( array( 'c' => 1, 'cabinet' => 5 ) );

	expect( terms_of( plan( 'c', $dictionary )->clauses, $dictionary ) )->toBe( array( array( 'c' => 1.0 ) ) );
} );

it( 'corrects only a word that the site does not use', function () {
	$dictionary = new SmallDictionary( array( 'walnut' => 5, 'walnot' => 1 ) );

	expect( terms_of( plan( 'wallnut', $dictionary )->clauses, $dictionary ) )->toBe( array( array( 'walnut' => 0.5 ) ) )
		->and( terms_of( plan( 'walnot', $dictionary )->clauses, $dictionary ) )->toBe( array( array( 'walnot' => 1.0 ) ) );
} );

it( 'finds a hyphenated word however it is written', function () {
	$dictionary = new SmallDictionary( array( 'wi' => 2, 'fi' => 2, 'wifi' => 7 ) );

	expect( terms_of( plan( 'wi-fi', $dictionary )->clauses, $dictionary ) )
		->toBe( array( array( 'wi' => 1.0, 'wifi' => 1.0 ), array( 'fi' => 1.0, 'wifi' => 1.0 ) ) );
} );

it( 'looks for synonyms too, also of a word that the site does not use', function () {
	$dictionary = new SmallDictionary( array( 'cabinet' => 5 ) );

	expect( terms_of( plan( 'cupboard', $dictionary, array( 'cupboard' => array( 'cabinet' ) ) )->clauses, $dictionary ) )
		->toBe( array( array( 'cabinet' => 0.8 ) ) );
} );

it( 'does not need common words, but counts them', function () {
	$dictionary = new SmallDictionary( array( 'the' => 90, 'oak' => 4 ) );
	$plan       = plan( 'the oak', $dictionary );

	expect( terms_of( $plan->clauses, $dictionary ) )->toBe( array( array( 'oak' => 1.0 ) ) )
		->and( terms_of( $plan->extras, $dictionary ) )->toBe( array( array( 'the' => 1.0 ) ) );
} );

it( 'needs a common word when there is no other', function () {
	$dictionary = new SmallDictionary( array( 'the' => 90 ) );
	$plan       = plan( 'the', $dictionary );

	expect( terms_of( $plan->clauses, $dictionary ) )->toBe( array( array( 'the' => 1.0 ) ) )->and( $plan->extras )->toBe( array() );
} );

it( 'asks for all words if a post has them all', function ( string $search, bool $is_together, bool $needs_all ) {
	$dictionary = new SmallDictionary( array( 'oak' => 4, 'cabinet' => 5 ), $is_together );

	expect( plan( $search, $dictionary )->needs_all )->toBe( $needs_all );
} )->with( array(
	'one word'                 => array( 'oak', false, true ),
	'together in a post'       => array( 'oak cabinet', true, true ),
	'never together'           => array( 'oak cabinet', false, false ),
	'a word that is nowhere'   => array( 'oak qqqqqqqq cabinet', true, false ),
) );

it( 'has nothing to look for when no word is known', function ( string $search ) {
	expect( plan( $search, new SmallDictionary( array( 'oak' => 4 ) ) )->clauses )->toBe( array() );
} )->with( array( 'qqqqqqqq', '???', '', '1917' ) );

it( 'looks for ten words at most', function () {
	$words = array_combine( array_map( fn ( int $i ) => 'word' . chr( 97 + $i ), range( 0, 14 ) ), array_fill( 0, 15, 3 ) );

	expect( plan( implode( ' ', array_keys( $words ) ), new SmallDictionary( $words ) )->clauses )->toHaveCount( 10 );
} );

it( 'values a rare word more than a common one', function () {
	$dictionary = new SmallDictionary( array( 'oak' => 2, 'cabinet' => 40, 'the' => 100 ) );
	$rarity     = fn ( string $word ) => ( $plan = plan( $word, $dictionary ) )->rarity( $plan->clauses[0] );

	expect( $rarity( 'oak' ) )->toBeGreaterThan( $rarity( 'cabinet' ) )
		->and( $rarity( 'cabinet' ) )->toBeGreaterThan( $rarity( 'the' ) )
		->and( $rarity( 'the' ) )->toBeGreaterThan( 0 );
} );
