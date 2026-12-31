<?php

use IkesFastSiteSearch\Language\Domain\EnglishStemmer;
use IkesFastSiteSearch\Language\Domain\NoStemmer;

it( 'reduces English words as the paper does', function () {
	// The examples in Porter's paper, all steps applied.
	$stems = array(
		'caresses'      => 'caress',
		'ponies'        => 'poni',
		'cats'          => 'cat',
		'feed'          => 'feed',
		'agreed'        => 'agre',
		'plastered'     => 'plaster',
		'bled'          => 'bled',
		'motoring'      => 'motor',
		'sing'          => 'sing',
		'conflated'     => 'conflat',
		'troubled'      => 'troubl',
		'sized'         => 'size',
		'hopping'       => 'hop',
		'tanned'        => 'tan',
		'falling'       => 'fall',
		'hissing'       => 'hiss',
		'fizzed'        => 'fizz',
		'failing'       => 'fail',
		'filing'        => 'file',
		'happy'         => 'happi',
		'sky'           => 'sky',
		'relational'    => 'relat',
		'conditional'   => 'condit',
		'rational'      => 'ration',
		'digitizer'     => 'digit',
		'vietnamization' => 'vietnam',
		'predication'   => 'predic',
		'operator'      => 'oper',
		'feudalism'     => 'feudal',
		'decisiveness'  => 'decis',
		'hopefulness'   => 'hope',
		'callousness'   => 'callous',
		'triplicate'    => 'triplic',
		'formative'     => 'form',
		'formalize'     => 'formal',
		'electrical'    => 'electr',
		'hopeful'       => 'hope',
		'goodness'      => 'good',
		'revival'       => 'reviv',
		'allowance'     => 'allow',
		'inference'     => 'infer',
		'airliner'      => 'airlin',
		'gyroscopic'    => 'gyroscop',
		'adjustable'    => 'adjust',
		'defensible'    => 'defens',
		'irritant'      => 'irrit',
		'replacement'   => 'replac',
		'adjustment'    => 'adjust',
		'dependent'     => 'depend',
		'adoption'      => 'adopt',
		'communism'     => 'commun',
		'activate'      => 'activ',
		'homologous'    => 'homolog',
		'effective'     => 'effect',
		'bowdlerize'    => 'bowdler',
		'probate'       => 'probat',
		'rate'          => 'rate',
		'cease'         => 'ceas',
		'controll'      => 'control',
		'roll'          => 'roll',
	);

	expect( array_map( ( new EnglishStemmer() )->stem( ... ), array_combine( array_keys( $stems ), array_keys( $stems ) ) ) )->toBe( $stems );
} );

it( 'finds one form of a word by another', function ( string $one, string $other ) {
	expect( ( new EnglishStemmer() )->stem( $one ) )->toBe( ( new EnglishStemmer() )->stem( $other ) );
} )->with( array(
	array( 'rifle', 'rifles' ),
	array( 'hope', 'hoping' ),
	array( 'biology', 'biological' ),
	array( 'battery', 'batteries' ),
) );

it( 'keeps words apart that mean something else', function ( string $one, string $other ) {
	expect( ( new EnglishStemmer() )->stem( $one ) )->not->toBe( ( new EnglishStemmer() )->stem( $other ) );
} )->with( array(
	array( 'news', 'new' ),
	array( 'hoping', 'hopping' ),
	array( '1911s', '1911' ),
	array( 'lens', 'len' ),
) );

it( 'leaves words alone that are not English', function ( string $word ) {
	expect( ( new EnglishStemmer() )->stem( $word ) )->toBe( $word )->and( ( new NoStemmer() )->stem( $word ) )->toBe( $word );
} )->with( array( 'as', '1911s', 'žluté', '東京', '12/70' ) );
