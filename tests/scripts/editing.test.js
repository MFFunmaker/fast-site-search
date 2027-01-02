/**
 * The checkbox "Leave this out of the search" in quick edit and in the block editor.
 */
const { test, beforeEach } = require( 'node:test' );
const assert = require( 'node:assert/strict' );

const FIELD = 'ikes_fast_site_search_left_out';

const load = ( name ) => {
	delete require.cache[ require.resolve( `../../assets/editing/${ name }.js` ) ];
	require( `../../assets/editing/${ name }.js` );
};

beforeEach( () => ( globalThis.window = globalThis ) );

/* Quick edit */

const open = ( line, ofLine ) => {
	const checkbox = { checked: ! ofLine };
	const column = { id: FIELD, removeAttribute: ( name ) => delete column[ name ] };
	const opened = [];

	globalThis.document = {
		getElementById: ( id ) => id === FIELD ? column : null,
		querySelector: ( selector ) => ( {
			[ `#edit-7 input[name="${ FIELD }"]` ]: checkbox,
			[ `#inline_7 .${ FIELD }` ]: ofLine === undefined ? null : { textContent: ofLine ? '1' : '0' },
		} )[ selector ] ?? null,
	};
	globalThis.inlineEditPost = {
		getId: () => '7',
		edit( ...all ) {
			opened.push( this, ...all );
			return false;
		},
	};
	load( 'quick-edit' );

	assert.equal( globalThis.inlineEditPost.edit( line ), false );
	assert.deepEqual( opened, [ globalThis.inlineEditPost, line ] );

	return { checkbox, column };
};

test( 'quick edit shows whether the post of this line is left out', () => {
	for ( const line of [ 7, '7', { tagName: 'TR' } ] ) {
		assert.equal( open( line, true ).checkbox.checked, true );
		assert.equal( open( line, false ).checkbox.checked, false );
	}

	assert.equal( open( 7 ).checkbox.checked, false );
} );

test( 'quick edit opens where there is no checkbox', () => {
	open( 8, true );
} );

test( 'WordPress does not find the hidden column, or it would keep its name with the user', () => {
	assert.equal( 'id' in open( 7, true ).column, false );
} );

test( 'bulk edit does not go on with what was chosen for other posts and cancelled', () => {
	const choice = { value: '1' };
	const started = [];

	globalThis.document = {
		getElementById: () => null,
		querySelector: ( selector ) => selector === `#bulk-edit select[name="${ FIELD }"]` ? choice : null,
	};
	globalThis.inlineEditPost = {
		setBulk() {
			started.push( this, choice.value );
			return false;
		},
	};
	load( 'quick-edit' );

	assert.equal( globalThis.inlineEditPost.setBulk(), false );
	assert.deepEqual( started, [ globalThis.inlineEditPost, '' ] );
} );

/* The block editor */

const inEditor = ( post, place ) => {
	const edits = [];
	let render;

	globalThis.wp = {
		element: { createElement: ( type, props, ...children ) => ( { type, props, children } ) },
		components: { CheckboxControl: 'checkbox' },
		i18n: { __: ( text ) => text },
		data: {
			useSelect: ( select ) => select( ( store ) => ( { 'core/editor': { getEditedPostAttribute: ( name ) => post[ name ] } } )[ store ] ),
			useDispatch: ( store ) => ( { 'core/editor': { editPost: ( edit ) => edits.push( edit ) } } )[ store ],
		},
		plugins: { registerPlugin: ( name, plugin ) => ( render = plugin.render ) },
		...place,
	};
	load( 'block-editor' );

	return { shown: render(), edits };
};

const places = [ { editor: { PluginPostStatusInfo: 'status' } }, { editor: {}, editPost: { PluginPostStatusInfo: 'status' } } ];

test( 'the block editor shows and changes whether a post is left out', () => {
	for ( const place of places ) {
		for ( const isLeftOut of [ true, false ] ) {
			const { shown, edits } = inEditor( { [ FIELD ]: isLeftOut }, place );
			const [ { type, props } ] = shown.children;

			assert.equal( shown.type, 'status' );
			assert.equal( type, 'checkbox' );
			assert.equal( props.checked, isLeftOut );

			props.onChange( ! isLeftOut );
			assert.deepEqual( edits, [ { [ FIELD ]: ! isLeftOut } ] );
		}
	}
} );

test( 'the block editor shows nothing for what nobody searches', () => {
	assert.equal( inEditor( {}, places[ 0 ] ).shown, false );
} );
