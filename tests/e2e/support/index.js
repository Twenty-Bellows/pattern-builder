/**
 * What a spec imports: `test` and `expect`, with the fixtures every browser
 * test of this plugin starts from.
 *
 *     const { test, expect, skipUnlessWordPress } = require( '../support' );
 *
 * From @wordpress/e2e-test-utils-playwright: `page`, `admin`, `editor`,
 * `pageUtils`, `requestUtils`.
 *
 * Added here:
 * - `site`            The site under test: `wpVersion`, `isWordPress()`,
 *                     `reset()`, `themeFile()`, `themeFiles()`, `debugLog()`,
 *                     `registerPluginPattern()`.
 * - `patternBuilder`  The plugin's screens: `visit()`, `tile()`,
 *                     `editFromBrowser()`, `edit()`, `canvas`, `save()`, and
 *                     the Site Editor's Patterns list,
 *                     `visitSiteEditorPatterns()`, `siteEditorPatterns`,
 *                     `siteEditorPattern()`, `siteEditorPatternRow()`,
 *                     `setSiteEditorPatternsLayout()` and
 *                     `siteEditorPatternAction()`, and `snackbar()`.
 * - `browserErrors`   Every console error and uncaught exception the page has
 *                     raised so far, for a test that asserts there were none.
 *                     It leaves out what recording a trace raises in a tile's
 *                     frame; see `browser-errors.js`.
 *
 * Every test starts from a reset site without asking: a fresh copy of the
 * fixture theme, an empty database, an empty debug log.
 */
const base = require( '@wordpress/e2e-test-utils-playwright' );
const { Site } = require( './site' );
const { PatternBuilder } = require( './pattern-builder' );
const { isTraceSnapshotNoise } = require( './browser-errors' );

const test = base.test.extend( {
	site: [
		async ( { requestUtils }, provide ) => {
			await provide( await Site.connect( requestUtils ) );
		},
		{ scope: 'worker' },
	],

	resetSite: [
		async ( { site }, provide ) => {
			await site.reset();
			await provide();
		},
		{ auto: true },
	],

	browserErrors: async ( { page }, provide ) => {
		const errors = [];

		page.on( 'console', ( message ) => {
			if (
				message.type() === 'error' &&
				! isTraceSnapshotNoise( message.text() )
			) {
				errors.push(
					`${ message.text() } (${ message.location().url })`
				);
			}
		} );
		page.on( 'pageerror', ( error ) => {
			errors.push( `Uncaught: ${ error.message }` );
		} );

		await provide( errors );
	},

	patternBuilder: async ( { page, admin }, provide ) => {
		await provide( new PatternBuilder( { page, admin } ) );
	},
} );

/**
 * Skips the tests of the enclosing `describe` (or of the file) on a site whose
 * WordPress is outside a range. The site is asked; nothing is configured.
 *
 *     skipUnlessWordPress( '>= 7.2' );
 *
 * @param {string} range `7.2`, `>= 7.2`, `< 7.2` and so on.
 */
function skipUnlessWordPress( range ) {
	test.skip(
		( { site } ) => ! site.isWordPress( range ),
		`Needs WordPress ${ range }.`
	);
}

module.exports = { test, expect: base.expect, skipUnlessWordPress };
