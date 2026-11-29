/**
 * Tests for the Categories control of a theme pattern: what it suggests, when it offers
 * to add a category to the theme, and how its tokens become category slugs.
 */

import apiFetch from '@wordpress/api-fetch';

import {
	addOffer,
	addThemeCategory,
	categoryLabel,
	categorySuggestions,
	findCategory,
	resolveTokens,
	unloadedCategoriesNotice,
	withCategory,
} from '../utils/themeCategories';

jest.mock( '@wordpress/api-fetch' );

const REGISTERED = [
	{ name: 'featured', label: 'Featured' },
	{ name: 'call-to-action', label: 'Call to action' },
	{ name: 'pricing', label: 'Pricing' },
];

describe( 'findCategory', () => {
	it( 'finds a category by its label, whatever the case', () => {
		expect( findCategory( ' call TO action ', REGISTERED )?.name ).toBe(
			'call-to-action'
		);
	} );

	it( 'finds a category by its slug', () => {
		expect( findCategory( 'call-to-action', REGISTERED )?.label ).toBe(
			'Call to action'
		);
	} );

	it( 'finds nothing for a new name, an empty one, or before the list has loaded', () => {
		expect( findCategory( 'Case studies', REGISTERED ) ).toBeUndefined();
		expect( findCategory( '  ', REGISTERED ) ).toBeUndefined();
		expect( findCategory( 'Featured', undefined ) ).toBeUndefined();
	} );
} );

describe( 'categoryLabel', () => {
	it( 'is the registered label', () => {
		expect( categoryLabel( 'call-to-action', REGISTERED ) ).toBe(
			'Call to action'
		);
	} );

	it( 'is the slug for a category nothing registers', () => {
		expect( categoryLabel( 'left-over', REGISTERED ) ).toBe( 'left-over' );
		expect( categoryLabel( 'left-over', undefined ) ).toBe( 'left-over' );
	} );
} );

describe( 'categorySuggestions', () => {
	it( 'suggests every registered category the pattern is not in', () => {
		expect( categorySuggestions( REGISTERED, [ 'featured' ] ) ).toEqual( [
			'Call to action',
			'Pricing',
		] );
	} );

	it( 'suggests nothing before the list has loaded', () => {
		expect( categorySuggestions( undefined, [] ) ).toEqual( [] );
	} );
} );

describe( 'addOffer', () => {
	it( 'offers a name that matches no category as a new one for the theme', () => {
		expect( addOffer( ' Case studies ', REGISTERED ) ).toBe(
			'Add "Case studies" to the theme'
		);
	} );

	it( 'offers nothing for a name there already is, by label or by slug', () => {
		expect( addOffer( 'pricing', REGISTERED ) ).toBe( '' );
		expect( addOffer( 'Call To Action', REGISTERED ) ).toBe( '' );
		expect( addOffer( 'call-to-action', REGISTERED ) ).toBe( '' );
	} );

	it( 'offers nothing while nothing has been typed', () => {
		expect( addOffer( '', REGISTERED ) ).toBe( '' );
		expect( addOffer( '   ', REGISTERED ) ).toBe( '' );
		expect( addOffer( undefined, REGISTERED ) ).toBe( '' );
	} );

	it( 'still offers part of an existing name, which may be a name of its own', () => {
		expect( addOffer( 'Pric', REGISTERED ) ).toBe(
			'Add "Pric" to the theme'
		);
	} );
} );

describe( 'resolveTokens', () => {
	const offers = { 'Add "Case studies" to the theme': 'Case studies' };

	it( 'keeps the slugs the pattern carried, registered or not', () => {
		expect(
			resolveTokens(
				[ 'featured', 'left-over' ],
				[ 'featured', 'left-over' ],
				REGISTERED
			)
		).toEqual( { categories: [ 'featured', 'left-over' ], add: '' } );
	} );

	it( 'turns a chosen label into its slug', () => {
		expect(
			resolveTokens(
				[ 'featured', 'Call to action' ],
				[ 'featured' ],
				REGISTERED
			)
		).toEqual( {
			categories: [ 'featured', 'call-to-action' ],
			add: '',
		} );
	} );

	it( 'takes the offer out of the tokens and reports what to add', () => {
		expect(
			resolveTokens(
				[ 'featured', 'Add "Case studies" to the theme' ],
				[ 'featured' ],
				REGISTERED,
				offers
			)
		).toEqual( { categories: [ 'featured' ], add: 'Case studies' } );
	} );

	it( 'drops a token that names nothing', () => {
		expect(
			resolveTokens(
				[ 'featured', 'Nonsense' ],
				[ 'featured' ],
				REGISTERED
			)
		).toEqual( { categories: [ 'featured' ], add: '' } );
	} );

	it( 'does not file a pattern under a category twice', () => {
		expect(
			resolveTokens( [ 'pricing', 'Pricing' ], [ 'pricing' ], REGISTERED )
		).toEqual( { categories: [ 'pricing' ], add: '' } );
	} );

	it( 'reads the token objects the field can hand back', () => {
		expect(
			resolveTokens( [ { value: 'Pricing' } ], [], REGISTERED )
		).toEqual( { categories: [ 'pricing' ], add: '' } );
	} );

	it( 'is an empty list for no tokens', () => {
		expect( resolveTokens( undefined, undefined, REGISTERED ) ).toEqual( {
			categories: [],
			add: '',
		} );
	} );
} );

describe( 'withCategory', () => {
	it( 'adds to the categories there are now, not to an earlier list', () => {
		// "featured" was removed while the request was out: it does not come back.
		expect( withCategory( [ 'pricing' ], 'case-studies' ) ).toEqual( [
			'pricing',
			'case-studies',
		] );
	} );

	it( 'files a pattern under a category once', () => {
		expect(
			withCategory( [ 'case-studies', 'pricing' ], 'case-studies' )
		).toEqual( [ 'pricing', 'case-studies' ] );
		expect( withCategory( undefined, 'pricing' ) ).toEqual( [ 'pricing' ] );
	} );
} );

describe( 'addThemeCategory', () => {
	it( 'posts the label to the plugin’s route', async () => {
		apiFetch.mockResolvedValue( { category: { name: 'pricing' } } );

		await expect( addThemeCategory( 'Pricing' ) ).resolves.toEqual( {
			category: { name: 'pricing' },
		} );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/pattern-builder/v1/categories',
			method: 'POST',
			data: { label: 'Pricing' },
		} );
	} );
} );

describe( 'unloadedCategoriesNotice', () => {
	afterEach( () => {
		delete window.patternBuilderSettings;
	} );

	it( 'is empty when the page was printed without it', () => {
		expect( unloadedCategoriesNotice() ).toBe( '' );
	} );

	it( 'is what the server said', () => {
		window.patternBuilderSettings = {
			categoriesNote: 'Add this line to functions.php.',
		};

		expect( unloadedCategoriesNotice() ).toBe(
			'Add this line to functions.php.'
		);
	} );
} );
