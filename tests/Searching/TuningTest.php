<?php

/**
 * How an owner sets the search, and what they see of it before it is saved.
 */

use IkesFastSiteSearch\Searching\Application\Contracts\Preview;
use IkesFastSiteSearch\Searching\Application\CountPosts;
use IkesFastSiteSearch\Searching\Application\FindContenders;
use IkesFastSiteSearch\Searching\Application\PreviewSearch;
use IkesFastSiteSearch\Searching\Application\SearchPosts;
use IkesFastSiteSearch\Searching\Application\TuneSearch;
use IkesFastSiteSearch\Searching\Domain\Engine;
use IkesFastSiteSearch\Searching\Domain\PostsOfTypes;
use IkesFastSiteSearch\Searching\Domain\Rule;
use IkesFastSiteSearch\Searching\Domain\Tuning;
use IkesFastSiteSearch\Searching\Domain\Tunings;
use Tests\Fakes\SmallLibrary;

it( 'remembers only what the owner has changed', function () {
	$tuning = new Tuning( array( 'title' => 5, 'content' => 3, 'taxonomy:category' => 3.0, 'taxonomy:post_tag' => 0, 'meta:colour' => 1 ) );

	// So a better default reaches them later.
	expect( $tuning->changed_weights )->toBe( array( 'content' => 3.0, 'taxonomy:post_tag' => 0.0 ) )
		->and( $tuning->weights() )->toMatchArray( array( 'title' => 5.0, 'content' => 3.0, 'taxonomy:post_tag' => 0.0, 'taxonomy:*' => 3.0 ) );
} );

it( 'keeps an explicit field weight when its wildcard default was overridden', function () {
	$tuning = new Tuning( array( 'taxonomy:*' => 0, 'taxonomy:category' => 3 ) );
	$engine = new Engine( $tuning->weights(), \IkesFastSiteSearch\Searching\Domain\Synonyms::none() );

	expect( $engine->weight( 'taxonomy:category' ) )->toBe( 3.0 )
		->and( $engine->weight( 'taxonomy:post_tag' ) )->toBe( 0.0 );
} );

it( 'follows what a plugin says its fields are worth, until the owner has another opinion', function () {
	$tuning = new Tuning( array( 'barcodes' => 5, 'reviews' => 2, 'title' => 9 ), usual: array( 'barcodes' => 5.0, 'reviews' => 0.5, 'extras' => 50.0, 'title' => 1.0 ) );

	expect( $tuning->changed_weights )->toBe( array( 'reviews' => 2.0, 'title' => 9.0 ) )
		->and( $tuning->weights() )->toMatchArray( array( 'barcodes' => 5.0, 'reviews' => 2.0, 'title' => 9.0, '*' => 1.0 ) )
		// No field can be worth more than the page has room for, and nobody else says what a title is worth.
		->and( $tuning->weights()['extras'] )->toBe( 10.0 )
		->and( $tuning->untouched()->weights() )->toMatchArray( array( 'barcodes' => 5.0, 'reviews' => 0.5, 'title' => 5.0 ) )
		->and( $tuning->with( array( 'barcodes' => 5, 'reviews' => 0.5 ), array(), array() )->changed_weights )->toBe( array( 'title' => 9.0 ) );
} );

it( 'accepts only weights that its scale has', function ( float $weight ) {
	expect( fn () => new Tuning( array( 'title' => $weight ) ) )->toThrow( InvalidArgumentException::class );
} )->with( array( -1, 10.5, INF, NAN ) );

it( 'reads a rule about what is left out', function ( string $written, array $expected ) {
	$rule = Rule::of( $written );

	expect( array( $rule->kind, $rule->number, $rule->type ) )->toBe( $expected )->and( $rule->written )->toBe( $written );
} )->with( array(
	array( 'term:12', array( Rule::TERM, 12, '' ) ),
	array( 'older:2:post', array( Rule::OLDER, 2, 'post' ) ),
	array( 'older:10:my-type_2', array( Rule::OLDER, 10, 'my-type_2' ) ),
	array( 'below:34', array( Rule::BELOW, 34, '' ) ),
) );

it( 'takes nothing else for a rule, because rules end up in statements', function ( string $written ) {
	Rule::of( $written );
} )->throws( InvalidArgumentException::class )->with( array(
	'',
	'term',
	'term:',
	'term:0',
	'term:-1',
	'term:012',
	'term:1:post',
	"term:12\n",
	'term:9999999999999999999',
	'older:2',
	'older:0:post',
	'older:100:post',
	"older:2:post' OR '1'='1",
	'older:2:Post',
	'below:post',
	'page:34',
) );

it( 'has each rule once', function () {
	expect( array_column( Rule::all( array( 'term:12', 'below:3', 'term:12' ) ), 'written' ) )->toBe( array( 'term:12', 'below:3' ) );
} );

it( 'takes words that mean the same in every direction', function () {
	$tuning = new Tuning( synonyms: array( array( ' sofa', 'couch ', 'settee' ), array( 'couch', 'daybed' ), array( '410', 'gauge' ), array( 'alone', '', 'alone' ), array() ) );

	expect( $tuning->synonyms )->toBe( array( array( 'sofa', 'couch', 'settee' ), array( 'couch', 'daybed' ), array( '410', 'gauge' ) ) )
		->and( $tuning->others() )->toBe(
			array(
				'sofa'   => array( 'couch', 'settee' ),
				'couch'  => array( 'sofa', 'settee', 'daybed' ),
				'settee' => array( 'sofa', 'couch' ),
				'daybed' => array( 'couch' ),
				410      => array( 'gauge' ),
				'gauge'  => array( '410' ),
			)
		);
} );

it( 'saves all of it or nothing', function () {
	$tunings = new class() implements Tunings {
		public ?Tuning $saved = null;

		public function current(): Tuning {
			return $this->saved ?? new Tuning();
		}

		public function save( Tuning $tuning ): void {
			$this->saved = $tuning;
		}
	};
	$tune    = new TuneSearch( $tunings, analysis()->tokenizer );

	expect( $tune( new Tuning( array( 'title' => 9 ), array( array( 'sofa', 'day bed', '!' ), array( 'bench', 'day bed' ) ) ) ) )->toBe( array( 'day bed', '!' ) )
		->and( $tunings->saved )->toBeNull();

	$tuning = new Tuning( array( 'title' => 9 ), array( array( 'wireless', 'Wi-Fi' ) ) );
	expect( $tune( $tuning ) )->toBe( array() )->and( $tunings->saved )->toBe( $tuning );
} );

/**
 * What an owner sees who tries an engine on a site where visitors have another one.
 *
 * @param list<string> $allowed Post types that could be found with it.
 * @param list<string> $found   Those that are found now.
 * @param list<string> $fields  Those that may be worth something else next.
 */
function preview( string $search, array $posts, Engine $tried, ?Engine $current = null, array $allowed = array( 'post', 'page' ), array $found = array( 'post', 'page' ), int $count = 8, ?array $fields = null ): ?Preview {
	$library      = new SmallLibrary( $posts, analysis() );
	$search_posts = new SearchPosts( analysis(), $library, $library );
	$preview      = new PreviewSearch( $search_posts, new FindContenders( $search_posts ), $library );

	return $preview( $search, $tried, $current ?? engine(), new PostsOfTypes( $allowed ), new PostsOfTypes( $found ), $count, $fields );
}

/**
 * @return array<int, int|null> By post, in order: its place now.
 */
function places_before( ?Preview $preview ): array {
	return array_column( $preview->posts, 'before', 'id' );
}

it( 'shows where each result is now', function () {
	$posts = array( 1 => array( 'title' => 'oak' ), 2 => array( 'content' => 'oak' ), 3 => array( 'content' => 'pine' ) );

	expect( places_before( preview( 'oak', $posts, engine() ) ) )->toBe( array( 1 => 1, 2 => 2 ) )
		->and( places_before( preview( 'oak', $posts, engine( array( 'title' => 1, 'content' => 9 ) ) ) ) )->toBe( array( 2 => 2, 1 => 1 ) );
} );

it( 'marks a result as new that visitors do not find now', function () {
	$posts = array( 1 => 'oak', 2 => array( 'content' => 'oak', 'type' => 'page' ) );

	expect( places_before( preview( 'oak', $posts, engine(), found: array( 'post' ) ) ) )->toBe( array( 2 => null, 1 => 1 ) )
		->and( places_before( preview( 'oak', $posts, engine(), allowed: array( 'page' ) ) ) )->toBe( array( 2 => 1 ) );
} );

it( 'tells what speaks for a post, also in fields that are worth nothing', function () {
	$posts = array(
		1 => array( 'title' => 'oak table', 'content' => 'a table of oak', 'excerpt' => 'oak' ),
		2 => array( 'title' => 'pine', 'content' => 'a couch' ),
	);

	// A word in a field of average length counts once.
	$oak = preview( 'oak', $posts, engine() );
	expect( array_keys( $oak->posts[0]->evidence[0][0]['1'] ) )->toBe( array( 'title', 'content', 'excerpt' ) )
		->and( $oak->posts[0]->evidence[0][0]['1']['excerpt'] )->toBe( 1.0 )
		->and( $oak->posts[0]->evidence[0][0]['1']['content'] )->toBeLessThan( 1.0 )
		->and( $oak->weights )->toBe( array( 'title' => 5.0, 'content' => 1.0, 'excerpt' => 0.0 ) )
		->and( $oak->needed )->toBe( 1 )
		->and( $oak->rarities )->toHaveCount( 1 );

	// A synonym is not quite the word.
	$sofa = preview( 'sofa', $posts, engine( synonyms: array( 'sofa' => array( 'couch' ) ) ) );
	expect( $sofa->posts[0]->id )->toBe( 2 )
		->and( $sofa->terms )->toContain( 'couch' )
		->and( $sofa->weights )->toBe( array( 'content' => 1.0 ) );
} );

it( 'gives all posts that other weights could bring up, if these are few', function () {
	$posts = array( 1 => array( 'title' => 'pine', 'excerpt' => 'oak' ) ) + array_fill( 2, 20, array( 'content' => 'oak' ) );

	expect( preview( 'oak', $posts, engine(), count: 3 )->posts )->toHaveCount( 3 );

	$preview = preview( 'oak', $posts, engine(), count: 3, fields: array( 'title', 'content', 'excerpt' ) );
	expect( array_slice( array_column( $preview->posts, 'id' ), 0, 3 ) )->toBe( array( 21, 20, 19 ) )
		->and( array_column( $preview->posts, 'id' ) )->toContain( 1 )->toHaveCount( 21 )
		// It is no result yet.
		->and( $preview->total )->toBe( 20 );
} );

it( 'gives the best posts for each other weight, if there are many', function () {
	$posts = array( 1 => array( 'excerpt' => 'oak' ), 2 => array( 'title' => 'oak', 'content' => 'a chair' ) ) + array_fill( 3, 900, array( 'content' => 'oak' ) );
	$ids   = array_column( preview( 'oak', $posts, engine( array( 'title' => 0, 'content' => 1 ) ), fields: array( 'title', 'content', 'excerpt' ) )->posts, 'id' );

	expect( $ids )->toContain( 1, 2, 902 )
		->and( count( $ids ) )->toBeLessThan( 200 );
} );

it( 'shows the first results, how many there are and what was corrected', function () {
	$preview = preview( 'walnot', array_fill( 1, 20, 'walnut' ), engine(), count: 3 );

	expect( array_column( $preview->posts, 'id' ) )->toBe( array( 20, 19, 18 ) )
		->and( $preview->total )->toBe( 20 )
		->and( $preview->milliseconds )->toBeGreaterThan( 0 )
		->and( $preview->corrections )->toBe( array( 'walnot' => array( 'walnut' ) ) );
} );

it( 'has nothing to show for a search without words', function () {
	expect( preview( '???', array( 1 => 'oak' ), engine() ) )->toBeNull()
		->and( preview( 'elephant', array( 1 => 'oak' ), engine() )->posts )->toBe( array() );
} );

it( 'does not claim all contenders when raising a zero weight leaves typo fallback', function () {
	$posts = array( 1 => array( 'content' => 'oak' ), 2 => array( 'title' => 'oar' ) );
	$found = preview( 'oak', $posts, engine( array( 'title' => 5, 'content' => 0 ) ), fields: array( 'title', 'content' ) );

	expect( $found->has_all )->toBeFalse();
} );

it( 'counts the posts that have a word, in any of its forms', function () {
	$library = new SmallLibrary( array( 1 => 'oak and oaks', 2 => 'oaks', 3 => array( 'title' => 'Oak', 'content' => 'an oak' ), 4 => 'a café with wi-fi' ), analysis() );
	$count   = new CountPosts( analysis(), $library, $library );

	expect( $count( array( 'oak', 'Oaks', 'Cafe', 'Wi-Fi', 'pine', 'oak table', '!', '1911' ) ) )
		->toBe( array( 'oak' => 3, 'Oaks' => 3, 'Cafe' => 1, 'Wi-Fi' => 1, 'pine' => 0, 'oak table' => 0, '!' => 0, 1911 => 0 ) )
		->and( $count( array() ) )->toBe( array() );
} );
