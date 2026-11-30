/**
 * Tests for telling the other tabs about a conversion.
 */

// The module is loaded more than once here, so nothing that registers a store comes with it.
jest.mock( '@wordpress/data', () => ( {
	dispatch: jest.fn(),
	select: jest.fn(),
} ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/notices', () => ( { store: 'core/notices' } ) );
jest.mock( '../utils/patternConversion', () => ( {} ) );
jest.mock( '../utils/patternNavigation', () => ( {} ) );

const opened = [];

class FakeChannel {
	constructor( name ) {
		this.name = name;
		this.postMessage = jest.fn();
		opened.push( this );
	}
}

const conversion = {
	previous: { id: 12, name: '12', source: 'user' },
	pattern: { id: 'acme/hero', name: 'acme/hero', source: 'theme' },
	posts: [],
};

/**
 * A fresh copy of the module, as each bundle and script module on a page has its own.
 *
 * @return {Object} The module.
 */
function loadCopy() {
	let copy;
	jest.isolateModules( () => {
		copy = require( '../utils/conversionBroadcast' );
	} );
	return copy;
}

beforeEach( () => {
	opened.length = 0;
	delete window.patternBuilderConversionChannel;
	window.BroadcastChannel = FakeChannel;
	window.patternBuilderSettings = { siteUrl: 'https://example.test/one/' };
} );

describe( 'announceConversion', () => {
	it( 'posts on a channel named after the site', () => {
		loadCopy().announceConversion( conversion );

		expect( opened ).toHaveLength( 1 );
		expect( opened[ 0 ].name ).toBe(
			'pattern-builder:https://example.test/one/'
		);
		expect( opened[ 0 ].postMessage ).toHaveBeenCalledWith( {
			type: 'pattern-builder/converted',
			conversion,
		} );
	} );

	it( 'shares one channel between every copy of the module in a tab', () => {
		loadCopy().announceConversion( conversion );
		loadCopy().announceConversion( conversion );

		// A second channel in the same tab would hear the first, and apply the conversion here twice.
		expect( opened ).toHaveLength( 1 );
		expect( opened[ 0 ].postMessage ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'does nothing where the site is not known', () => {
		window.patternBuilderSettings = {};

		loadCopy().announceConversion( conversion );

		expect( opened ).toHaveLength( 0 );
	} );
} );
