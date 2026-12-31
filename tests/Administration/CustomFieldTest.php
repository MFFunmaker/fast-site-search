<?php

/**
 * What an owner is told about a custom field before they let everyone search it.
 */

use IkesFastSiteSearch\Administration\Domain\CustomField;
use IkesFastSiteSearch\Administration\Domain\ValueKind;

it( 'sees what a value is', function ( string $value, ValueKind $kind ) {
	expect( ValueKind::of( $value ) )->toBe( $kind );
} )->with( array(
	array( 'Merino wool', ValueKind::TEXT ),
	array( 'Größe', ValueKind::TEXT ),
	array( 'made in 2019 by hand', ValueKind::TEXT ),
	array( 'TENT-042', ValueKind::CODE ),
	array( ' 12/70 ', ValueKind::CODE ),
	array( 'XK 200', ValueKind::CODE ),
	array( '4006381333931', ValueKind::CODE ),
	array( '40063812', ValueKind::CODE ),
	array( '19.95', ValueKind::NUMBER ),
	array( '1,299.00', ValueKind::NUMBER ),
	array( '-3', ValueKind::NUMBER ),
	array( '1798529472', ValueKind::NUMBER ),
	array( '2026-03-14', ValueKind::DATE ),
	array( '20260314', ValueKind::DATE ),
	array( '2026-03-14 09:30:00', ValueKind::DATE ),
	array( '0', ValueKind::SWITCH ),
	array( 'Yes', ValueKind::SWITCH ),
	array( 'https://example.com/a', ValueKind::LINK ),
	array( '//example.com/a', ValueKind::LINK ),
	array( 'a:1:{i:0;s:3:"oak";}', ValueKind::DATA ),
	array( '{"wood":"oak"}', ValueKind::DATA ),
	array( '[[1,2],[3,4]]', ValueKind::DATA ),
	array( 'b:0;', ValueKind::DATA ),
	array( 'i:42;', ValueKind::DATA ),
	array( '[sic] is a word', ValueKind::TEXT ),
	array( '[2024] Edition: Deluxe', ValueKind::TEXT ),
	array( '2024-99-99', ValueKind::CODE ),
	array( '2E10', ValueKind::CODE ),
	array( '', ValueKind::TEXT ),
) );

it( 'goes by what most of the values are', function () {
	$kind = fn ( string ...$values ) => ( new CustomField( 'x', $values, array( 'post' => 1 ) ) )->kind();

	expect( $kind( '12', 'about 12', '14', '15' ) )->toBe( ValueKind::NUMBER )
		->and( $kind( 'oak', 'TENT-042', 'pine' ) )->toBe( ValueKind::TEXT )
		->and( $kind() )->toBe( ValueKind::TEXT );
} );

it( 'warns of what may be nothing for visitors', function ( string $name, array $samples, bool $looks_private ) {
	expect( ( new CustomField( $name, $samples, array( 'post' => 1 ) ) )->looks_private() )->toBe( $looks_private );
} )->with( array(
	'a price that suppliers ask'  => array( 'supplier_price', array( '9' ), true ),
	'in one word'                 => array( 'customerEmail', array( 'none' ), true ),
	'with a hyphen'               => array( 'e-mail', array( 'none' ), true ),
	'acronym camelCase'           => array( 'APIKey', array( 'none' ), true ),
	'another acronym camelCase'   => array( 'IPAddress', array( 'none' ), true ),
	'plural private name'         => array( 'contact_emails', array( 'none' ), true ),
	'access tokens'               => array( 'access_tokens', array( 'none' ), true ),
	'credit card'                 => array( 'credit_card', array( 'none' ), true ),
	'username'                    => array( 'username', array( 'none' ), true ),
	'an address in the values'    => array( 'contact', array( 'by post', 'thessaly@example.com' ), true ),
	'a number in the values'      => array( 'contact', array( ' +44 1632 960 001 ' ), true ),
	'a JWT in the values'         => array( 'note', array( 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.sig' ), true ),
	'a word with such letters'    => array( 'chapel', array( 'St Mary' ), false ),
	'another word with them'      => array( 'taxonomy_note', array( 'Fagaceae' ), false ),
	'what everyone may know'      => array( 'country_of_origin', array( 'Portugal' ), false ),
) );

it( 'puts the most promising first', function () {
	$field  = fn ( string $name, string $value, int ...$posts ) => new CustomField( $name, array( $value ), $posts );
	$fields = array( $field( 'cost', 'low', 90 ), $field( 'stock', '12', 90 ), $field( 'weave', 'plain', 5 ), $field( 'material', 'oak', 20, 30 ), $field( 'colour', 'red', 50 ) );

	expect( array_column( CustomField::by_promise( $fields ), 'name' ) )->toBe( array( 'colour', 'material', 'weave', 'stock', 'cost' ) );
} );
