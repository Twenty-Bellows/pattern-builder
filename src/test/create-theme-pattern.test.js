/**
 * Tests for creating a theme pattern from the dialog and from selected blocks.
 */

import {
	canAddThemePattern,
	canCreateThemePatternFrom,
	createdMessage,
	createThemePatternRequest,
	placeThemePattern,
	rememberSyncedSlug,
	removedMessage,
	savedWithoutMessage,
} from '../utils/createThemePattern';

const everything = {
	editTheme: true,
	insertPattern: true,
	remove: true,
	isInsidePattern: false,
	supportsReusable: () => true,
};

const block = ( name, attributes = {}, isValid = true ) => ( {
	name,
	attributes,
	isValid,
} );

afterEach( () => {
	delete window.patternBuilder;
	delete window.syncedPatternsForThemes;
} );

describe( 'createThemePatternRequest', () => {
	it( 'sends the title, whether it is synced, and no name', () => {
		expect(
			createThemePatternRequest( { title: '  Hero  ', synced: true } )
		).toEqual( {
			path: '/pattern-builder/v1/patterns',
			method: 'POST',
			data: { title: 'Hero', synced: true },
		} );
	} );

	it( 'sends the blocks when the pattern is made from some', () => {
		const request = createThemePatternRequest( {
			title: 'Hero',
			synced: false,
			content: '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->',
		} );

		expect( request.data ).toEqual( {
			title: 'Hero',
			synced: false,
			content: '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->',
		} );
	} );
} );

describe( 'canAddThemePattern', () => {
	it( 'needs a name', () => {
		expect( canAddThemePattern( { title: '' } ) ).toBe( false );
		expect( canAddThemePattern( { title: '   ' } ) ).toBe( false );
		expect( canAddThemePattern( { title: 'Hero' } ) ).toBe( true );
	} );

	it( 'waits for a request that is already out', () => {
		expect( canAddThemePattern( { title: 'Hero', isSaving: true } ) ).toBe(
			false
		);
	} );

	it( 'does nothing while the theme cannot be written', () => {
		expect(
			canAddThemePattern( {
				title: 'Hero',
				problem: 'This site does not allow file changes.',
			} )
		).toBe( false );
	} );
} );

describe( 'canCreateThemePatternFrom', () => {
	it( 'is offered for one block and for several', () => {
		expect(
			canCreateThemePatternFrom( [ block( 'core/group' ) ], everything )
		).toBe( true );
		expect(
			canCreateThemePatternFrom(
				[ block( 'core/paragraph' ), block( 'core/image' ) ],
				everything
			)
		).toBe( true );
	} );

	it( 'is not offered with nothing selected', () => {
		expect( canCreateThemePatternFrom( [], everything ) ).toBe( false );
	} );

	it.each( [ 'editTheme', 'insertPattern', 'remove' ] )(
		'is not offered without %s',
		( permission ) => {
			expect(
				canCreateThemePatternFrom( [ block( 'core/group' ) ], {
					...everything,
					[ permission ]: false,
				} )
			).toBe( false );
		}
	);

	it( 'is not offered inside an instance of a pattern', () => {
		expect(
			canCreateThemePatternFrom( [ block( 'core/paragraph' ) ], {
				...everything,
				isInsidePattern: true,
			} )
		).toBe( false );
	} );

	it( 'is not offered for what is already a pattern', () => {
		[
			block( 'core/pattern', { slug: 'theme/hero' } ),
			block( 'core/block', { ref: 12 } ),
			block( 'core/group', { metadata: { patternName: 'theme/hero' } } ),
		].forEach( ( pattern ) =>
			expect( canCreateThemePatternFrom( [ pattern ], everything ) ).toBe(
				false
			)
		);
	} );

	it( 'is offered for a selection that holds a pattern among other blocks', () => {
		expect(
			canCreateThemePatternFrom(
				[
					block( 'core/paragraph' ),
					block( 'core/pattern', { slug: 'theme/hero' } ),
				],
				everything
			)
		).toBe( true );
	} );

	it( 'is not offered for an invalid block, or one that cannot become a pattern', () => {
		expect(
			canCreateThemePatternFrom(
				[ block( 'core/paragraph', {}, false ) ],
				everything
			)
		).toBe( false );
		expect(
			canCreateThemePatternFrom( [ block( 'core/column' ) ], {
				...everything,
				supportsReusable: ( name ) => name !== 'core/column',
			} )
		).toBe( false );
	} );
} );

describe( 'placeThemePattern', () => {
	const createBlock = ( name, attributes ) => ( { name, attributes } );
	let blockEditor;

	beforeEach( () => {
		blockEditor = {
			replaceBlocks: jest.fn(),
			updateBlockAttributes: jest.fn(),
			getBlockAttributes: jest.fn( () => ( {
				metadata: { name: 'Old name', bindings: { content: {} } },
			} ) ),
		};
	} );

	it( 'puts one instance, with no overrides, where the blocks of a synced pattern were', () => {
		const instance = placeThemePattern( {
			pattern: { name: 'theme/hero', synced: true },
			clientIds: [ 'a', 'b' ],
			createBlock,
			blockEditor,
			marksUnsynced: true,
		} );

		expect( instance ).toEqual( {
			name: 'core/pattern',
			attributes: { slug: 'theme/hero' },
		} );
		expect( blockEditor.replaceBlocks ).toHaveBeenCalledTimes( 1 );
		expect( blockEditor.replaceBlocks ).toHaveBeenCalledWith(
			[ 'a', 'b' ],
			instance
		);
		expect( blockEditor.updateBlockAttributes ).not.toHaveBeenCalled();
	} );

	it( 'tells the runtime the new pattern is synced before it places the instance', () => {
		blockEditor.replaceBlocks.mockImplementation( () => {
			expect( window.patternBuilder.syncedPatterns ).toContain(
				'theme/hero'
			);
		} );

		placeThemePattern( {
			pattern: { name: 'theme/hero', synced: true },
			clientIds: [ 'a' ],
			createBlock,
			blockEditor,
		} );

		expect( blockEditor.replaceBlocks ).toHaveBeenCalled();
	} );

	it( 'leaves the blocks of an unsynced pattern where they are', () => {
		const instance = placeThemePattern( {
			pattern: { name: 'theme/hero', synced: false },
			clientIds: [ 'a', 'b' ],
			createBlock,
			blockEditor,
			marksUnsynced: true,
		} );

		expect( instance ).toBeNull();
		expect( blockEditor.replaceBlocks ).not.toHaveBeenCalled();
		expect( blockEditor.updateBlockAttributes ).not.toHaveBeenCalled();
		expect( window.patternBuilder ).toBeUndefined();
	} );

	it( 'marks a lone block as the unsynced pattern’s, where WordPress does', () => {
		placeThemePattern( {
			pattern: {
				name: 'theme/hero',
				synced: false,
				title: { raw: 'Hero' },
			},
			clientIds: [ 'a' ],
			createBlock,
			blockEditor,
			marksUnsynced: true,
		} );

		expect( blockEditor.updateBlockAttributes ).toHaveBeenCalledWith( 'a', {
			metadata: {
				name: 'Hero',
				bindings: { content: {} },
				patternName: 'theme/hero',
			},
		} );
	} );

	it( 'marks nothing on a WordPress that does not', () => {
		placeThemePattern( {
			pattern: { name: 'theme/hero', synced: false },
			clientIds: [ 'a' ],
			createBlock,
			blockEditor,
			marksUnsynced: false,
		} );

		expect( blockEditor.updateBlockAttributes ).not.toHaveBeenCalled();
	} );
} );

describe( 'rememberSyncedSlug', () => {
	it( 'adds to the list the runtime was loaded with, once', () => {
		window.patternBuilder = { syncedPatterns: [ 'theme/one' ] };

		rememberSyncedSlug( 'theme/two' );
		rememberSyncedSlug( 'theme/two' );

		expect( window.patternBuilder.syncedPatterns ).toEqual( [
			'theme/one',
			'theme/two',
		] );
	} );

	it( 'adds to the companion plugin’s list when that is the one in use', () => {
		window.syncedPatternsForThemes = { syncedPatterns: [] };

		rememberSyncedSlug( 'theme/two' );

		expect( window.syncedPatternsForThemes.syncedPatterns ).toEqual( [
			'theme/two',
		] );
		expect( window.patternBuilder ).toBeUndefined();
	} );
} );

describe( 'what is said afterwards', () => {
	it( 'uses the shape of WordPress’s own words', () => {
		expect(
			createdMessage( { synced: true, title: { raw: 'Hero' } } )
		).toBe( 'Synced theme pattern created: Hero' );
		expect(
			createdMessage( { synced: false, title: { raw: 'Hero' } } )
		).toBe( 'Unsynced theme pattern created: Hero' );
	} );

	it( 'says nothing more when nothing that showed was removed', () => {
		expect( removedMessage( { synced: true } ) ).toBe( '' );
		expect(
			removedMessage( {
				synced: true,
				removed: {
					attributes: [ { block: 'core/image', attribute: 'id' } ],
					messages: [],
				},
			} )
		).toBe( '' );
	} );

	it( 'passes on what the server says can look different, and how to go back', () => {
		const removed = { messages: [ 'A Navigation block lost its menu.' ] };

		expect( removedMessage( { synced: true, removed } ) ).toBe(
			'The pattern was saved without what these blocks took from this site, so it can look different now. Undo puts the blocks back. A Navigation block lost its menu.'
		);
		expect( removedMessage( { synced: false, removed } ) ).toBe(
			'The pattern was saved without what these blocks took from this site, so it can look different from the blocks here. A Navigation block lost its menu.'
		);
	} );

	it( 'says the same of any other write into the theme', () => {
		expect( savedWithoutMessage( {} ) ).toBe( '' );
		expect( savedWithoutMessage( { removed: { messages: [] } } ) ).toBe(
			''
		);
		expect(
			savedWithoutMessage( {
				removed: { messages: [ 'One address still points here.' ] },
			} )
		).toBe(
			'The pattern is in the theme without what its blocks took from this site, so it can look different there. One address still points here.'
		);
	} );
} );
