<?php

/**
 * Which word a search was taken for when one was misspelled, and how that is put into what somebody typed.
 */

use IkesFastSiteSearch\Searching\Application\SearchPosts;
use IkesFastSiteSearch\Searching\Domain\Breadth;
use IkesFastSiteSearch\Searching\Domain\CorrectedSearch;
use IkesFastSiteSearch\Searching\Domain\Engine;
use IkesFastSiteSearch\Searching\Domain\Findings;
use Tests\Fakes\SmallLibrary;
use Tests\Fakes\SomePosts;

/**
 * @return string What was typed, with the words that were meant in brackets, or nothing when nothing was corrected.
 */
function corrected( string $typed, array $meant, string $locale = 'en_US' ): string {
	$corrected = CorrectedSearch::of( $typed, $meant, analysis( $locale ) );

	return implode( '', array_map( fn ( array $part ) => $part[1] === null ? $part[0] : "[$part[1]]", $corrected->parts ?? array() ) );
}

/**
 * @return array<string, string> By misspelled word: the nearest one that some posts have which were found.
 */
function meant( string $search, array $posts, ?Engine $engine = null, ?SomePosts $eligibility = null, Breadth $breadth = Breadth::BEST_FIRST, ?array $shown = null ): array {
	$library = new SmallLibrary( $posts, analysis() );
	$ranking = ranking( $search, $posts, $engine, $eligibility, $breadth );

	return array_map( array_key_first( ... ), ( new Findings( $library ) )->corrections( $ranking, $shown ?? $ranking->posts(), $engine ?? engine() ) );
}

it( 'says which word it took instead', function ( string $search, array $meant ) {
	$posts  = array(
		1 => 'an oak cabinet',
		2 => 'walnut',
		3 => 'walnuts',
		4 => 'more walnuts',
		5 => 'a couch',
		6 => array( 'title' => 'a lamp', 'content' => 'with a shade' ),
	);
	$engine = engine( synonyms: array( 'sofa' => array( 'couch' ) ), optional: array( 'a', 'with' ) );

	foreach ( Breadth::cases() as $breadth ) {
		expect( meant( $search, $posts, $engine, breadth: $breadth ) )->toBe( $meant, $breadth->name );
	}
} )->with( array(
	'one letter is missing'                 => array( 'cabnet', array( 'cabnet' => 'cabinet' ) ),
	'one word of two'                       => array( 'oak cabnet', array( 'cabnet' => 'cabinet' ) ),
	'the first one of two'                  => array( 'cabnet oak', array( 'cabnet' => 'cabinet' ) ),
	'both words'                            => array( 'cabnet lmap', array( 'cabnet' => 'cabinet', 'lmap' => 'lamp' ) ),
	'words that no post has together'       => array( 'couch cabnet', array( 'cabnet' => 'cabinet' ) ),
	'two words as near, one more common'    => array( 'walnutt', array( 'walnutt' => 'walnuts' ) ),
	'a part of a word with a hyphen'        => array( 'oak-cabnet', array( 'cabnet' => 'cabinet' ) ),
	'the right word'                        => array( 'cabinet', array() ),
	'another form'                          => array( 'cabinets', array() ),
	'the beginning of a word'               => array( 'cabi', array() ),
	'a synonym'                             => array( 'sofa', array() ),
	'a word like none of the site'          => array( 'oak xylophone', array() ),
	'a word that a post can do without'     => array( 'with cabinet', array() ),
) );

it( 'never names a word that only posts have which are kept from whoever searches', function ( array $hidden, array $meant ) {
	$posts = array( 1 => 'zebrastripe', 2 => 'zebrastripe', 3 => 'zebrastrike', 4 => 'oak' );

	foreach ( Breadth::cases() as $breadth ) {
		expect( meant( 'zebrastrihe', $posts, null, new SomePosts( left_out: $hidden ), $breadth ) )->toBe( $meant )
			->and( meant( 'oak zebrastrihe', $posts, null, new SomePosts( left_out: $hidden ), $breadth ) )->toBe( $meant );
	}
} )->with( array(
	'everything can be seen'       => array( array(), array( 'zebrastrihe' => 'zebrastripe' ) ),
	'only the less common word'    => array( array( 1, 2 ), array( 'zebrastrihe' => 'zebrastrike' ) ),
	'neither of them'              => array( array( 1, 2, 3 ), array() ),
) );

it( 'tells in which fields of which posts the words are', function () {
	$posts = array(
		1 => array( 'title' => 'cabinet', 'content' => 'two cabinets and a cabinet' ),
		2 => array( 'title' => 'oak', 'content' => 'cabinets' ),
		3 => array( 'title' => 'cabinet' ),
	);

	expect( ( new Findings( new SmallLibrary( $posts, analysis() ) ) )->corrections( ranking( 'cabnet', $posts ), array( 1, 2 ), engine() ) )
		->toBe( array( 'cabnet' => array( 'cabinet' => array( 'title' => array( 1 => true ), 'content' => array( 1 => true ) ), 'cabinets' => array( 'content' => array( 1 => true, 2 => true ) ) ) ) )
		// On a page that only has the other form, that one was meant.
		->and( meant( 'cabnet', $posts, shown: array( 2 ) ) )->toBe( array( 'cabnet' => 'cabinets' ) )
		->and( meant( 'cabnet', $posts, shown: array() ) )->toBe( array() );
} );

it( 'never names a word that is only where nobody searches', function () {
	$posts = array(
		1 => array( 'title' => 'zebrastrike', 'author' => 'Zebrastripe' ),
		2 => array( 'title' => 'oak', 'author' => 'Zebrastripe' ),
	);

	expect( meant( 'zebrastrihe', $posts ) )->toBe( array( 'zebrastrihe' => 'zebrastrike' ) );
} );

it( 'never names a word instead of one that a post can do without', function () {
	$posts = array( 1 => 'an oak cabinet, just as you wish' );

	expect( meant( 'with cabinet', $posts ) )->toBe( array( 'with' => 'wish' ) )
		->and( meant( 'with cabinet', $posts, engine( optional: array( 'with' ) ) ) )->toBe( array() );
} );

it( 'names no word that it has given up looking for', function () {
	// Each of the hidden words takes a try. After the last one no word is corrected any more, and "cabinet" is not looked for.
	$posts = array( 1 => 'oak', 2 => 'cabinet', 3 => 'zebrastrihe', 4 => 'zebrastripe' );

	foreach ( Breadth::cases() as $breadth ) {
		$search = array( 'oak cabnet zebrastrihe', $posts, null, new SomePosts( left_out: array( 3, 4 ) ), $breadth );

		expect( ranking( ...$search )->posts() )->toBe( array( 1 ), $breadth->name )->and( meant( ...$search ) )->toBe( array(), $breadth->name );
	}
} );

it( 'looks for no other words when a site does not want that', function () {
	$library = new SmallLibrary( array( 1 => 'cabinet', 2 => 'oak' ), analysis() );
	$search  = new SearchPosts( analysis(), $library, $library );
	$strict  = new Engine( array( 'title' => 5, 'content' => 1 ), engine()->synonyms, corrects: false );

	expect( $search( 'cabnet', engine(), new SomePosts() )->posts() )->toBe( array( 1 ) )
		->and( $search( 'cabnet', $strict, new SomePosts() )->posts() )->toBe( array() )
		->and( $search( 'cabinets', $strict, new SomePosts() )->posts() )->toBe( array( 1 ) )
		->and( $search( 'oak cabnet', $strict->with( 'title', 2 )->only( array( 'title', 'content' ) ), new SomePosts() )->posts() )->toBe( array( 2 ) )
		->and( $strict->signature() )->not->toBe( engine()->signature() );
} );

it( 'changes only the misspelled words of what was typed', function ( string $typed, array $meant, string $corrected, string $locale = 'en_US' ) {
	expect( corrected( $typed, $meant, $locale ) )->toBe( $corrected );
} )->with( array(
	'one word'                           => array( 'cabnet', array( 'cabnet' => 'cabinet' ), '[cabinet]' ),
	'one of several'                     => array( 'the oak cabnet', array( 'cabnet' => 'cabinet' ), 'the oak [cabinet]' ),
	'capitals, spaces and marks'         => array( ' Oak,  CABNET (old)!', array( 'cabnet' => 'cabinet' ), ' Oak,  [cabinet] (old)!' ),
	'the same word in two forms'         => array( 'cabnet or cabnets', array( 'cabnets' => 'cabinet' ), '[cabinet] or [cabinet]' ),
	'two words that only look related'   => array( 'cabnet cabnets', array( 'cabnet' => 'cabinet', 'cabnets' => 'cabaret' ), '[cabinet] [cabaret]' ),
	'a longer word that begins the same' => array( 'cabnet cabnetry', array( 'cabnet' => 'cabinet' ), '[cabinet] cabnetry' ),
	'a word with an apostrophe'          => array( "a cabnet's door", array( 'cabnet' => 'cabinet' ), "a [cabinet]'s door" ),
	'a part of a word with a hyphen'     => array( 'oak-cabnet', array( 'cabnet' => 'cabinet' ), 'oak-[cabinet]' ),
	'an apostrophe in the word itself'   => array( "dooesn't", array( 'dooesnt' => 'doesnt' ), '[doesnt]' ),
	'an article that lost its vowel'     => array( "l'armoir", array( 'armoir' => 'armoire' ), "l'[armoire]", 'fr_FR' ),
	'a letter that is not seen'          => array( "می\u{200C}خواهیم کتاب", array( 'میخواهیم' => 'میخواهم' ), '[میخواهم] کتاب', 'fa_IR' ),
	'broken bytes'                       => array( "cabnet \xFF", array( 'cabnet' => 'cabinet' ), '[cabinet] ?' ),
	'a number as a word'                 => array( '1911 cabnet', array( 'cabnet' => 'cabinet' ), '1911 [cabinet]' ),
	'nothing was corrected'              => array( 'oak', array(), '' ),
	'two characters and not a word'      => array( '木製家具', array( '家具' => '家真' ), '', 'ja' ),
) );

it( 'finds out how a text writes a word', function ( string $text, ?string $written, string $term = 'cafe' ) {
	expect( CorrectedSearch::written( $term, $text, analysis( 'fr_FR' )->tokenizer ) )->toBe( $written );
} )->with( array(
	'with an accent'          => array( 'The Café at the corner', 'café' ),
	'with one at the start'   => array( 'La Belle Époque', 'époque', 'epoque' ),
	'without one'             => array( 'The cafe at the corner', 'cafe' ),
	'after an article'        => array( "L'Café d'Or", 'café' ),
	'with more than the word' => array( "The Café's oak table", 'café' ),
	'more than once'          => array( "Oak table\nCAFÉ cafe", 'café' ),
	'only as a part'          => array( 'Cafés and a cafeteria', null ),
	'with broken bytes'       => array( "\xFF Café", 'café' ),
	'nowhere'                 => array( '', null ),
) );
