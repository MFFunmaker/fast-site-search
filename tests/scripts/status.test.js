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
globalThis.ikesFastSiteSearch = { motion: { Spring: class { stop() {} } }, text: { say: nothing, safeUrl: nothing, number: new Intl.NumberFormat() } };
require( '../../assets/settings/status.js' );

const waiting = { searchable: true, stage: null, waiting: 1, posts: 9, read: 0, expected: 0, held_up: false, failures: [], unprinted: [] };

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

		await globalThis.ikesFastSiteSearch.status( { ask: async () => answers.shift(), start: { status: waiting, cron: '/wp-cron.php' }, isReady: nothing } ).follow();
		assert.deepEqual( sent, expected.map( ( credentials ) => [ '/wp-cron.php', credentials ] ) );
	} );
}
