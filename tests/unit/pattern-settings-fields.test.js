/**
 * The script modules behind a theme pattern's settings on WordPress 7.2: the JavaScript
 * half of the fields the editor's settings sidebar lists, and of the actions in the menu
 * beside the pattern's name.
 */

import { addAction, removeAction } from '@wordpress/hooks';

let fields;
let actions;
let PATTERN_ACTION_HOOK;

beforeAll( () => {
	/*
	 * `@wordpress/core-data` reaches `@wordpress/sync`, which reads `TextEncoder` at module
	 * scope; jsdom does not expose it. Setting it before the require keeps the polyfill to
	 * this suite rather than the shared Jest config.
	 */
	global.TextEncoder = global.TextEncoder || require( 'util' ).TextEncoder;
	global.TextDecoder = global.TextDecoder || require( 'util' ).TextDecoder;

	fields = require( '../../src/site-editor/pattern-settings-fields' ).default;
	( {
		default: actions,
		PATTERN_ACTION_HOOK,
	} = require( '../../src/site-editor/pattern-actions' ) );
} );

const record = {
	id: 'acme/hero',
	name: 'acme/hero',
	synced: true,
	postTypes: [ 'page', 'event' ],
};

describe( 'the fields module', () => {
	it( 'adds to fields the server registered, and to no other', () => {
		expect( Object.keys( fields ).sort() ).toEqual( [
			'blockTypes',
			'categories',
			'inserter',
			'pattern-slug',
			'postTypes',
			'synced',
			'templateTypes',
		] );
	} );

	it( 'reads the slug out of the pattern’s name, and writes it back into it', () => {
		const slug = fields[ 'pattern-slug' ];

		expect( slug.getValue( { item: record } ) ).toBe( 'hero' );
		expect( slug.setValue( { item: record, value: 'Big Hero' } ) ).toEqual(
			{ name: 'acme/big-hero' }
		);
	} );

	it( 'shows a pattern in the inserter unless its file says otherwise', () => {
		expect( fields.inserter.getValue( { item: record } ) ).toBe( true );
		expect(
			fields.inserter.getValue( { item: { inserter: false } } )
		).toBe( false );
		expect( fields.synced.getValue( { item: record } ) ).toBe( true );
	} );

	it( 'shows the post types a pattern is a starter for by their labels', () => {
		const field = { elements: [ { value: 'page', label: 'Page' } ] };

		expect( fields.postTypes.render( { item: record, field } ) ).toBe(
			'Page, event'
		);
		expect( fields.postTypes.render( { item: {}, field } ) ).toBe( '' );
	} );

	it( 'gives the categories a control and a way to show them', () => {
		expect( typeof fields.categories.Edit ).toBe( 'function' );
		expect( typeof fields.categories.render ).toBe( 'function' );
	} );

	it( 'suggests the template types WordPress has', () => {
		expect(
			fields.templateTypes.elements.map( ( element ) => element.value )
		).toEqual(
			expect.arrayContaining( [ 'front-page', 'single', '404' ] )
		);
	} );
} );

describe( 'a theme pattern’s own actions', () => {
	const heard = [];

	beforeEach( () => {
		heard.length = 0;
		addAction( PATTERN_ACTION_HOOK, 'test', ( action ) =>
			heard.push( action )
		);
	} );

	afterEach( () => removeAction( PATTERN_ACTION_HOOK, 'test' ) );

	it( 'hand each action to the pattern’s editor, which does it', () => {
		for ( const action of [
			'duplicate',
			'export-json',
			'export-markup',
			'convert',
			'delete',
		] ) {
			actions[ `pattern-builder-${ action }` ].callback( [ record ] );
		}

		expect( heard ).toEqual( [
			'duplicate',
			'export-json',
			'export-markup',
			'convert',
			'delete',
		] );
	} );
} );
