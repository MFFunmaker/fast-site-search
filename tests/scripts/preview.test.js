/**
 * The search on the settings page: what it says about searches, and what is shown while somebody types or moves a slider.
 */
const { test } = require( 'node:test' );
const assert = require( 'node:assert/strict' );

const nothing = () => {};

/** Something on the page. What is in it is made when somebody looks for it, and is the same the next time. */
const makeElement = () => {
	const inside = {};
	const listeners = {};
	const element = {
		dataset: {},
		style: { setProperty: nothing },
		value: '',
		children: [],
		offsetParent: null,
		addEventListener: ( type, listener ) => ( listeners[ type ] = listener ),
		send: ( type, event = {} ) => listeners[ type ]( event ),
		animate: nothing,
		contains: () => false,
		append: ( ...items ) => element.children.push( ...items ),
		insertBefore: ( item, next ) => {
			element.children = element.children.filter( ( its ) => its !== item );
			element.children.splice( next ? element.children.indexOf( next ) : element.children.length, 0, item );
			item.remove = () => ( element.children = element.children.filter( ( its ) => its !== item ) );
		},
		replaceChildren: ( ...items ) => ( element.children = items ),
		removeAttribute: nothing,
		setAttribute: nothing,
		toggleAttribute: nothing,
		closest: ( selector ) => element.querySelector( selector ),
		querySelector: ( selector ) => ( inside[ selector ] ??= makeElement() ),
		querySelectorAll: () => [],
		get firstChild() {
			return element.querySelector( ':first-child' );
		},
		get lastChild() {
			return element.querySelector( ':last-child' );
		},
	};

	return element;
};

const createElement = () => {
	const element = makeElement();

	element.querySelector( '.fss-moved' ).append( makeElement(), makeElement() );

	return element;
};

/**
 * @param {Object}   options
 * @param {string}   options.words        What is in the field.
 * @param {Object}   options.start        What the page came with.
 * @param {Function} options.ask          Answers what the server is asked.
 * @param {Function} options.rank         Ranks here.
 * @param {Object}   options.labels       The names of fields at their sliders.
 * @param {Object}   options.translations
 */
const openPreview = ( { words = '', start = {}, ask = nothing, rank = () => [], labels = {}, translations = {} } ) => {
	const page = makeElement();
	const translate = ( text ) => translations[ text ] ?? text;
	const settings = { weights: { title: 5 }, synonyms: [], left_out_types: [], rules: [] };
	const asked = [];

	Object.assign( globalThis, {
		window: globalThis,
		ResizeObserver: class { observe() {} },
		document: { getElementById: () => page, documentElement: {}, createElement },
		location: { origin: 'https://example.test' },
		wp: {
			i18n: {
				__: translate,
				_x: translate,
				_n: translate,
				sprintf: ( text, ...values ) => text.replace( /%(?:(\d)\$)?[sd]/g, ( all, number = 1 ) => values[ number - 1 ] ),
			},
		},
		ikesFastSiteSearch: { rank, motion: { Spring: class { to() {} set() {} stop() {} shift() {} }, isOn: () => false } },
	} );

	for ( const name of [ 'text', 'preview' ] ) {
		delete require.cache[ require.resolve( `../../assets/settings/${ name }.js` ) ];
		require( `../../assets/settings/${ name }.js` );
	}

	const search = page.querySelector( '#fss-search' );
	const message = page.querySelector( '[data-message]' );

	search.value = words;

	const preview = globalThis.ikesFastSiteSearch.preview( {
		read: () => structuredClone( settings ),
		ask: ( path, { data } ) => {
			asked.push( data );
			return Promise.resolve( ask( data ) );
		},
		start: { preview: null, has_other_weights: false, searches: [ 'oak' ], ...start },
		isReady: () => true,
		fields: () => Object.keys( settings.weights ),
		labelOf: ( name ) => labels[ name ],
		showFieldsOf: nothing,
	} );

	return {
		settings,
		asked,
		update: preview.update,
		type: ( its ) => {
			search.value = its;
			search.send( 'input' );
		},
		/** Only what can be seen. */
		message: () => message.hidden || message.style.visibility === 'hidden' ? '' : message.textContent,
		heard: () => page.querySelector( '[data-heard]' ).textContent ?? '',
		results: () => page.querySelector( '[data-results]' ).children.map( ( item ) => item.dataset.id ),
		foundIn: () => page.querySelector( '[data-results]' ).children.map( ( item ) => item.querySelector( '.fss-found' ).children.map( ( part ) => part.textContent ?? part ).join( '' ) ),
	};
};

/** An answer of the server with these posts. */
const found = ( ids = [], more = {} ) => ( {
	total: ids.length,
	milliseconds: 1,
	corrections: [],
	posts: ids.map( ( id ) => ( { id, title: `Post ${ id }`, url: '', image: '', type: 'post', before: null } ) ),
	terms: [],
	weights: {},
	has_all: true,
	...more,
} );

/** What it says when somebody has typed this, and what the server has found for it. Null is for a search that WordPress answers. */
const messageFor = ( words, its = null, translations = {} ) => openPreview( { words, translations, start: { has_other_weights: true, preview: its && found( [ 1 ], its ) } } ).message();

/** Until everything that has an answer has gone on. */
const settle = () => new Promise( setImmediate );

/** An answer that is given later. */
const later = () => {
	let answer;
	const promise = new Promise( ( resolve ) => ( answer = resolve ) );

	return { promise, answer };
};

test( 'searches that WordPress answers can’t be tried, but what is left out is left out there too', () => {
	for ( const words of [ '"walnut chair"', 'walnut -chair', 'walnut,-chair' ] ) {
		assert.equal( messageFor( words ), 'WordPress itself answers searches with “quotes” or a -minus, so you can’t try them here. It doesn’t find what you leave out either.' );
	}
} );

test( 'a search without a word has nothing to do with quotes, and neither has one that is too long for a word', () => {
	for ( const words of [ '???', '- "!"', '♥', 'a'.repeat( 200 ), `${ 'a'.repeat( 100 ) }-${ 'b'.repeat( 100 ) }` ] ) {
		assert.equal( messageFor( words ), 'There is no word in this, so WordPress itself answers it.' );
	}

	assert.match( messageFor( '"椅子"' ), /quotes/ );
} );

test( 'a search with a word is not said to have none when WordPress answers it for another reason, such as a damaged index', () => {
	for ( const words of [ 'oak', 'eichenholz tisch', '椅子' ] ) {
		assert.equal( messageFor( words ), 'WordPress itself answers this search, so you can’t try it here.' );
	}
} );

test( 'there are searches to choose from only when there are some', () => {
	assert.equal( messageFor( '' ), 'Type something that your visitors look for, or try one of these:' );
	assert.equal( openPreview( { start: { searches: [] } } ).message(), 'Type something that your visitors look for.' );
} );

test( 'quotes and commas around words can be translated as well', () => {
	const its = { corrections: [ { typed: 'walnot', meant: [ 'walnut', 'walnuts' ] } ] };
	const sentence = 'Nothing is found for “%1$s”, so this looks for %2$s.';

	// The word can be somewhere on the site all the same, for example in a field that counts nothing.
	assert.equal( messageFor( 'walnot', its ), 'Nothing is found for “walnot”, so this looks for “walnut”, “walnuts”.' );
	assert.equal(
		messageFor( 'walnot', its, { [ sentence ]: '„%1$s“ findet nichts, also wird %2$s gesucht.', '“%s”': '„%s“', ', ': ' / ' } ),
		'„walnot“ findet nichts, also wird „walnut“ / „walnuts“ gesucht.'
	);
} );

test( 'what it says is never about other words than those in the field', async ( { mock } ) => {
	mock.timers.enable( { apis: [ 'setTimeout' ] } );
	const answers = { oak: later(), pine: later() };
	const { type, message, results } = openPreview( { ask: ( { search } ) => answers[ search ].promise } );

	type( 'oak' );
	assert.equal( message(), '' );
	mock.timers.tick( 120 );
	type( 'pine' );
	mock.timers.tick( 120 );
	answers.oak.answer( found() );
	await settle();
	assert.equal( message(), '' );

	answers.pine.answer( found() );
	await settle();
	assert.equal( message(), 'With these settings, nothing is found for “pine”.' );

	// The results may stay until there are others.
	type( 'pin' );
	assert.equal( message(), '' );
	type( 'pine' );
	assert.equal( message(), 'With these settings, nothing is found for “pine”.' );
	assert.deepEqual( results(), [] );
} );

test( 'which post is first now is only said about the words in the field', async ( { mock } ) => {
	mock.timers.enable( { apis: [ 'setTimeout' ] } );

	for ( const [ typed, expected ] of [ [ 'oak', 'First now: Post 2' ], [ 'pine', '' ] ] ) {
		const { settings, update, type, heard } = openPreview( {
			words: 'oak',
			start: { preview: found( [ 1, 2 ] ), has_other_weights: true },
			ask: ( { search } ) => search === 'oak' ? found( [ 2, 1 ] ) : new Promise( nothing ),
		} );

		settings.weights.title = 6;
		update();
		mock.timers.tick( 0 );
		await settle();
		type( typed );
		mock.timers.tick( 900 );
		assert.equal( heard(), expected );
	}
} );

test( 'while somebody moves a slider, the results follow, also with an answer that is about the last place of it', async ( { mock } ) => {
	mock.timers.enable( { apis: [ 'setTimeout' ] } );
	const answers = [];
	const { settings, update, results } = openPreview( {
		words: 'oak',
		start: { preview: found( [ 1, 2 ] ), has_other_weights: true },
		ask: () => {
			answers.push( later() );
			return answers.at( -1 ).promise;
		},
	} );

	assert.deepEqual( results(), [ 1, 2 ] );
	settings.weights.title = 6;
	update();
	mock.timers.tick( 0 );
	settings.weights.title = 7;
	update();
	answers[ 0 ].answer( found( [ 2, 1 ] ) );
	await settle();
	assert.deepEqual( results(), [ 2, 1 ] );
} );

test( 'results for other words than those that were typed are not ranked here, because another weight may find those', async ( { mock } ) => {
	mock.timers.enable( { apis: [ 'setTimeout' ] } );
	const cabinets = [ 11, 10, 9, 8, 7, 6, 5, 4, 3, 2, 1 ];
	const corrected = ( ids ) => found( ids, { corrections: [ { typed: 'cabnet', meant: [ 'cabinet' ] } ], has_all: false } );
	const chair = later();
	const { settings, asked, update, results, message } = openPreview( {
		words: 'cabnet',
		start: { preview: corrected( cabinets ) },
		ask: ( { thorough, weights } ) => thorough ? corrected( cabinets ) : weights.content ? chair.promise : corrected( cabinets ),
		rank: ( { posts }, { content } ) => content ? posts.toReversed().map( ( post ) => ( { post, score: 1, parts: {} } ) ) : [],
	} );
	await settle();
	// Nothing could be done here with those that other weights bring to the top.
	assert.deepEqual( asked, [] );

	settings.weights.content = 1;
	update();
	assert.deepEqual( results(), cabinets.slice( 0, 8 ) );

	mock.timers.tick( 0 );
	chair.answer( found( [ 20 ] ) );
	await settle();
	assert.deepEqual( results(), [ 20 ] );
	assert.equal( message(), '' );
} );

test( 'that goes too when the answer with everything is about other words, because a slider was moved before it was asked for', async ( { mock } ) => {
	mock.timers.enable( { apis: [ 'setTimeout' ] } );
	const cabinets = [ 11, 10, 9, 8, 7, 6, 5, 4, 3, 2, 1 ];
	const corrected = found( cabinets, { corrections: [ { typed: 'cabnet', meant: [ 'cabinet' ] } ], has_all: false } );
	const chair = later();
	const { settings, asked, update, type, results } = openPreview( {
		ask: ( { weights } ) => weights.content ? chair.promise : corrected,
		rank: ( { posts }, { content } ) => content ? posts.toReversed().map( ( post ) => ( { post, score: 1, parts: {} } ) ) : [],
	} );

	settings.weights.content = 1;
	type( 'cabnet' );
	mock.timers.tick( 120 );
	settings.weights.content = 0;
	update();
	chair.answer( found( [ 20 ] ) );
	await settle();
	assert.deepEqual( results(), [ 20 ] );
	mock.timers.tick( 0 );
	await settle();
	assert.deepEqual( results(), cabinets.slice( 0, 8 ) );
	assert.deepEqual( asked.map( ( { thorough, weights } ) => [ thorough, weights.content ] ), [ [ false, 1 ], [ true, 0 ], [ false, 0 ] ] );

	settings.weights.content = 1;
	update();
	assert.deepEqual( results(), cabinets.slice( 0, 8 ) );
} );

test( 'fields are called the same as at their sliders', () => {
	const { foundIn } = openPreview( {
		words: 'oak',
		labels: { 'meta:title': 'Title (title)' },
		start: { preview: found( [ 1 ], { labels: { title: 'Title', 'meta:title': 'Title' } } ), has_other_weights: true },
		rank: ( { posts } ) => posts.map( ( post ) => ( { post, score: 3, parts: { title: 2, 'meta:title': 1 } } ) ),
	} );

	assert.deepEqual( foundIn(), [ 'Found in: Title, Title (title)' ] );
} );
