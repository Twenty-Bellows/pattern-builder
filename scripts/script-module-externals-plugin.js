/**
 * Externals and asset files for the plugin's script modules.
 *
 * `@wordpress/scripts` externalizes a WordPress package in a module build only
 * where WordPress registers that package as a script module, which it does for
 * a handful. Everything a Site Editor module needs — the data stores first of
 * all — is a classic script behind a `window.wp` global, and that is how core's
 * own entity modules reach it. This does the same: a classic package becomes a
 * read of its global, and the asset file lists its handle under `dependencies`
 * and the real script modules under `module_dependencies`, the shape of core's
 * own module asset files.
 *
 * A classic package that ends up inside a module anyway — a deep import the
 * externals never see, say — would be a second copy of it, and of its data
 * stores if it has any, so the build fails rather than emit one.
 */

/**
 * The WordPress package a bundled file belongs to.
 *
 * @param {string} resource Absolute path of a file webpack bundled.
 * @return {?string} The package, such as `@wordpress/data`, or null.
 */
function wordPressPackageOf( resource ) {
	const match = /[\\/]node_modules[\\/]@wordpress[\\/]([^\\/]+)[\\/]/.exec(
		resource ?? ''
	);

	return match ? `@wordpress/${ match[ 1 ] }` : null;
}

/**
 * The classic WordPress packages found inside a bundle.
 *
 * @param {Iterable<string>} resources     Absolute paths of the bundled files.
 * @param {Function}         classicGlobal Answers a request with the global
 *                                         that serves it, or nothing.
 * @return {string[]} The packages, sorted.
 */
function bundledClassicPackages( resources, classicGlobal ) {
	const found = new Set();

	for ( const resource of resources ) {
		const name = wordPressPackageOf( resource );

		if ( name && classicGlobal( name ) ) {
			found.add( name );
		}
	}

	return Array.from( found ).sort();
}

/**
 * Builds the plugin on the dependency extraction plugin `@wordpress/scripts`
 * already uses, so there is one copy of it and of its defaults.
 *
 * @param {Function} DependencyExtractionWebpackPlugin The stock plugin's class.
 * @return {Function} The plugin's class.
 */
function scriptModuleExternalsPlugin( DependencyExtractionWebpackPlugin ) {
	return class ScriptModuleExternalsPlugin extends DependencyExtractionWebpackPlugin {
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
		 * The global the stock plugin gives a request in a classic build.
		 *
		 * @param {string} request The module request.
		 * @return {string|string[]|undefined} The global, or nothing.
		 */
		classicGlobal( request ) {
			const { useModules } = this;
			const externalized = this.externalizedDeps.has( request );
			let global;

			this.useModules = false;
			super.externalizeWpDeps( { request }, ( error, external ) => {
				global = error ? undefined : external;
			} );
			this.useModules = useModules;
			if ( ! externalized ) {
				this.externalizedDeps.delete( request );
			}

			return global;
		}

		/**
		 * Externalizes a WordPress package: as an import where WordPress has a
		 * script module for it, and as its `window` global everywhere else.
		 *
		 * @param {Object}   data     What webpack is resolving.
		 * @param {Function} callback Receives the external, or nothing.
		 * @return {void}
		 */
		externalizeWpDeps( data, callback ) {
			let asModule;
			super.externalizeWpDeps( data, ( error, external ) => {
				asModule = error ? undefined : external;
			} );
			if ( asModule ) {
				return callback( null, asModule );
			}

			// Not a script module, whether the stock plugin said nothing or refused.
			const global = this.classicGlobal( data.request );
			if ( ! global ) {
				return callback();
			}

			const path = [ global ].flat();
			this.externalizedDeps.add( data.request );
			this.scriptRequests.add( data.request );
			callback( null, [ `window ${ path[ 0 ] }`, ...path.slice( 1 ) ] );
		}

		/**
		 * Writes one asset file beside each entry.
		 *
		 * @param {Object} compilation The webpack compilation.
		 * @return {void}
		 */
		addAssets( compilation ) {
			const { RawSource } = compilation.compiler.webpack.sources;
			const { createHash } = compilation.compiler.webpack.util;
			const { WebpackError } = compilation.compiler.webpack;
			const { hashFunction, hashDigest, hashDigestLength } =
				compilation.outputOptions;

			for ( const [ name, entrypoint ] of compilation.entrypoints ) {
				const entryChunk = entrypoint.getEntrypointChunk();
				const entryFile = Array.from( entryChunk.files ).find(
					( file ) => /\.m?js$/i.test( file )
				);
				if ( ! entryFile ) {
					continue;
				}

				const scripts = new Set();
				const staticModules = new Set();
				const dynamicModules = new Set();
				const resources = new Set();
				const hash = createHash( hashFunction );

				const collect = ( module ) => {
					resources.add( module.resource );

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
						hash.update(
							compilation.getAsset( file ).source.buffer()
						);
					}
				}

				const bundled = bundledClassicPackages(
					resources,
					( request ) => this.classicGlobal( request )
				);
				if ( bundled.length ) {
					compilation.errors.push(
						new WebpackError(
							`The script module "${ name }" bundles its own copy of ${ bundled.join(
								', '
							) }. A package WordPress ships as a classic script has to be imported by its package name, so that it is read from window.wp.`
						)
					);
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
									.map( ( id ) => ( {
										id,
										import: 'static',
									} ) ),
								...Array.from( dynamicModules )
									.filter(
										( id ) => ! staticModules.has( id )
									)
									.sort()
									.map( ( id ) => ( {
										id,
										import: 'dynamic',
									} ) ),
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
	};
}

module.exports = scriptModuleExternalsPlugin;
module.exports.bundledClassicPackages = bundledClassicPackages;
module.exports.wordPressPackageOf = wordPressPackageOf;
