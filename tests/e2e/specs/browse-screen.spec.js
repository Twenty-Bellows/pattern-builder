const { test, expect } = require( '../support' );

test.describe( 'Appearance → Pattern Builder', () => {
	test( 'loads with no console errors and no PHP notices', async ( {
		page,
		patternBuilder,
		browserErrors,
		site,
	} ) => {
		await page.goto( '/wp-admin/' );
		await page
			.getByRole( 'link', { name: 'Appearance', exact: true } )
			.click();
		await page
			.getByRole( 'link', { name: 'Pattern Builder', exact: true } )
			.click();

		await expect(
			page.getByRole( 'tab', { name: 'Theme', exact: true } )
		).toHaveAttribute( 'aria-selected', 'true' );
		await expect(
			patternBuilder.tile( 'Theme Unsynced Pattern' )
		).toBeVisible();

		expect( browserErrors ).toEqual( [] );
		expect( await site.debugLog() ).toBe( '' );
	} );
} );
