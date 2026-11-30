/**
 * Tests for bringing an open editor up to date with a conversion.
 *
 * These run against the real `core` data store, because what they check is how this code
 * reads it: which records count as unsaved, and what each one would save.
 */

import './helpers/text-encoding';

import apiFetch from '@wordpress/api-fetch';
import { registerBlockType } from '@wordpress/blocks';
import { dispatch, select } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';

import {
	discardUnsavedEdits,
	findUnsavedReferences,
	syncEditorAfterConversion,
	withUnsavedPlaces,
} from '../utils/patternConversion';

// What the block editor's content edit does on save, for the two blocks these tests place.
const serialize = ( { blocks = [] } ) =>
	blocks
		.map( ( { name, attributes } ) =>
			name === 'core/block'
				? `<!-- wp:block {"ref":${ attributes.ref }} /-->`
				: `<!-- wp:pattern {"slug":"${ attributes.slug }"} /-->`
		)
		.join( '\n' );

const block = ( name, attributes ) => ( {
	clientId: `${ name }-${ JSON.stringify( attributes ) }`,
	name,
	attributes,
	innerBlocks: [],
	isValid: true,
} );

const userPattern = { id: 12, name: '12', source: 'user' };
const themePattern = {
	id: 'acme/hero',
	name: 'acme/hero',
	source: 'theme',
	synced: true,
};

beforeAll( () => {
	// Nothing here is fetched; a resolver that asks waits forever instead of failing.
	apiFetch.setFetchHandler( () => new Promise( () => {} ) );

	[ 'core/block', 'core/pattern' ].forEach( ( name ) =>
		registerBlockType( name, {
			apiVersion: 3,
			title: name,
			attributes: {
				ref: { type: 'number' },
				slug: { type: 'string' },
			},
			edit: () => null,
			save: () => null,
		} )
	);

	dispatch( coreStore ).addEntities(
		[ 'page', 'wp_block', 'pb_pattern' ].map( ( name ) => ( {
			kind: 'postType',
			name,
			baseURL: `/wp/v2/${ name }`,
			transientEdits: { blocks: true, selection: true },
			mergedEdits: { meta: true },
			getTitle: ( record ) => record?.title?.raw ?? '',
		} ) )
	);
} );

const receive = ( name, id, title ) =>
	dispatch( coreStore ).receiveEntityRecords( 'postType', name, [
		{ id, title: { raw: title }, content: { raw: '' } },
	] );

const editBlocks = ( name, id, blocks ) =>
	dispatch( coreStore ).editEntityRecord( 'postType', name, id, {
		blocks,
		content: serialize,
	} );

const editsOf = ( name, id ) =>
	select( coreStore ).getEntityRecordEdits( 'postType', name, id ) ?? {};

describe( 'syncEditorAfterConversion', () => {
	beforeEach( () => {
		window.patternBuilder = { syncedPatterns: [] };

		receive( 'page', 1, 'Placed it, unsaved' );
		receive( 'page', 2, 'Code editor' );
		receive( 'page', 3, 'Something else' );
		receive( 'wp_block', 12, 'Hero' );

		editBlocks( 'page', 1, [ block( 'core/block', { ref: 12 } ) ] );
		dispatch( coreStore ).editEntityRecord( 'postType', 'page', 2, {
			content: '<p>typed</p>\n<!-- wp:block {"ref":12} /-->',
			blocks: undefined,
		} );
		editBlocks( 'page', 3, [ block( 'core/block', { ref: 7 } ) ] );
		editBlocks( 'wp_block', 12, [ block( 'core/block', { ref: 12 } ) ] );
	} );

	it( 'finds the unsaved references the server cannot see, but not the pattern itself', () => {
		expect(
			findUnsavedReferences( userPattern )
				.map( ( { name, key } ) => `${ name }:${ key }` )
				.sort()
		).toEqual( [ 'page:1', 'page:2' ] );
	} );

	it( 'repoints blocks and code editor markup that no server list named', () => {
		const moved = syncEditorAfterConversion( {
			previous: userPattern,
			pattern: themePattern,
			posts: [],
		} );

		expect( moved ).toHaveLength( 2 );
		expect( editsOf( 'page', 1 ).blocks[ 0 ] ).toMatchObject( {
			name: 'core/pattern',
			attributes: { slug: 'acme/hero' },
		} );
		expect( editsOf( 'page', 2 ).content ).toBe(
			'<p>typed</p>\n<!-- wp:pattern {"slug":"acme/hero"} /-->'
		);
		expect( editsOf( 'page', 3 ).blocks[ 0 ].attributes.ref ).toBe( 7 );
		expect( window.patternBuilder.syncedPatterns ).toEqual( [
			'acme/hero',
		] );
	} );

	it( 'drops the unsaved edits of the pattern that was converted', () => {
		discardUnsavedEdits( userPattern );

		expect(
			select( coreStore ).hasEditsForEntityRecord(
				'postType',
				'wp_block',
				12
			)
		).toBe( false );
		expect( editsOf( 'page', 1 ).blocks ).toBeDefined();
	} );
} );

describe( 'withUnsavedPlaces', () => {
	const found = {
		blockers: [],
		files: [],
		posts: [ { id: 1, postType: 'page', title: 'Saved and unsaved' } ],
		postTotal: 1,
	};
	const unsaved = [
		{ kind: 'postType', name: 'page', key: 1, title: 'Saved and unsaved' },
		{ kind: 'postType', name: 'page', key: 5, title: 'Only here' },
		{ kind: 'postType', name: 'pb_pattern', key: 'acme/x', title: 'X' },
	];

	it( 'lists what only this editor knows, once', () => {
		const preview = withUnsavedPlaces( found, unsaved, true );

		expect( preview.blockers ).toEqual( [] );
		expect( preview.unsaved.map( ( record ) => record.key ) ).toEqual( [
			5,
			'acme/x',
		] );
	} );

	it( 'stops a move into the database at an unsaved theme pattern that places it', () => {
		const preview = withUnsavedPlaces( found, unsaved, false );

		expect( preview.blockers ).toEqual( [
			{ kind: 'unsaved', key: 'pb_pattern:acme/x', title: 'X' },
		] );
		expect( preview.unsaved.map( ( record ) => record.key ) ).toEqual( [
			5,
		] );
	} );
} );
