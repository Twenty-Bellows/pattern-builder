/**
 * The build plugin that keeps a script module on WordPress's own copy of a
 * classic package: `@wordpress/data` in a module has to be `window.wp.data`,
 * whatever the stock plugin says about it in a module build.
 */

import scriptModuleExternalsPlugin, {
	bundledClassicPackages,
	wordPressPackageOf,
} from '../../scripts/script-module-externals-plugin';

const CLASSIC = {
	'@wordpress/data': [ 'wp', 'data' ],
	'@wordpress/core-data': [ 'wp', 'coreData' ],
	'@wordpress/a11y': [ 'wp', 'a11y' ],
	react: 'React',
};
const MODULES = { '@wordpress/a11y': 'import @wordpress/a11y' };

/**
 * A stand-in for the stock dependency extraction plugin.
 *
 * @param {boolean} refuses Whether a classic package in a module build is an
 *                          error, as it is today, or simply not externalized.
 * @return {Function} The class.
 */
const stockPlugin = ( refuses ) =>
	class {
		constructor() {
			this.externalizedDeps = new Set();
			this.useModules = true;
		}

		externalizeWpDeps( { request }, callback ) {
			let external;

			if ( ! this.useModules ) {
				external = CLASSIC[ request ];
			} else if ( MODULES[ request ] ) {
				external = MODULES[ request ];
			} else if ( CLASSIC[ request ] && refuses ) {
				return callback( new Error( 'not supported yet' ) );
			}

			if ( ! external ) {
				return callback();
			}
			this.externalizedDeps.add( request );
			callback( null, external );
		}
	};

const externalize = ( plugin, request ) => {
	const callback = jest.fn();
	plugin.externalizeWpDeps( { request }, callback );
	expect( callback ).toHaveBeenCalledTimes( 1 );
	return callback.mock.calls[ 0 ];
};

describe.each( [
	[ 'refuses a classic package', true ],
	[ 'says nothing about a classic package', false ],
] )( 'when the stock plugin %s in a module build', ( _, refuses ) => {
	let plugin;

	beforeEach( () => {
		plugin = new ( scriptModuleExternalsPlugin(
			stockPlugin( refuses )
		) )();
	} );

	it( 'reads a classic package from its global', () => {
		expect( externalize( plugin, '@wordpress/data' ) ).toEqual( [
			null,
			[ 'window wp', 'data' ],
		] );
		expect( externalize( plugin, 'react' ) ).toEqual( [
			null,
			[ 'window React' ],
		] );
		expect( plugin.scriptRequests.has( '@wordpress/data' ) ).toBe( true );
		expect( plugin.externalizedDeps.has( '@wordpress/data' ) ).toBe( true );
	} );

	it( 'imports a package WordPress has as a script module', () => {
		expect( externalize( plugin, '@wordpress/a11y' ) ).toEqual( [
			null,
			'import @wordpress/a11y',
		] );
		expect( plugin.scriptRequests.has( '@wordpress/a11y' ) ).toBe( false );
	} );

	it( 'leaves everything else to be bundled', () => {
		expect( externalize( plugin, '@wordpress/icons' ) ).toEqual( [] );
		expect( externalize( plugin, './pattern-item' ) ).toEqual( [] );
		expect( plugin.externalizedDeps.size ).toBe( 0 );
	} );

	it( 'stays a module build afterwards', () => {
		externalize( plugin, '@wordpress/data' );

		expect( plugin.useModules ).toBe( true );
	} );

	it( 'can ask for a global without recording a dependency', () => {
		expect( plugin.classicGlobal( '@wordpress/core-data' ) ).toEqual( [
			'wp',
			'coreData',
		] );
		expect( plugin.externalizedDeps.size ).toBe( 0 );
	} );
} );

describe( 'a classic package inside a bundle', () => {
	const classicGlobal = ( request ) => CLASSIC[ request ];

	it( 'is named by the directory its files came from', () => {
		expect(
			wordPressPackageOf(
				'/repo/node_modules/@wordpress/data/build-module/index.mjs'
			)
		).toBe( '@wordpress/data' );
		expect(
			wordPressPackageOf(
				'C:\\repo\\node_modules\\@wordpress\\data\\build\\index.js'
			)
		).toBe( '@wordpress/data' );
		expect(
			wordPressPackageOf( '/repo/src/site-editor/settings.js' )
		).toBeNull();
		expect( wordPressPackageOf( undefined ) ).toBeNull();
	} );

	it( 'is found, once, however many of its files were bundled', () => {
		expect(
			bundledClassicPackages(
				[
					'/repo/src/site-editor/pattern-actions.js',
					'/repo/node_modules/@wordpress/icons/build-module/library/pencil.mjs',
					'/repo/node_modules/@wordpress/data/build-module/index.mjs',
					'/repo/node_modules/@wordpress/data/build-module/registry.mjs',
					undefined,
				],
				classicGlobal
			)
		).toEqual( [ '@wordpress/data' ] );
	} );

	it( 'is not a package that is meant to be bundled', () => {
		expect(
			bundledClassicPackages(
				[
					'/repo/node_modules/@wordpress/icons/build-module/library/pencil.mjs',
				],
				classicGlobal
			)
		).toEqual( [] );
	} );
} );
