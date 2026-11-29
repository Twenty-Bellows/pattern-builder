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

	// Held here because a script in a tile would be reported in the same words as
	// the test runner's own attempts to run one there, which `browserErrors` leaves out.
	test( 'a tile carries nothing a browser would run', async ( {
		page,
		admin,
		patternBuilder,
		requestUtils,
		site,
	} ) => {
		await site.registerPluginPattern();
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/blocks',
			data: {
				title: 'A site pattern',
				status: 'publish',
				content:
					'<!-- wp:paragraph -->\n<p>Made on the site.</p>\n<!-- /wp:paragraph -->',
			},
		} );

		const tiles = [];

		for ( const [ tab, title ] of [
			[ 'theme', 'Binding Sample' ],
			[ 'plugin', 'Plugin Banner' ],
			// Not a tab on 7.2, where the address opens Theme instead.
			...( site.isWordPress( '< 7.2' )
				? [ [ 'user', 'A site pattern' ] ]
				: [] ),
		] ) {
			await admin.visitAdminPage(
				'themes.php',
				`page=pattern-builder&tab=${ tab }`
			);
			await expect( patternBuilder.tile( title ) ).toBeVisible();
			tiles.push(
				...( await page
					.getByRole( 'main' )
					.locator( 'iframe' )
					.evaluateAll( ( frames ) =>
						frames.map( ( frame ) => frame.src )
					) )
			);
		}

		expect( tiles.length ).toBeGreaterThanOrEqual( 8 );

		for ( const tile of tiles ) {
			const response = await page.request.get( tile );
			const html = await response.text();

			expect( response.status(), tile ).toBe( 200 );
			expect( html, tile ).toContain( 'pattern-builder-tile__content' );
			expect( html, tile ).not.toMatch( /<script\b/i );
			expect( html, tile ).not.toMatch( /<[^>]+\son[a-z]+\s*=/i );
			expect( html, tile ).not.toMatch( /javascript:/i );
			expect( html, tile ).not.toMatch( /rel=["']modulepreload/i );
		}
	} );
} );
