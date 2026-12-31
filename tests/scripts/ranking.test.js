/**
 * The browser ranks as the server does. See tests/Searching/BrowserRankingTest.php. Run it with: node --test tests/scripts/*.test.js
 */
const { test } = require( 'node:test' );
const assert = require( 'node:assert/strict' );
require( '../../assets/settings/ranking.js' );

const { rank } = globalThis.ikesFastSiteSearch;

for ( const { search, found, tries } of require( './rankings.json' ) ) {
	test( `"${ search }" with ${ tries.length } other weights`, () => {
		for ( const { weights, left_out: leftOut, posts } of tries ) {
			assert.deepEqual( rank( found, weights, leftOut ).map( ( { post } ) => post.id ), posts, JSON.stringify( { weights, leftOut } ) );
		}
	} );
}

test( 'what the fields have brought adds up to the score', () => {
	const [ { found, tries } ] = require( './rankings.json' );

	for ( const { score, parts } of rank( found, tries.at( -1 ).weights ) ) {
		assert.ok( Math.abs( score - Object.values( parts ).reduce( ( a, b ) => a + b, 0 ) ) < 1e-9 );
	}
} );

test( 'field names matching Object.prototype keys do not corrupt scores', () => {
	const found = {
		posts: [
			{ id: 1, type: 'post', evidence: { 0: { 0: { 1: { toString: 2.0, constructor: 1.0, title: 1.0 } } } } },
		],
		rarities: [ 2.0 ],
		needed: 1,
		leading: 1,
		saturation: 1.2,
		enough: 30,
	};
	const [ result ] = rank( found, { title: 5, toString: 3 } );

	assert.ok( Number.isFinite( result.score ) );
	assert.equal( result.parts.constructor, undefined );
	assert.ok( Number.isFinite( result.parts.toString ) && result.parts.toString > 0 );
	assert.ok( Math.abs( result.score - Object.values( result.parts ).reduce( ( a, b ) => a + b, 0 ) ) < 1e-9 );
} );
