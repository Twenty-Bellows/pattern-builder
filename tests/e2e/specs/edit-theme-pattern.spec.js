const { test, expect } = require( '../support' );

const FILE = 'patterns/theme_unsynced_pattern.php';

test.describe( 'Editing a theme pattern', () => {
	test( 'saves the edit into the pattern file in the theme', async ( {
		page,
		patternBuilder,
		browserErrors,
		site,
	} ) => {
		expect( await site.themeFile( FILE ) ).not.toContain(
			'Edited in a browser test'
		);

		await patternBuilder.editFromBrowser( 'Theme Unsynced Pattern' );

		const heading = patternBuilder.canvas.getByRole( 'document', {
			name: 'Block: Heading',
		} );
		await expect( heading ).toHaveText(
			'This is a Theme UNSYNCED Pattern'
		);
		await heading.fill( 'Edited in a browser test' );

		await patternBuilder.save();

		await expect
			.poll( () => site.themeFile( FILE ) )
			.toContain( 'Edited in a browser test' );
		expect( await site.debugLog() ).toBe( '' );

		// The file is what the editor reads back, not something it remembered.
		await page.reload();
		await patternBuilder.waitForEditor();
		await expect( heading ).toHaveText( 'Edited in a browser test' );

		expect( browserErrors ).toEqual( [] );
	} );
} );
