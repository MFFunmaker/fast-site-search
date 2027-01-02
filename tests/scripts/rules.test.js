/**
 * The rules on the settings page: what a new one does to the others, and what is sent when somebody saves.
 */
const { test, beforeEach } = require( 'node:test' );
const assert = require( 'node:assert/strict' );

const nothing = () => {};

/** Something on the page. What is in it is made when somebody looks for it, and is the same the next time. */
const makeElement = ( more = {} ) => {
	const inside = {};
	const listeners = {};

	return {
		dataset: {},
		style: { setProperty: nothing },
		options: [],
		getClientRects: () => [],
		contains: () => false,
		addEventListener: ( type, listener ) => ( listeners[ type ] = listener ),
		setAttribute: nothing,
		removeAttribute: nothing,
		toggleAttribute: nothing,
		focus: nothing,
		querySelector: ( selector ) => ( inside[ selector ] ??= makeElement() ),
		querySelectorAll: () => [],
		click: () => listeners.click( {} ),
		...more,
	};
};

const load = ( name ) => {
	delete require.cache[ require.resolve( `../../assets/settings/${ name }.js` ) ];
	require( `../../assets/settings/${ name }.js` );
};

let page;

beforeEach( () => {
	page = makeElement();
	Object.assign( globalThis, {
		window: globalThis,
		wp: { i18n: { __: ( text ) => text, _n: ( one ) => one, sprintf: ( text ) => text } },
		document: { getElementById: () => page, addEventListener: nothing, documentElement: makeElement() },
		addEventListener: nothing,
		ikesFastSiteSearch: {
			motion: { open: nothing, close: nothing, toggle: nothing, reveal: nothing, isLeaving: () => false },
			text: { say: nothing, safeUrl: nothing, number: new Intl.NumberFormat( 'en' ) },
		},
	} );
} );

test( 'a new rule is added to the others', async () => {
	const lines = [];
	const makeLine = ( rule ) => {
		const line = makeElement( { dataset: { rule }, before: ( other ) => lines.splice( lines.indexOf( line ), 0, other ) } );

		return Object.defineProperty( line, 'isConnected', { get: () => lines.includes( line ) } );
	};
	const list = makeElement( { querySelectorAll: () => [ ...lines ] } );
	const builder = makeElement();
	const inside = { '[data-rules]': list, '#fss-builder': builder, '[data-rule-template]': { content: { firstElementChild: { cloneNode: () => makeLine() } } } };
	const { querySelector } = page;
	page.querySelector = ( selector ) => inside[ selector ] ?? querySelector( selector );
	list.querySelector( '[data-single]' ).before = ( line ) => lines.push( line );
	lines.push( makeLine( 'term:3' ), makeLine( 'below:5' ) );

	const asked = [];
	const ask = async ( path ) => {
		asked.push( path );
		return { rule: 'term:12', label: 'Everything in Reports', posts: 4 };
	};
	const start = { rules: [ 'term:3', 'below:5' ].map( ( rule ) => ( { rule, label: rule, posts: 1 } ) ) };
	let changes = 0;
	load( 'rules' );
	const rules = globalThis.ikesFastSiteSearch.rules( { ask, start, changed: () => changes++ } );

	assert.deepEqual( rules.read(), [ 'term:3', 'below:5' ] );

	builder.querySelector( '[data-about]' ).value = 'terms';
	builder.querySelector( '[data-for="terms"][data-choices]' ).value = 'term:12';
	await builder.querySelector( '[data-take-rule]' ).click();

	assert.deepEqual( rules.read(), [ 'term:3', 'below:5', 'term:12' ] );
	assert.deepEqual( asked, [ 'left-out?rule=term%3A12' ] );
	assert.equal( changes, 1 );
	assert.equal( lines[ 2 ].querySelector( '.fss-label' ).textContent, 'Everything in Reports' );

	// Once is enough.
	await builder.querySelector( '[data-take-rule]' ).click();
	assert.equal( rules.read().length, 3 );
} );

/** Changes settings on the page, saves, and says what was sent for it. */
const save = async ( change ) => {
	const app = globalThis.ikesFastSiteSearch;
	const settings = { weights: { title: 5 }, rules: [ 'term:3', 'below:5' ] };
	const sent = [];

	Object.assign( globalThis, { ResizeObserver: class { observe() {} } } );
	globalThis.wp.apiFetch = async ( { data } ) => sent.push( JSON.parse( JSON.stringify( data ) ) );
	page.querySelector( '[data-types]' ).querySelectorAll = () => [ { checked: true, value: 'post' } ];
	page.querySelector( '.fss-value' ).dataset.off = 'off';
	Object.assign( app, {
		start: {},
		tabs: () => ( { open: nothing } ),
		fields: () => ( { read: () => settings.weights, custom: () => [], labels: () => ( { title: 'Title' } ), check: nothing } ),
		words: () => ( { read: () => [], finish: nothing, check: nothing } ),
		rules: () => ( { read: () => settings.rules } ),
		status: () => ( { draw: nothing, now: () => ( {} ), follow: nothing } ),
		picker: nothing,
		preview: () => ( { startOver: nothing } ),
	} );
	load( 'page' );
	Object.assign( settings, change );
	await page.querySelector( '[data-save]' ).click();

	assert.equal( sent.length, 1 );

	return sent[ 0 ];
};

test( 'rules are sent only when somebody has changed them, so nobody brings back those from before', async () => {
	const others = { synonyms: [], left_out_types: [], meta_keys: [] };

	assert.deepEqual( await save( { weights: { title: 2 } } ), { weights: { title: 2 }, ...others } );
	assert.deepEqual( await save( { weights: { title: 2 }, rules: [ 'below:5', 'term:3' ] } ), { weights: { title: 2 }, ...others } );
	assert.deepEqual( await save( { rules: [ 'term:3' ] } ), { weights: { title: 5 }, ...others, rules: [ 'term:3' ] } );
	assert.deepEqual( await save( { rules: [] } ), { weights: { title: 5 }, ...others, rules: [] } );
} );
