<?php

use FastSiteSearch\Language\Domain\AccentFolder;
use FastSiteSearch\Language\Domain\EnglishStemmer;
use FastSiteSearch\Language\Domain\Tokenizer;
use FastSiteSearch\Language\Domain\Trigrams;

function tokenizer(): Tokenizer {
	return new Tokenizer(
		new class() implements AccentFolder {
			public function fold( string $text ): string {
				return strtr( $text, array( 'é' => 'e', 'É' => 'E', 'ü' => 'u', 'Ü' => 'U' ) );
			}
		}
	);
}

it( 'splits text into terms', function ( string $text, array $terms ) {
	expect( tokenizer()->terms( $text ) )->toBe( $terms );
} )->with( array(
	'case and punctuation'      => array( 'Hello, World! (Again)', array( 'hello', 'world', 'again' ) ),
	'accents'                   => array( 'Café MÜNCHEN', array( 'cafe', 'munchen' ) ),
	'possessives'               => array( "Browning's Smith’s", array( 'browning', 'smith' ) ),
	'contractions'              => array( "don't", array( 'dont' ) ),
	'a hyphenated word'         => array( 'Wi-Fi', array( 'wi', 'fi', 'wifi' ) ),
	'a product code'            => array( 'SKU AB-1234/5', array( 'sku', 'ab', '1234', '5', 'ab12345' ) ),
	'a decimal'                 => array( '3.5 inch', array( '3', '5', '35', 'inch' ) ),
	'a missing space'           => array( 'end.Next and/or', array( 'end', 'next', 'and', 'or' ) ),
	'a long path is not joined' => array( 'a/b/c/d/e1', array( 'a', 'b', 'c', 'd', 'e1' ) ),
	'no spaces between words'   => array( '東京都 tokyo', array( '東京', '京都', 'tokyo' ) ),
	'encoded data'              => array( 'ok ' . str_repeat( 'a', 65 ), array( 'ok' ) ),
	'broken UTF-8'              => array( "good \xC3\x28 bytes", array( 'good', 'bytes' ) ),
	'nothing'                   => array( ' -- ', array() ),
) );

it( 'reduces English words to their stem', function ( string $word, string $stem ) {
	expect( ( new EnglishStemmer() )->stem( $word ) )->toBe( $stem );
} )->with( array(
	array( 'rifles', 'rifl' ),
	array( 'rifle', 'rifl' ),
	array( 'hoping', 'hope' ),
	array( 'hopping', 'hop' ),
	array( 'agreed', 'agre' ),
	array( 'relational', 'relat' ),
	array( 'happy', 'happi' ),
	array( 'controll', 'control' ),
	array( 'adoption', 'adopt' ),
	array( 'as', 'as' ),
	array( '1911s', '1911s' ),
	array( 'münchen', 'münchen' ),
) );

it( 'lists the trigrams of a term', function () {
	expect( Trigrams::of( 'colt' ) )->toBe( array( '__c', '_co', 'col', 'olt', 'lt_' ) )
		->and( Trigrams::of( 'éa' ) )->toBe( array( '__é', '_éa', 'éa_' ) )
		->and( Trigrams::of( 'aaaa' ) )->toBe( array( '__a', '_aa', 'aaa', 'aa_' ) );
} );
