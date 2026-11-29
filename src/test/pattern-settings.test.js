/**
 * Tests for a pattern's settings: which a kind of pattern has, and how each is read from
 * its record and written back.
 */

import {
	PATTERN_SETTINGS,
	SITE_PATTERN,
	THEME_PATTERN,
	editForSetting,
	hasSetting,
	postTypeLabel,
	postTypesFromTokens,
	readSetting,
	settingsFor,
} from '../utils/patternSettings';

const THEME_RECORD = {
	id: 'simple-theme/hero',
	name: 'simple-theme/hero',
	title: { raw: 'Hero', rendered: 'Hero' },
	description: 'A hero.',
	categories: [ 'banner' ],
	keywords: [ 'intro' ],
	blockTypes: [ 'core/post-content' ],
	postTypes: [ 'page' ],
	templateTypes: [ 'front-page' ],
	inserter: false,
	synced: true,
	viewportWidth: 1400,
	additionalMetadata: '@package simple-theme',
};

const SITE_RECORD = {
	id: 12,
	slug: 'hero',
	title: { raw: 'Hero' },
	excerpt: { raw: 'A hero.', rendered: '<p>A hero.</p>' },
	meta: { footnotes: '' },
	wp_pattern_sync_status: '',
};

describe( 'which settings a pattern has', () => {
	it( 'gives a theme pattern every setting, the main six first', () => {
		expect( settingsFor( THEME_PATTERN ) ).toEqual( [
			'title',
			'description',
			'categories',
			'synced',
			'inserter',
			'postTypes',
			'keywords',
			'viewportWidth',
			'blockTypes',
			'templateTypes',
			'slug',
			'additionalMetadata',
		] );
	} );

	it( 'gives a site pattern the ones a post can hold', () => {
		expect( settingsFor( SITE_PATTERN ) ).toEqual( [
			'title',
			'description',
			'synced',
			'slug',
		] );
		expect( hasSetting( SITE_PATTERN, 'inserter' ) ).toBe( false );
		expect( hasSetting( SITE_PATTERN, 'categories' ) ).toBe( false );
	} );

	it( 'folds away the four the design names, the slug and the header’s other lines', () => {
		expect(
			PATTERN_SETTINGS.filter( ( setting ) => setting.fold ).map(
				( setting ) => setting.key
			)
		).toEqual( [
			'keywords',
			'viewportWidth',
			'blockTypes',
			'templateTypes',
			'slug',
			'additionalMetadata',
		] );
	} );

	it( 'names the header of the pattern file each setting is written to', () => {
		expect(
			Object.fromEntries(
				PATTERN_SETTINGS.filter( ( setting ) => setting.header ).map(
					( setting ) => [ setting.key, setting.header ]
				)
			)
		).toEqual( {
			title: 'Title',
			description: 'Description',
			categories: 'Categories',
			synced: 'Synced',
			inserter: 'Inserter',
			postTypes: 'Post Types',
			keywords: 'Keywords',
			viewportWidth: 'Viewport Width',
			blockTypes: 'Block Types',
			templateTypes: 'Template Types',
			slug: 'Slug',
		} );
	} );
} );

describe( 'a theme pattern’s settings', () => {
	const read = ( key ) => readSetting( THEME_RECORD, THEME_PATTERN, key );
	const edit = ( key, value ) =>
		editForSetting( THEME_RECORD, THEME_PATTERN, key, value );

	it( 'reads each from the field named after its header', () => {
		expect( read( 'title' ) ).toBe( 'Hero' );
		expect( read( 'description' ) ).toBe( 'A hero.' );
		expect( read( 'categories' ) ).toEqual( [ 'banner' ] );
		expect( read( 'synced' ) ).toBe( true );
		expect( read( 'inserter' ) ).toBe( false );
		expect( read( 'postTypes' ) ).toEqual( [ 'page' ] );
		expect( read( 'keywords' ) ).toEqual( [ 'intro' ] );
		expect( read( 'viewportWidth' ) ).toBe( 1400 );
		expect( read( 'blockTypes' ) ).toEqual( [ 'core/post-content' ] );
		expect( read( 'templateTypes' ) ).toEqual( [ 'front-page' ] );
		expect( read( 'slug' ) ).toBe( 'hero' );
		expect( read( 'additionalMetadata' ) ).toBe( '@package simple-theme' );
	} );

	it( 'reads a title that has been edited, which the editor holds as text', () => {
		expect(
			readSetting( { title: 'Edited' }, THEME_PATTERN, 'title' )
		).toBe( 'Edited' );
	} );

	it( 'shows a pattern in the inserter unless its file says otherwise', () => {
		expect( readSetting( {}, THEME_PATTERN, 'inserter' ) ).toBe( true );
	} );

	it( 'writes each back to the same field', () => {
		expect( edit( 'title', 'New' ) ).toEqual( { title: 'New' } );
		expect( edit( 'description', 'New' ) ).toEqual( {
			description: 'New',
		} );
		expect( edit( 'categories', [ 'text' ] ) ).toEqual( {
			categories: [ 'text' ],
		} );
		expect( edit( 'synced', false ) ).toEqual( { synced: false } );
		expect( edit( 'inserter', true ) ).toEqual( { inserter: true } );
		expect( edit( 'postTypes', [ 'post' ] ) ).toEqual( {
			postTypes: [ 'post' ],
		} );
		expect( edit( 'keywords', [ 'a' ] ) ).toEqual( { keywords: [ 'a' ] } );
		expect( edit( 'blockTypes', [] ) ).toEqual( { blockTypes: [] } );
		expect( edit( 'templateTypes', [ 'page' ] ) ).toEqual( {
			templateTypes: [ 'page' ],
		} );
	} );

	it( 'writes a viewport width as a number, and none as null', () => {
		expect( edit( 'viewportWidth', '1200' ) ).toEqual( {
			viewportWidth: 1200,
		} );
		expect( edit( 'viewportWidth', '' ) ).toEqual( {
			viewportWidth: null,
		} );
		expect( edit( 'viewportWidth', '0' ) ).toEqual( {
			viewportWidth: null,
		} );
	} );

	it( 'writes a slug as the pattern’s name, in the theme’s namespace', () => {
		expect( edit( 'slug', 'Big Hero!' ) ).toEqual( {
			name: 'simple-theme/big-hero-',
		} );
	} );
} );

describe( 'a site pattern’s settings', () => {
	const read = ( key ) => readSetting( SITE_RECORD, SITE_PATTERN, key );
	const edit = ( key, value ) =>
		editForSetting( SITE_RECORD, SITE_PATTERN, key, value );

	it( 'keeps the description in the post’s excerpt', () => {
		expect( read( 'description' ) ).toBe( 'A hero.' );
		expect( edit( 'description', 'New' ) ).toEqual( { excerpt: 'New' } );
		expect(
			readSetting( { excerpt: 'Edited' }, SITE_PATTERN, 'description' )
		).toBe( 'Edited' );
	} );

	it( 'keeps whether it is synced in the post’s meta, beside the meta already there', () => {
		expect( read( 'synced' ) ).toBe( true );
		expect( edit( 'synced', false ) ).toEqual( {
			meta: { footnotes: '', wp_pattern_sync_status: 'unsynced' },
		} );
		expect( edit( 'synced', true ) ).toEqual( {
			meta: { footnotes: '', wp_pattern_sync_status: null },
		} );
		expect(
			readSetting(
				{ meta: { wp_pattern_sync_status: 'unsynced' } },
				SITE_PATTERN,
				'synced'
			)
		).toBe( false );
		expect(
			readSetting(
				{ wp_pattern_sync_status: 'unsynced' },
				SITE_PATTERN,
				'synced'
			)
		).toBe( false );
	} );

	it( 'keeps the name and the slug in the post’s own', () => {
		expect( read( 'title' ) ).toBe( 'Hero' );
		expect( edit( 'title', 'New' ) ).toEqual( { title: 'New' } );
		expect( read( 'slug' ) ).toBe( 'hero' );
		expect( edit( 'slug', 'New Hero' ) ).toEqual( { slug: 'new-hero' } );
	} );

	it( 'has nothing to read or write for a setting only a file holds', () => {
		expect( read( 'inserter' ) ).toBeUndefined();
		expect( edit( 'keywords', [ 'a' ] ) ).toBeUndefined();
	} );
} );

describe( 'the Starter pattern for field', () => {
	const postTypes = [
		{ slug: 'post', label: 'Post' },
		{ slug: 'page', label: 'Page' },
		{ slug: 'event', label: 'Event' },
	];

	it( 'turns the labels chosen into post types', () => {
		expect( postTypesFromTokens( [ 'Page', 'event' ], postTypes ) ).toEqual(
			[ 'page', 'event' ]
		);
	} );

	it( 'keeps a post type this site does not offer, and each only once', () => {
		expect(
			postTypesFromTokens( [ 'product', 'Post', 'post', ' ' ], postTypes )
		).toEqual( [ 'product', 'post' ] );
	} );

	it( 'shows a post type by its label, or its slug when it has none here', () => {
		expect( postTypeLabel( 'event', postTypes ) ).toBe( 'Event' );
		expect( postTypeLabel( 'product', postTypes ) ).toBe( 'product' );
	} );
} );
