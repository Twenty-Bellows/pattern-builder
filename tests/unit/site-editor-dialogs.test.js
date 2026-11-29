/**
 * The questions the actions of the Site Editor's Patterns list ask: how the one
 * about what the theme lacks is worded, and that a question does not outlive
 * the screen it was asked over.
 */

import { createRoot, flushSync } from '@wordpress/element';

import { TokensQuestion, openDialog } from '../../src/site-editor/dialogs';

jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '../../src/utils/patternConversion', () => ( {} ) );
jest.mock( '../../src/components/PatternCloudPanel', () => ( {} ) );
jest.mock( '../../src/components/PatternDeleteDialog', () => ( {} ) );
jest.mock( '../../src/components/PatternConversionDialog', () => ( {} ) );

const color = ( slug ) => ( { type: 'color', slug, name: slug } );
const said = ( tokens ) => {
	const container = document.createElement( 'div' );
	flushSync( () => {
		createRoot( container ).render(
			<TokensQuestion tokens={ tokens } checked onChange={ () => {} } />
		);
	} );
	return container;
};

describe( 'the question about what the theme lacks', () => {
	it( 'is not asked when the theme lacks nothing', () => {
		expect( said( { addable: [], unknown: [] } ).textContent ).toBe( '' );
		expect( said( undefined ).textContent ).toBe( '' );
	} );

	it( 'asks about one thing in the singular', () => {
		const question = said( { addable: [ color( 'brand' ) ], unknown: [] } );

		expect( question.querySelector( 'label' ).textContent ).toBe(
			'This pattern uses 1 color your theme doesn’t have. Add it to the theme?'
		);
		expect( question.querySelector( 'input' ).checked ).toBe( true );
	} );

	it( 'asks about several in the plural, and names them', () => {
		const question = said( {
			addable: [
				color( 'brand' ),
				{ type: 'fontSize', slug: 'huge', name: 'Huge' },
			],
			unknown: [],
		} );

		expect( question.querySelector( 'label' ).textContent ).toBe(
			'This pattern uses 1 color and 1 font size your theme doesn’t have. Add them to the theme?'
		);
		expect( question.textContent ).toContain( 'brand, Huge' );
	} );

	it( 'says why, and offers nothing, when the theme cannot take them', () => {
		const question = said( {
			addable: [],
			notAddable: [ color( 'brand' ) ],
			reason: 'Your theme has no theme.json, so they can’t be added.',
			unknown: [],
		} );

		expect( question.querySelector( 'input' ) ).toBeNull();
		expect( question.textContent ).toBe(
			'This pattern uses 1 color your theme doesn’t have. Your theme has no theme.json, so they can’t be added.'
		);
	} );

	it( 'names what nothing on the site defines, without offering to add it', () => {
		const question = said( {
			addable: [],
			unknown: [ color( 'gone' ), color( 'lost' ) ],
		} );

		expect( question.querySelector( 'input' ) ).toBeNull();
		expect( question.textContent ).toBe(
			'It uses 2 colors nothing on this site defines, so they can’t be added and will show as the default: gone, lost'
		);
	} );
} );

describe( 'a dialog opened by an action', () => {
	const open = () => {
		let close;
		flushSync( () => {
			close = openDialog( () => <p data-testid="question">Sure?</p> );
		} );
		return close;
	};
	const shown = () => document.querySelectorAll( '[data-testid="question"]' );

	beforeEach( () => jest.useFakeTimers() );
	afterEach( () => {
		jest.useRealTimers();
		window.history.replaceState( null, '', '/' );
	} );

	it( 'closes when it says so, once', () => {
		const close = open();
		expect( shown() ).toHaveLength( 1 );

		flushSync( () => close() );
		flushSync( () => close() );
		expect( shown() ).toHaveLength( 0 );
	} );

	it( 'closes when the person goes Back', () => {
		open();

		flushSync( () => {
			window.dispatchEvent( new window.PopStateEvent( 'popstate' ) );
		} );

		expect( shown() ).toHaveLength( 0 );
	} );

	it( 'closes when the editor moves to another of its screens', () => {
		open();

		flushSync( () => {
			window.history.pushState( null, '', '/?p=%2Fpage' );
			jest.advanceTimersByTime( 300 );
		} );

		expect( shown() ).toHaveLength( 0 );
	} );

	it( 'stays while the person stays', () => {
		open();

		flushSync( () => {
			jest.advanceTimersByTime( 2000 );
		} );

		expect( shown() ).toHaveLength( 1 );
	} );
} );
