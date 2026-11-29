/**
 * Tests for which blocks allow overrides, what a block is called, and what a save takes
 * away from the places that fill it.
 */

import { DEFAULT_ATTRIBUTE, OVERRIDES_SOURCE } from '../utils/bindings';
import {
	allowsOverrides,
	namesOfOtherBlocks,
	overrideChanges,
	overrideNames,
	suggestName,
	withOverrides,
	withoutOverrides,
} from '../utils/overrides';

const BUTTON = [ 'url', 'text', 'linkTarget', 'rel' ];
const HEADING = [ 'content' ];
const overridden = { source: OVERRIDES_SOURCE };
const field = { source: 'core/post-meta', args: { key: 'subtitle' } };

const block = ( name, metadata, attributes = {}, innerBlocks = [] ) => ( {
	clientId: `${ name }-${ metadata?.name ?? '' }`,
	name,
	attributes: { ...attributes, metadata },
	innerBlocks,
} );
const slot = ( name ) =>
	block( 'core/heading', {
		name,
		bindings: { [ DEFAULT_ATTRIBUTE ]: overridden },
	} );

describe( 'suggestName', () => {
	it( 'suggests what the block says', () => {
		expect(
			suggestName( { attributes: { content: 'Event title' } }, 'Heading' )
		).toBe( 'Event title' );
	} );

	it( 'reads the words out of markup', () => {
		expect(
			suggestName(
				{ attributes: { content: 'An <em>early</em>&nbsp;start' } },
				'Paragraph'
			)
		).toBe( 'An early start' );
	} );

	it( 'reads a button’s text and an image’s alternative text', () => {
		expect(
			suggestName( { attributes: { text: 'Read more' } }, 'Button' )
		).toBe( 'Read more' );
		expect(
			suggestName( { attributes: { alt: 'The venue' } }, 'Image' )
		).toBe( 'The venue' );
	} );

	it( 'falls back to the kind of block when it says nothing', () => {
		expect( suggestName( { attributes: {} }, 'Image' ) ).toBe( 'Image' );
		expect(
			suggestName( { attributes: { content: ' ' } }, 'Heading' )
		).toBe( 'Heading' );
	} );

	it( 'cuts long text at the end of a word', () => {
		const name = suggestName(
			{
				attributes: {
					content:
						'Join us for an evening of music, food and conversation by the river',
				},
			},
			'Paragraph'
		);

		expect( name ).toBe( 'Join us for an evening of music, food' );
		expect( name.length ).toBeLessThanOrEqual( 40 );
	} );

	it( 'never suggests a name another block has, whatever its case', () => {
		expect(
			suggestName( { attributes: {} }, 'Heading', [ 'heading' ] )
		).toBe( 'Heading 2' );
		expect(
			suggestName( { attributes: {} }, 'Heading', [
				'Heading',
				'Heading 2',
			] )
		).toBe( 'Heading 3' );
	} );
} );

describe( 'namesOfOtherBlocks', () => {
	it( 'lists every other named block, at any depth', () => {
		const tree = [
			block( 'core/group', undefined, {}, [
				slot( 'Title' ),
				block( 'core/paragraph', { name: 'Intro' } ),
			] ),
			slot( 'Price' ),
		];

		expect( namesOfOtherBlocks( tree, 'core/heading-Price' ) ).toEqual( [
			'Title',
			'Intro',
		] );
	} );
} );

describe( 'withOverrides / withoutOverrides', () => {
	it( 'writes one __default for a block nothing else is connected to', () => {
		expect( withOverrides( undefined, BUTTON ) ).toEqual( {
			[ DEFAULT_ATTRIBUTE ]: overridden,
		} );
	} );

	it( 'keeps a connection to a field and overrides the rest', () => {
		expect( withOverrides( { url: field }, BUTTON ) ).toEqual( {
			url: field,
			text: overridden,
			linkTarget: overridden,
			rel: overridden,
		} );
	} );

	it( 'takes overrides off and leaves every other connection', () => {
		expect(
			withoutOverrides( { url: field, text: overridden }, BUTTON )
		).toEqual( { url: field } );
		expect(
			withoutOverrides( { [ DEFAULT_ATTRIBUTE ]: overridden }, HEADING )
		).toBeUndefined();
	} );

	it( 'reads any override as allowing overrides', () => {
		expect( allowsOverrides( { text: overridden } ) ).toBe( true );
		expect( allowsOverrides( { [ DEFAULT_ATTRIBUTE ]: overridden } ) ).toBe(
			true
		);
		expect( allowsOverrides( { content: field } ) ).toBe( false );
		expect( allowsOverrides( undefined ) ).toBe( false );
	} );
} );

describe( 'overrideNames', () => {
	it( 'names the blocks that allow overrides, once each', () => {
		const tree = [
			block( 'core/group', undefined, {}, [
				slot( 'Title' ),
				slot( 'Title' ),
			] ),
			block( 'core/paragraph', { name: 'Named only' } ),
			block( 'core/paragraph', {
				name: 'Connected',
				bindings: { content: field },
			} ),
			block( 'core/button', {
				name: 'Call to action',
				bindings: { text: overridden },
			} ),
		];

		expect( overrideNames( tree ) ).toEqual( [
			'Title',
			'Call to action',
		] );
	} );

	it( 'leaves out a block that allows overrides and has no name', () => {
		expect(
			overrideNames( [
				block( 'core/heading', {
					bindings: { [ DEFAULT_ATTRIBUTE ]: overridden },
				} ),
			] )
		).toEqual( [] );
	} );
} );

describe( 'overrideChanges', () => {
	it( 'finds nothing when the names are the same', () => {
		expect(
			overrideChanges( [ slot( 'Title' ) ], [ slot( 'Title' ) ] )
		).toEqual( { removed: [], added: [] } );
	} );

	it( 'reads overrides turned off as a name removed', () => {
		expect(
			overrideChanges(
				[ slot( 'Title' ), slot( 'Price' ) ],
				[ slot( 'Title' ), block( 'core/heading', { name: 'Price' } ) ]
			)
		).toEqual( { removed: [ 'Price' ], added: [] } );
	} );

	it( 'reads a rename as a name removed and a name added', () => {
		expect(
			overrideChanges( [ slot( 'Title' ) ], [ slot( 'Headline' ) ] )
		).toEqual( { removed: [ 'Title' ], added: [ 'Headline' ] } );
	} );

	it( 'reads a deleted block as a name removed', () => {
		expect( overrideChanges( [ slot( 'Title' ) ], [] ) ).toEqual( {
			removed: [ 'Title' ],
			added: [],
		} );
	} );

	it( 'does not count a new name as anything to ask about', () => {
		expect( overrideChanges( [], [ slot( 'Title' ) ] ).removed ).toEqual(
			[]
		);
	} );
} );
