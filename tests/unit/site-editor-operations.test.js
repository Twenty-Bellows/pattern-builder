/**
 * What the actions of the Site Editor's Patterns list ask of the server: the
 * request each one makes, what it tells the person, and that the list is read
 * again afterwards.
 */

import apiFetch from '@wordpress/api-fetch';
import { dispatch, select } from '@wordpress/data';

import {
	copyPatternToTheme,
	countTokens,
	deletePattern,
	duplicatePattern,
	duplicateTitle,
	getConversionPreview,
	getInstances,
	getThemeTokens,
	movePatternToSite,
	movePatternToTheme,
	notifyError,
	previewNeedsAsking,
	renamePattern,
} from '../../src/site-editor/operations';
import {
	discardUnsavedEdits,
	findUnsavedReferences,
	syncEditorAfterConversion,
} from '../../src/utils/patternConversion';
import { announceConversion } from '../../src/utils/conversionBroadcast';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/data', () => ( {
	dispatch: jest.fn(),
	select: jest.fn(),
} ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/notices', () => ( { store: 'core/notices' } ) );
jest.mock( '@wordpress/blocks', () => ( { createBlock: jest.fn() } ) );
jest.mock( '../../src/utils/patternConversion', () => {
	const actual = jest.requireActual( '../../src/utils/patternConversion' );

	return {
		conversionOf: actual.conversionOf,
		countMovedPlaces: actual.countMovedPlaces,
		withUnsavedPlaces: actual.withUnsavedPlaces,
		discardUnsavedEdits: jest.fn(),
		findUnsavedReferences: jest.fn( () => [] ),
		syncEditorAfterConversion: jest.fn( () => [] ),
	};
} );
jest.mock( '../../src/utils/conversionBroadcast', () => ( {
	announceConversion: jest.fn(),
} ) );

const notices = {
	createSuccessNotice: jest.fn(),
	createErrorNotice: jest.fn(),
	createWarningNotice: jest.fn(),
};
const core = {
	invalidateResolution: jest.fn(),
	invalidateResolutionForStoreSelector: jest.fn(),
};
// The lists the editor has asked for, as the store remembers them.
const asked = new Map( [
	[ [ 'postType', 'wp_block', { per_page: -1 } ], {} ],
	[ [ 'postType', 'pb_pattern' ], {} ],
	[ [ 'postType', 'page', { per_page: 20 } ], {} ],
	[ [ 'taxonomy', 'wp_pattern_category' ], {} ],
] );
const theme = {
	id: 'acme/hero',
	name: 'acme/hero',
	title: 'Hero',
	source: 'theme',
};

beforeEach( () => {
	jest.clearAllMocks();
	dispatch.mockImplementation( ( store ) =>
		store === 'core' ? core : notices
	);
	select.mockImplementation( () => ( {
		getCachedResolvers: () => ( { getEntityRecords: asked } ),
	} ) );
} );

const expectListRefreshed = () => {
	expect( core.invalidateResolutionForStoreSelector ).toHaveBeenCalledWith(
		'getBlockPatterns'
	);
	// The lists of patterns, and no other list the editor holds.
	expect( core.invalidateResolutionForStoreSelector ).toHaveBeenCalledTimes(
		1
	);
	expect( core.invalidateResolution.mock.calls ).toEqual( [
		[ 'getEntityRecords', [ 'postType', 'wp_block', { per_page: -1 } ] ],
		[ 'getEntityRecords', [ 'postType', 'pb_pattern' ] ],
	] );
};

describe( 'renamePattern', () => {
	it( 'sends the title and nothing else, in WordPress’s words', async () => {
		apiFetch.mockResolvedValue( {} );

		await renamePattern( theme, 'Bigger hero' );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/pattern-builder/v1/patterns/acme/hero',
			method: 'PUT',
			data: { title: 'Bigger hero' },
		} );
		expect( notices.createSuccessNotice ).toHaveBeenCalledWith(
			'Name updated',
			{ type: 'snackbar' }
		);
		expectListRefreshed();
	} );

	it( 'leaves a refusal to whoever asked', async () => {
		apiFetch.mockRejectedValue( { message: 'This file is a program.' } );

		await expect( renamePattern( theme, 'x' ) ).rejects.toEqual( {
			message: 'This file is a program.',
		} );
		expect( notices.createSuccessNotice ).not.toHaveBeenCalled();
	} );
} );

describe( 'duplicatePattern', () => {
	it( 'starts from the title WordPress gives a duplicate', () => {
		expect( duplicateTitle( 'Hero' ) ).toBe( 'Hero (Copy)' );
	} );

	it( 'asks the server for a duplicate of the theme pattern', async () => {
		apiFetch.mockResolvedValue( { id: 'acme/hero-copy' } );

		await duplicatePattern( theme, 'Hero (Copy)' );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/pattern-builder/v1/patterns',
			method: 'POST',
			data: { duplicateOf: 'acme/hero', title: 'Hero (Copy)' },
		} );
		expect( notices.createSuccessNotice ).toHaveBeenCalledWith(
			'"Hero (Copy)" duplicated.',
			{ type: 'snackbar' }
		);
		expectListRefreshed();
	} );
} );

describe( 'deletePattern', () => {
	it( 'asks where the pattern is used first', () => {
		getInstances( theme );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/pattern-builder/v1/instances?type=theme&id=acme%2Fhero',
		} );
	} );

	it( 'deletes one nothing uses without saying it was confirmed', async () => {
		apiFetch.mockResolvedValue( {} );

		await deletePattern( theme, false );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/pattern-builder/v1/patterns/acme/hero?force=true',
			method: 'DELETE',
		} );
		expect( notices.createSuccessNotice ).toHaveBeenCalledWith(
			'"Hero" deleted.',
			{ type: 'snackbar' }
		);
		expectListRefreshed();
	} );

	it( 'says so when the person was shown where it is used', async () => {
		apiFetch.mockResolvedValue( {} );

		await deletePattern( theme, true );

		expect( apiFetch.mock.calls[ 0 ][ 0 ].path ).toBe(
			'/pattern-builder/v1/patterns/acme/hero?force=true&confirmed=true'
		);
	} );
} );

describe( 'moving between the theme and the site', () => {
	it( 'asks what a move would touch', async () => {
		apiFetch.mockResolvedValue( {
			blockers: [],
			files: [],
			posts: [],
			postTotal: 0,
		} );

		await getConversionPreview( 'user', 12 );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/pattern-builder/v1/conversion?type=user&id=12',
		} );
	} );

	it( 'adds the places only this editor holds unsaved', async () => {
		apiFetch.mockResolvedValue( {
			blockers: [],
			files: [],
			posts: [],
			postTotal: 0,
		} );
		findUnsavedReferences.mockReturnValueOnce( [
			{ kind: 'postType', name: 'page', key: 5, title: 'Draft' },
			{ kind: 'postType', name: 'pb_pattern', key: 'acme/x', title: 'X' },
		] );

		const preview = await getConversionPreview( 'theme', 'acme/hero' );

		expect( findUnsavedReferences ).toHaveBeenCalledWith( {
			id: 'acme/hero',
			name: 'acme/hero',
			source: 'theme',
		} );
		// A theme pattern going to the database is stopped by an unsaved theme file.
		expect( preview.blockers ).toEqual( [
			{ kind: 'unsaved', key: 'pb_pattern:acme/x', title: 'X' },
		] );
		expect( preview.unsaved.map( ( record ) => record.key ) ).toEqual( [
			5,
		] );
		expect( previewNeedsAsking( { ...preview, blockers: [] } ) ).toBe(
			true
		);
	} );

	it( 'has something to ask only when the pattern is in use or cannot move', () => {
		const nothing = { blockers: [], files: [], posts: [], postTotal: 0 };

		expect( previewNeedsAsking( nothing ) ).toBe( false );
		expect( previewNeedsAsking( { ...nothing, postTotal: 3 } ) ).toBe(
			true
		);
		expect(
			previewNeedsAsking( { ...nothing, files: [ { file: 'a' } ] } )
		).toBe( true );
		expect(
			previewNeedsAsking( { ...nothing, blockers: [ { file: 'a' } ] } )
		).toBe( true );
	} );

	it( 'moves a theme pattern to the site and brings the editor up to date', async () => {
		const converted = { id: 40, source: 'user', synced: true };
		apiFetch.mockResolvedValue( converted );

		await movePatternToSite( theme );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/pattern-builder/v1/patterns/acme/hero',
			method: 'PUT',
			data: { source: 'user' },
		} );
		const conversion = {
			previous: { id: 'acme/hero', name: 'acme/hero', source: 'theme' },
			pattern: {
				id: 40,
				name: undefined,
				source: 'user',
				synced: true,
			},
			posts: [],
		};
		expect( syncEditorAfterConversion ).toHaveBeenCalledWith( conversion );
		expect( discardUnsavedEdits ).toHaveBeenCalledWith(
			conversion.previous
		);
		expect( announceConversion ).toHaveBeenCalledWith( conversion );
		expect( notices.createSuccessNotice ).toHaveBeenCalledWith(
			'"Hero" moved to the site.',
			{ type: 'snackbar' }
		);
	} );

	it( 'moves a site pattern to the theme, and says how many places followed it', async () => {
		apiFetch.mockResolvedValue( {
			id: 'acme/mine',
			name: 'acme/mine',
			source: 'theme',
			repointed: {
				posts: [ { id: 5, postType: 'page' } ],
				files: [ 'a' ],
			},
		} );

		await movePatternToTheme( { id: 12, title: 'Mine' } );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/pattern-builder/v1/patterns',
			method: 'POST',
			data: { fromWpBlock: 12 },
		} );
		expect( syncEditorAfterConversion ).toHaveBeenCalledWith( {
			previous: { id: 12, name: 12, source: 'user' },
			pattern: {
				id: 'acme/mine',
				name: 'acme/mine',
				source: 'theme',
				synced: false,
			},
			posts: [ { id: 5, postType: 'page' } ],
		} );
		expect( notices.createSuccessNotice ).toHaveBeenCalledWith(
			'"Mine" moved to the theme. 2 places that used it now point at it there.',
			{ type: 'snackbar' }
		);
	} );

	it( 'counts an unsaved place the editor repointed, once even where the server rewrote it too', async () => {
		apiFetch.mockResolvedValue( {
			id: 'acme/mine',
			name: 'acme/mine',
			source: 'theme',
			repointed: { posts: [ { id: 5, postType: 'page' } ], files: [] },
		} );
		syncEditorAfterConversion.mockReturnValueOnce( [
			{ kind: 'postType', name: 'page', key: 5 },
			{ kind: 'postType', name: 'post', key: 9 },
		] );

		await movePatternToTheme( { id: 12, title: 'Mine' } );

		expect( notices.createSuccessNotice ).toHaveBeenCalledWith(
			'"Mine" moved to the theme. 2 places that used it now point at it there.',
			{ type: 'snackbar' }
		);
	} );

	it( 'adds what the theme lacks before the pattern arrives, when asked to', async () => {
		apiFetch.mockResolvedValue( { id: 'acme/mine', source: 'theme' } );

		await movePatternToTheme(
			{ id: 12, title: 'Mine' },
			{ addTokens: true }
		);

		expect( apiFetch.mock.calls.map( ( [ call ] ) => call ) ).toEqual( [
			{
				path: '/pattern-builder/v1/theme-tokens',
				method: 'POST',
				data: { type: 'user', id: '12' },
			},
			{
				path: '/pattern-builder/v1/patterns',
				method: 'POST',
				data: { fromWpBlock: 12 },
			},
		] );
	} );

	it( 'does not move a pattern whose colors could not be added', async () => {
		apiFetch.mockRejectedValueOnce( {
			message: 'The theme is read-only.',
		} );

		await expect(
			movePatternToTheme( { id: 12, title: 'Mine' }, { addTokens: true } )
		).rejects.toEqual( { message: 'The theme is read-only.' } );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'copyPatternToTheme', () => {
	const plugin = { name: 'shop/banner', title: 'Banner' };

	it( 'asks what the theme lacks by the pattern’s registered name', () => {
		getThemeTokens( 'plugin', 'shop/banner' );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/pattern-builder/v1/theme-tokens?type=plugin&id=shop%2Fbanner',
		} );
	} );

	it( 'copies it, and says how many patterns came with it', async () => {
		apiFetch.mockResolvedValue( {
			created: true,
			copied: [ 'a', 'b', 'c' ],
		} );

		await copyPatternToTheme( plugin );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/pattern-builder/v1/patterns',
			method: 'POST',
			data: { fromPlugin: 'shop/banner' },
		} );
		expect( notices.createSuccessNotice ).toHaveBeenCalledWith(
			'Copied into your theme, with the 2 patterns it uses.',
			{ type: 'snackbar' }
		);
		expectListRefreshed();
	} );

	it( 'says when the theme already has the copy', async () => {
		apiFetch.mockResolvedValue( { created: false } );

		await copyPatternToTheme( plugin );

		expect( notices.createSuccessNotice ).toHaveBeenCalledWith(
			'Already in your theme.',
			{ type: 'snackbar' }
		);
	} );

	it( 'names the patterns the copy places that nothing registers', async () => {
		apiFetch.mockResolvedValue( {
			created: true,
			copied: [ 'a' ],
			unresolved: [ 'gone/one', 'gone/two' ],
		} );

		await copyPatternToTheme( plugin );

		expect( notices.createErrorNotice ).toHaveBeenCalledWith(
			'The copy places patterns nothing on this site registers, so they render as nothing: gone/one, gone/two',
			{ type: 'snackbar' }
		);
	} );
} );

describe( 'what a write into the theme could not take with it', () => {
	it( 'is said after a move, in the words the plugin’s own screen uses', async () => {
		apiFetch.mockResolvedValue( {
			id: 'acme/mine',
			source: 'theme',
			removed: {
				messages: [ 'A Query Loop no longer names its posts.' ],
			},
		} );

		await movePatternToTheme( { id: 12, title: 'Mine' } );

		expect( notices.createWarningNotice ).toHaveBeenCalledWith(
			'The pattern is in the theme without what its blocks took from this site, so it can look different there. A Query Loop no longer names its posts.',
			{ id: 'pattern-builder-removed', type: 'snackbar' }
		);
	} );

	it( 'names the categories a copy left with the plugin', async () => {
		apiFetch.mockResolvedValue( {
			created: true,
			copied: [ 'a' ],
			categoriesLeft: [ 'shop/banners' ],
		} );

		await copyPatternToTheme( { name: 'shop/banner', title: 'Banner' } );

		expect( notices.createWarningNotice ).toHaveBeenCalledWith(
			'A theme pattern can’t be filed under these categories, which are still the plugin’s: shop/banners',
			{ type: 'snackbar', id: 'pattern-builder-categories-left' }
		);
	} );

	it( 'says nothing when nothing stayed behind', async () => {
		apiFetch.mockResolvedValue( { created: true, copied: [ 'a' ] } );

		await copyPatternToTheme( { name: 'shop/banner', title: 'Banner' } );

		expect( notices.createWarningNotice ).not.toHaveBeenCalled();
	} );
} );

describe( 'countTokens', () => {
	const of = ( ...types ) => types.map( ( type ) => ( { type } ) );

	it( 'counts what the theme lacks in words', () => {
		expect( countTokens( of( 'color' ) ) ).toBe( '1 color' );
		expect( countTokens( of( 'color', 'color', 'fontSize' ) ) ).toBe(
			'2 colors and 1 font size'
		);
		expect(
			countTokens(
				of( 'fontFamily', 'spacing', 'gradient', 'spacing', 'color' )
			)
		).toBe( '1 color, 1 gradient, 2 spacing sizes and 1 font family' );
		expect( countTokens( [] ) ).toBe( '' );
	} );
} );

describe( 'notifyError', () => {
	it( 'uses the server’s message, and the fallback when it gave none worth showing', () => {
		notifyError(
			{ message: 'The parent theme owns this file.' },
			'Failed.'
		);
		notifyError( { code: 'unknown_error', message: 'Unknown' }, 'Failed.' );
		notifyError( undefined, 'Failed.' );

		expect(
			notices.createErrorNotice.mock.calls.map( ( [ text ] ) => text )
		).toEqual( [
			'The parent theme owns this file.',
			'Failed.',
			'Failed.',
		] );
	} );
} );
