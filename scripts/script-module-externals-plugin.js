/**
 * Externals and asset files for the plugin's script modules.
 *
 * `@wordpress/scripts` refuses a WordPress package in a module build unless
 * WordPress registers that package as a script module, which it does for a
 * handful. Everything a Site Editor module needs — the data stores first of
 * all — is a classic script behind a `window.wp` global, and that is how core's
 * own entity modules reach it. This does the same: a classic package becomes a
 * read of its global, and the asset file lists its handle under `dependencies`
 * and the real script modules under `module_dependencies`, the shape of core's
 * own module asset files.
 */
const webpack = require( 'webpack' );
const DependencyExtractionWebpackPlugin = require( '@wordpress/dependency-extraction-webpack-plugin' );
const {
	defaultRequestToExternal,
	defaultRequestToExternalModule,
} = require( '@wordpress/dependency-extraction-webpack-plugin/lib/util' );

const { RawSource } = webpack.sources;
const { createHash } = webpack.util;

class ScriptModuleExternalsPlugin extends DependencyExtractionWebpackPlugin {
	constructor( options ) {
		super( options );

		/**
		 * Requests answered by a global rather than by a script module.
		 *
		 * @type {Set<string>}
		 */
		this.scriptRequests = new Set();
	}

	/**
	 * Externalizes a WordPress package: as an import where WordPress has a
	 * script module for it, and as its `window` global everywhere else.
	 *
	 * @param {Object}   data         What webpack is resolving.
	 * @param {string}   data.request The module request.
	 * @param {Function} callback     Receives the external, or nothing.
	 * @return {void}
	 */
	externalizeWpDeps( { request }, callback ) {
		let external;

		try {
			external = defaultRequestToExternalModule( request );
		} catch {
			// The default throws for a package that is only a classic script.
			const path = [ defaultRequestToExternal( request ) ].flat();
			external = [ `window ${ path[ 0 ] }`, ...path.slice( 1 ) ];
			this.scriptRequests.add( request );
		}

		if ( ! external ) {
			return callback();
		}

		this.externalizedDeps.add( request );
		return callback( null, external );
	}

	/**
	 * Writes one asset file beside each entry.
	 *
	 * @param {webpack.Compilation} compilation The compilation.
	 * @return {void}
	 */
	addAssets( compilation ) {
		const { hashFunction, hashDigest, hashDigestLength } =
			compilation.outputOptions;

		for ( const entrypoint of compilation.entrypoints.values() ) {
			const entryChunk = entrypoint.getEntrypointChunk();
			const entryFile = Array.from( entryChunk.files ).find( ( file ) =>
				/\.m?js$/i.test( file )
			);
			if ( ! entryFile ) {
				continue;
			}

			const scripts = new Set();
			const staticModules = new Set();
			const dynamicModules = new Set();
			const hash = createHash( hashFunction );

			const collect = ( module ) => {
				if ( ! this.externalizedDeps.has( module.userRequest ) ) {
					return;
				}
				if ( this.scriptRequests.has( module.userRequest ) ) {
					scripts.add(
						this.mapRequestToDependency( module.userRequest )
					);
				} else if (
					DependencyExtractionWebpackPlugin.hasStaticDependencyPathToRoot(
						compilation,
						module
					)
				) {
					staticModules.add( module.request );
				} else {
					dynamicModules.add( module.request );
				}
			};

			for ( const chunk of entryChunk.getAllReferencedChunks() ) {
				for ( const module of compilation.chunkGraph.getChunkModulesIterable(
					chunk
				) ) {
					collect( module );
					( module.modules ?? [] ).forEach( collect );
				}
				for ( const file of Array.from( chunk.files ).sort() ) {
					hash.update( compilation.getAsset( file ).source.buffer() );
				}
			}

			const assetFile = entryFile.replace( /\.m?js$/i, '.asset.php' );
			compilation.emitAsset(
				assetFile,
				new RawSource(
					this.stringify( {
						dependencies: Array.from( scripts ).sort(),
						module_dependencies: [
							...Array.from( staticModules )
								.sort()
								.map( ( id ) => ( { id, import: 'static' } ) ),
							...Array.from( dynamicModules )
								.filter( ( id ) => ! staticModules.has( id ) )
								.sort()
								.map( ( id ) => ( { id, import: 'dynamic' } ) ),
						],
						version: hash
							.digest( hashDigest )
							.slice( 0, hashDigestLength ),
					} )
				)
			);
			entryChunk.files.add( assetFile );
		}
	}
}

module.exports = ScriptModuleExternalsPlugin;
