/**
 * The synonyms on the settings page: which words are the same, and what happens to text that is no word yet.
 */
const { test, beforeEach } = require( 'node:test' );
const assert = require( 'node:assert/strict' );

const nothing = () => {};

/** Something on the page. What is in it is made when somebody looks for it, and is the same the next time. */
const makeElement = ( more = {} ) => {
	const inside = {};
	const attributes = {};

	return {
		dataset: {},
		value: '',
		addEventListener: nothing,
		toggleAttribute: nothing,
		setAttribute: ( name, value ) => ( attributes[ name ] = value ),
		removeAttribute: ( name ) => delete attributes[ name ],
		hasAttribute: ( name ) => name in attributes,
		focus: nothing,
		querySelector: ( selector ) => ( inside[ selector ] ??= makeElement() ),
		querySelectorAll: () => [],
		...more,
	};
};

const makeTile = () => {
	const tile = makeElement();

	tile.children = [ makeElement( { firstElementChild: makeElement() } ), makeElement() ];
	tile.firstElementChild = tile.children[ 0 ];

	return tile;
};

/** A line of words, with a text field after them. */
const makeSet = () => {
	const tiles = [];
	const set = makeElement( { isConnected: false, querySelectorAll: () => [ ...tiles ] } );

	set.querySelector( 'input' ).before = ( tile ) => {
		tiles.push( tile );
		tile.remove = () => tiles.splice( tiles.indexOf( tile ), 1 );
	};

	return set;
};

/** The synonyms with one line of these words, and the letters that the language of the site writes in its own way. */
const openWords = ( synonyms, letters = {} ) => {
	const page = makeElement();
	const list = page.querySelector( '[data-synonyms]' );
	const template = ( make ) => ( { content: { firstElementChild: { cloneNode: make } } } );
	const { querySelector } = page;
	const inside = { '[data-words-template]': template( makeSet ), '[data-word-template]': template( makeTile ) };

	page.querySelector = ( selector ) => inside[ selector ] ?? querySelector( selector );
	list.children = [];
	list.append = ( set ) => {
		list.children.push( set );
		set.isConnected = true;
	};
	Object.assign( globalThis, {
		window: globalThis,
		wp: { i18n: { __: ( text ) => text, _n: ( one ) => one, _x: ( text ) => text, sprintf: ( text, value ) => text.replace( '%s', value ) } },
		document: { getElementById: () => page, documentElement: {} },
		ikesFastSiteSearch: {
			start: { letters },
			motion: {
				open: nothing,
				close: ( set ) => list.children.splice( list.children.indexOf( set ), 1 ),
				toggle: nothing,
				reveal: ( element, text ) => ( element.textContent = text ),
				resize: ( box, change ) => change(),
				glide: ( all, change ) => change(),
				isLeaving: () => false,
			},
		},
	} );

	for ( const name of [ 'text', 'words' ] ) {
		delete require.cache[ require.resolve( `../../assets/settings/${ name }.js` ) ];
		require( `../../assets/settings/${ name }.js` );
	}

	const words = globalThis.ikesFastSiteSearch.words( { ask: async () => null, start: {}, changed: nothing } );

	words.write( synonyms );

	return {
		...words,
		/** Somebody types this into a line, or into a new one. */
		type: ( text, i = 0 ) => {
			list.children[ i ] ?? list.append( makeSet() );
			list.children[ i ].querySelector( 'input' ).value = text;
		},
		texts: () => list.children.map( ( set ) => set.querySelector( 'input' ).value ),
		errors: () => list.children.map( ( set ) => set.querySelector( '.fss-error' ).textContent ),
	};
};

beforeEach( ( { mock } ) => mock?.timers.enable( { apis: [ 'setTimeout' ] } ) );

test( 'what was typed and is no word yet is still there after something else was undone', () => {
	const { write, finish, check, type, texts, errors } = openWords( [ [ 'sofa', 'couch' ] ] );

	type( 'ice cream' );
	type( 'day bed', 1 );
	finish();
	check();
	write( [ [ 'sofa', 'couch' ] ] );

	assert.deepEqual( texts(), [ 'ice cream', 'day bed' ] );
	assert.deepEqual( errors(), [ 'ice cream', 'day bed' ].map( ( text ) => `“${ text }” isn’t a single word, and only those work here.` ) );
} );

test( 'a word that comes back is not in the text as well', () => {
	const { write, read, type, texts } = openWords( [ [ 'sofa' ] ] );

	type( 'couch' );
	write( [ [ 'sofa', 'couch' ] ] );
	assert.deepEqual( texts(), [ '' ] );
	assert.deepEqual( read(), [ [ 'sofa', 'couch' ] ] );
} );

test( 'Discard takes all of it away', () => {
	const { write, forget, type, texts } = openWords( [ [ 'sofa', 'couch' ] ] );

	type( 'ice cream' );
	type( 'day bed', 1 );
	forget();
	write( [ [ 'sofa', 'couch' ] ] );
	assert.deepEqual( texts(), [ '' ] );
} );

test( 'only a word that is the same to the search is left out', () => {
	for ( const [ first, second, isSame ] of [
		[ 'Café', 'cafe', true ],
		[ 'Cafe\u0301', 'café', true ],
		[ 'Κρασί', 'κρασι', true ],
		[ 'أحمد', 'احمد', true ],
		[ 'שָׁלוֹם', 'שלום', true ],
		[ 'за\u0301мок', 'замок', true ],
		[ 'τᾶ', 'τα', false ],
		[ 'कल', 'काल', false ],
		[ 'мой', 'мои', false ],
		[ 'かき', 'がき', false ],
		[ 'มา', 'ม้า', false ],
		[ 'سؤال', 'سوال', false ],
	] ) {
		const { finish, read, type } = openWords( [ [ first ] ] );

		type( second );
		finish();
		assert.deepEqual( read(), [ isSame ? [ first ] : [ first, second ] ], `${ first } ${ second }` );
	}
} );

test( 'two words stay when they only are the same in other languages', () => {
	const german = { ä: 'ae', ö: 'oe', ü: 'ue', å: 'a', ß: 'ss' };

	for ( const [ first, second, words ] of [
		[ 'schon', 'SCHÖN', [ 'schon', 'SCHÖN' ] ],
		[ 'schon', 'scho\u0308n', [ 'schon', 'scho\u0308n' ] ],
		[ 'schön', 'schoen', [ 'schön' ] ],
		[ 'Straße', 'strasse', [ 'Straße' ] ],
		[ 'Café', 'cafe', [ 'Café' ] ],
	] ) {
		const { finish, read, type } = openWords( [ [ first ] ], german );

		type( second );
		finish();
		assert.deepEqual( read(), [ words ] );
	}

	assert.deepEqual( globalThis.ikesFastSiteSearch.text.placesOf( 'schoen', 'Ganz schön' ), [ [ 5, 10 ] ] );
} );

test( 'words are compared as the index has them, so that they can be found in a title', () => {
	openWords( [] );
	const { plain, placesOf } = globalThis.ikesFastSiteSearch.text;

	for ( const word of [ '한국어', 'мой', 'काल', 'がき', 'cafe' ] ) {
		assert.equal( plain( word.toUpperCase() ), word );
	}

	assert.deepEqual( placesOf( plain( 'काल' ), 'एक काल और' ), [ [ 3, 6 ] ] );
	assert.deepEqual( placesOf( 'cafe', 'Le Cafe\u0301 noir' ), [ [ 3, 8 ] ] );
} );
