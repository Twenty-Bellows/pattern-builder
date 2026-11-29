/**
 * What a theme write leaves behind once it has removed this site's database IDs has to be
 * what each block would have saved without them, and only a block's own `save()` can say so.
 * The cases are the ones tests/php/test-site-data.php holds the server to.
 */

const util = require( 'util' );

// The block library reaches a module that expects a browser's encoder at load.
global.TextEncoder = util.TextEncoder;
global.TextDecoder = util.TextDecoder;

const { parse } = require( '@wordpress/blocks' );
const { registerCoreBlocks } = require( '@wordpress/block-library' );
const { findOutdatedBlocks } = require( '../../src/utils/blockValidity' );
const cases = require( '../php/fixtures/site-data-cases.json' );

/**
 * The names of the blocks the editor would call invalid, at any depth.
 *
 * @param {Object[]} blocks Parsed blocks.
 * @return {string[]} Block names.
 */
function invalid( blocks ) {
	return blocks.flatMap( ( block ) => [
		...( block.isValid ? [] : [ block.name ] ),
		...invalid( block.innerBlocks ),
	] );
}

const inEditor = cases.filter( ( item ) => item.editor !== false );

describe( 'markup with this site’s database IDs removed', () => {
	let warn;

	beforeAll( () => {
		registerCoreBlocks();
	} );

	beforeEach( () => {
		// A failed validation logs through console.warn and console.error; the assertion
		// below is what reports it.
		warn = jest.spyOn( console, 'warn' ).mockImplementation( () => {} );
		jest.spyOn( console, 'error' ).mockImplementation( () => {} );
		jest.spyOn( console, 'info' ).mockImplementation( () => {} );
	} );

	afterEach( () => {
		jest.restoreAllMocks();
	} );

	it.each( inEditor.map( ( item ) => [ item.name, item ] ) )(
		'%s: still what the block saves',
		( name, item ) => {
			expect( invalid( parse( item.before ) ) ).toEqual( [] );
			expect( invalid( parse( item.after ) ) ).toEqual( [] );
			// Valid only as something the block used to save is not what it saves: the
			// editor would rewrite it on the first edit.
			expect( findOutdatedBlocks( item.before ) ).toEqual( [] );
			expect( findOutdatedBlocks( item.after ) ).toEqual( [] );
			expect( warn ).not.toHaveBeenCalled();
		}
	);

	it( 'covers every block the server rewrites the markup of', () => {
		const names = inEditor.flatMap( ( item ) => item.removed ).join( ' ' );

		[ 'core/image', 'core/cover', 'core/media-text' ].forEach( ( block ) =>
			expect( names ).toContain( block )
		);
	} );
} );
