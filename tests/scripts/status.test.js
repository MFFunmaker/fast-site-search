/**
 * While the settings page is open and nothing else goes on with the index, it starts WP-Cron.
 */
const { test } = require( 'node:test' );
const assert = require( 'node:assert/strict' );

const nothing = () => {};
const element = () => ( { dataset: {}, addEventListener: nothing, removeAttribute: nothing, querySelector: element, get parentElement() { return element(); } } );

globalThis.window = globalThis;
globalThis.document = { hidden: false, getElementById: element };
globalThis.wp = { i18n: { __: ( text ) => text, _n: ( one ) => one, sprintf: ( text ) => text } };
globalThis.ikesFastSiteSearch = { motion: { Spring: class { stop() {} } }, text: { say: nothing, safeUrl: nothing, setWaiting: nothing, number: new Intl.NumberFormat() } };

const load = () => {
	delete require.cache[ require.resolve( '../../assets/settings/status.js' ) ];
	require( '../../assets/settings/status.js' );

	return globalThis.ikesFastSiteSearch;
};

load();

const waiting = { searchable: true, stage: null, outdated: false, waiting: 1, posts: 9, read: 0, expected: 0, held_up: false, failures: [], unprinted: [], cron: '/wp-cron.php' };

for ( const [ name, isBehindPassword, expected ] of [
	[ 'WP-Cron is started without the cookies of the owner, whom plugins may show more', false, [ 'omit' ] ],
	[ 'only a site that refuses this gets them', true, [ 'omit', 'same-origin' ] ],
] ) {
	test( name, async ( { mock } ) => {
		const sent = [];
		const answers = [ waiting, { ...waiting, waiting: 0 } ];
		mock.method( globalThis, 'setTimeout', ( done ) => done() );
		mock.method( globalThis, 'fetch', async ( url, { credentials } ) => {
			sent.push( [ url, credentials ] );
			return { ok: ! isBehindPassword || credentials !== 'omit' };
		} );

		await globalThis.ikesFastSiteSearch.status( { ask: async () => answers.shift(), start: { status: waiting }, isReady: nothing } ).follow();
		assert.deepEqual( sent, expected.map( ( credentials ) => [ '/wp-cron.php', credentials ] ) );
	} );
}

test( 'WP-Cron is started at the newest address, and a new address is no progress', async ( { mock } ) => {
	const sent = [];
	const answers = [ 1, 2, 3 ].map( ( time ) => ( { ...waiting, cron: `/wp-cron.php?${ time }` } ) );
	mock.method( globalThis, 'setTimeout', ( done ) => done() );
	mock.method( globalThis, 'fetch', async ( url ) => {
		sent.push( url );
		return { ok: true };
	} );

	await globalThis.ikesFastSiteSearch.status( { ask: async () => answers.shift() ?? { ...waiting, waiting: 0 }, start: { status: waiting }, isReady: nothing } ).follow();
	assert.deepEqual( sent, [ '/wp-cron.php?1', '/wp-cron.php?2', '/wp-cron.php?3' ] );
} );

test( 'a choice that waits for a new index is no index that is up to date, and the page goes on until visitors have it', async ( { mock } ) => {
	const said = [];
	let times = 0;
	const answers = [ { stage: 'reading', outdated: true }, {} ].map( ( more ) => ( { ...waiting, waiting: 0, ...more } ) );
	mock.method( globalThis, 'setTimeout', ( done ) => done() );
	mock.method( globalThis.ikesFastSiteSearch.text, 'say', ( its, text ) => said.push( text ) );

	const { draw, follow } = load().status( { ask: async () => answers.shift(), start: { status: { ...waiting, waiting: 0 } }, isReady: () => times++ } );

	draw( { ...waiting, waiting: 0, outdated: true } );
	assert.deepEqual( said, [ 'A new index is about to be built.', 'Visitors search the previous one until then.' ] );
	await follow();
	assert.equal( answers.length, 0 );
	assert.equal( said.at( -2 ), 'The index is up to date.' );
	assert.equal( times, 1 );
} );

test( 'there is a new index, also when it was built before anybody has seen that', () => {
	let times = 0;
	const { draw } = load().status( { ask: nothing, start: { status: { ...waiting, outdated: true } }, isReady: () => times++ } );

	draw( waiting );
	assert.equal( times, 1 );
	draw( waiting );
	assert.equal( times, 1 );
} );

test( 'a list of items that is still the same is left alone, because somebody may be at one of its links', () => {
	const inside = {};
	const drawn = [];
	const page = () => ( { ...element(), querySelector: ( selector ) => ( inside[ selector ] ??= { ...page(), hidden: true, replaceChildren: ( ...items ) => drawn.push( items.length ), append: nothing } ) } );

	globalThis.document = { hidden: false, getElementById: page, createElement: () => ( { append: nothing } ) };

	const { draw } = load().status( { ask: nothing, start: { status: waiting }, isReady: nothing } );
	const oak = { title: 'Oak', url: '/oak', reason: '[map]: No such key' };
	const elm = { title: 'Elm', url: '/elm', reason: '[map]: No such key' };

	draw( { ...waiting, unprinted: [ oak ] } );
	draw( { ...waiting, unprinted: [ { ...oak } ], waiting: 0 } );
	assert.deepEqual( drawn, [ 1 ] );
	draw( { ...waiting, unprinted: [ oak, elm ] } );
	assert.deepEqual( drawn, [ 1, 2 ] );
} );

test( 'paces rapid ticks below 2 req/s and backs off exponentially on HTTP 429', async ( { mock } ) => {
	const pauses = [];
	const responses = [
		() => Promise.reject( { data: { status: 429 }, message: 'Too Many Requests' } ),
		() => Promise.reject( { data: { status: 429 }, message: 'Too Many Requests' } ),
		() => Promise.resolve( { ...waiting, waiting: 2 } ),
		() => Promise.reject( { data: { status: 429 }, message: 'Too Many Requests' } ),
		() => Promise.resolve( { ...waiting, waiting: 0 } ),
	];

	mock.method( globalThis, 'setTimeout', ( done, ms ) => {
		pauses.push( ms );
		done();
	} );

	await globalThis.ikesFastSiteSearch.status( { ask: () => responses.shift()(), start: { status: waiting }, isReady: nothing } ).follow();

	// 429 backs off 5000 -> 10000, a fast progress tick pauses to stay under 2 req/s, and backoff resets to 5000 after success.
	assert.equal( pauses[ 0 ], 5000 );
	assert.equal( pauses[ 1 ], 10000 );
	assert.ok( pauses[ 2 ] > 0 && pauses[ 2 ] <= 600, `expected fast-tick pacing pause, got ${ pauses[ 2 ] }` );
	assert.equal( pauses[ 3 ], 5000 );
} );
