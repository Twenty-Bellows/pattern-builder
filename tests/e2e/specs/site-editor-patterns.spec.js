const { test, expect, skipUnlessWordPress } = require( '../support' );

test.describe( 'The Site Editor’s Patterns list', () => {
	test( 'loads and lists the theme’s patterns', async ( {
		patternBuilder,
		site,
	} ) => {
		await patternBuilder.visitSiteEditorPatterns();

		await expect(
			patternBuilder.siteEditorPatterns.getByText(
				'Theme Unsynced Pattern',
				{ exact: true }
			)
		).toBeVisible();
		await expect( patternBuilder.siteEditorPatternActions ).toHaveCount(
			7
		);
		expect( await site.debugLog() ).toBe( '' );
	} );

	test.describe( 'on WordPress 7.2', () => {
		skipUnlessWordPress( '>= 7.2' );

		test( 'lays the patterns out as a grid', async ( {
			patternBuilder,
		} ) => {
			await patternBuilder.visitSiteEditorPatterns();

			await expect(
				patternBuilder.siteEditorPatterns
					.getByRole( 'grid' )
					.getByRole( 'gridcell' )
			).toHaveCount( 7 );
		} );
	} );
} );
