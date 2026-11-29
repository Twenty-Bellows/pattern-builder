/**
 * Tests for asking where a pattern is used before deleting it.
 */

import {
	PATTERN_IN_USE,
	describeFile,
	fileKey,
	hasInstances,
	instancesFromError,
	instancesPath,
} from '../utils/patternDeletion';

const none = { files: [], plugins: [], posts: [], postTotal: 0 };

describe( 'instancesPath', () => {
	it( 'asks about a theme pattern by its name', () => {
		expect( instancesPath( 'pb_pattern', 'acme/hero' ) ).toBe(
			'/pattern-builder/v1/instances?type=theme&id=acme%2Fhero'
		);
	} );

	it( 'asks about a user pattern by its post ID', () => {
		expect( instancesPath( 'wp_block', 42 ) ).toBe(
			'/pattern-builder/v1/instances?type=user&id=42'
		);
	} );
} );

describe( 'hasInstances', () => {
	it( 'is false for a pattern nothing places', () => {
		expect( hasInstances( none ) ).toBe( false );
		expect( hasInstances( undefined ) ).toBe( false );
	} );

	it( 'counts a post, a theme file and a plugin pattern alike', () => {
		expect( hasInstances( { ...none, postTotal: 1 } ) ).toBe( true );
		expect(
			hasInstances( {
				...none,
				files: [ { kind: 'template', file: 'templates/index.html' } ],
			} )
		).toBe( true );
		expect(
			hasInstances( {
				...none,
				plugins: [ { name: 'a-plugin/landing', title: 'Landing' } ],
			} )
		).toBe( true );
	} );
} );

describe( 'instancesFromError', () => {
	it( 'reads the instances out of a refused delete', () => {
		const instances = { ...none, postTotal: 2 };

		expect(
			instancesFromError( {
				code: PATTERN_IN_USE,
				data: { status: 409, instances },
			} )
		).toBe( instances );
	} );

	it( 'answers nothing for any other failure', () => {
		expect(
			instancesFromError( {
				code: 'pattern_file_not_found',
				data: { status: 404 },
			} )
		).toBeNull();
		expect( instancesFromError( undefined ) ).toBeNull();
	} );
} );

describe( 'fileKey', () => {
	it( 'tells apart a file a child theme and its parent both hold', () => {
		const files = [
			{ kind: 'template', file: 'templates/index.html' },
			{
				kind: 'template',
				file: 'templates/index.html',
				theme: 'parent-theme',
			},
		];

		expect( new Set( files.map( fileKey ) ).size ).toBe( 2 );
	} );
} );

describe( 'describeFile', () => {
	it( 'names a parent theme’s file under its theme', () => {
		expect(
			describeFile( { file: 'templates/index.html', theme: 'parent' } )
		).toBe( 'parent/templates/index.html' );
		expect( describeFile( { file: 'templates/index.html' } ) ).toBe(
			'templates/index.html'
		);
	} );
} );
