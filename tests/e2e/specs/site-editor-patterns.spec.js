const { test, expect, skipUnlessWordPress } = require( '../support' );

test.describe( 'The Site Editor’s Patterns list', () => {
	skipUnlessWordPress( '>= 7.2' );

	test( 'loads and lists the theme’s patterns', async ( {
		patternBuilder,
		site,
	} ) => {
		await patternBuilder.visitSiteEditorPatterns();

		await expect(
			patternBuilder.siteEditorPatterns.getByRole( 'gridcell', {
				name: 'Theme Unsynced Pattern',
			} )
		).toBeVisible();
		await expect(
			patternBuilder.siteEditorPatterns.getByRole( 'gridcell' )
		).toHaveCount( 7 );
		expect( await site.debugLog() ).toBe( '' );
	} );
} );
