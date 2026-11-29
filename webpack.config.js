const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const { CleanWebpackPlugin } = require( 'clean-webpack-plugin' );
const scriptModuleExternalsPlugin = require( './scripts/script-module-externals-plugin' );

// `--experimental-modules` makes the default an array: classic scripts, then script modules.
const [ scriptConfig, moduleConfig ] = defaultConfig;

const isDependencyExtraction = ( plugin ) =>
	plugin.constructor.name === 'DependencyExtractionWebpackPlugin';
const ScriptModuleExternalsPlugin = scriptModuleExternalsPlugin(
	moduleConfig.plugins.find( isDependencyExtraction ).constructor
);

module.exports = [
	{
		...scriptConfig,
		name: 'scripts',
		plugins: [ ...scriptConfig.plugins, new CleanWebpackPlugin() ],
		entry: {
			PatternBuilder_EditorTools: './src/PatternBuilder_EditorTools.js',
			PatternBuilder_Runtime: './src/PatternBuilder_Runtime.js',
			PatternBuilder_Admin: './src/PatternBuilder_Admin.js',
		},
	},
	{
		...moduleConfig,
		name: 'modules',
		// The scripts build empties `build/` before it emits, so the modules wait for it.
		dependencies: [ 'scripts' ],
		entry: {
			'site-editor/pattern-actions':
				'./src/site-editor/pattern-actions.js',
			'site-editor/pattern-settings-fields':
				'./src/site-editor/pattern-settings-fields.js',
			'site-editor/theme-pattern-actions':
				'./src/site-editor/theme-pattern-actions.js',
			'site-editor/pattern-fields': './src/site-editor/pattern-fields.js',
			'site-editor/core-pattern-actions':
				'./src/site-editor/core-pattern-actions.js',
			'site-editor/template-actions':
				'./src/site-editor/template-actions.js',
		},
		optimization: {
			...moduleConfig.optimization,
			// `--hot` asks for a shared runtime chunk, which an imported module cannot have.
			runtimeChunk: false,
		},
		plugins: [
			...moduleConfig.plugins.filter(
				( plugin ) => ! isDependencyExtraction( plugin )
			),
			new ScriptModuleExternalsPlugin( {
				// Core's own entity modules, which WordPress registers but the stock list does not know.
				requestToExternalModule: ( request ) =>
					/^@wordpress\/core-(fields|actions)\//.test( request ) ||
					undefined,
			} ),
		],
	},
];
