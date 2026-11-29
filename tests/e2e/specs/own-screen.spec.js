const { test, expect, skipUnlessWordPress } = require( '../support' );

const HIDDEN = 'Theme Unsynced Pattern';
const HIDDEN_ID = 'simple-theme/theme-unsynced-pattern';

/**
 * The tabs of the screen, as a person reads them.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {import('@playwright/test').Locator} The tabs.
 */
const tabs = ( page ) =>
	page
		.getByRole( 'tablist', { name: 'Pattern Builder sections' } )
		.getByRole( 'tab' );

/**
 * One tab, by its name.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string}                          name The tab's name.
 * @return {import('@playwright/test').Locator} The tab.
 */
const tab = ( page, name ) => page.getByRole( 'tab', { name, exact: true } );

/**
 * Takes a theme pattern out of the inserter, as its `Inserter: no` header does.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils Authenticated REST client.
 */
async function hideFromInserter( requestUtils ) {
	await requestUtils.rest( {
		method: 'PUT',
		path: `/pattern-builder/v1/patterns/${ HIDDEN_ID }`,
		data: { inserter: false },
	} );
}

test.describe( 'Pattern Builder’s own screen, beside the Site Editor’s Patterns list', () => {
	skipUnlessWordPress( '>= 7.2' );

	test( 'leads with what the Site Editor has no place for, and keeps Theme', async ( {
		page,
		patternBuilder,
		browserErrors,
		site,
	} ) => {
		await patternBuilder.visit();

		await expect( tabs( page ) ).toHaveText( [
			'My collections',
			'Directory',
			'Agent',
			'Theme',
		] );

		// Nobody is connected, and the cloud tabs are a sign-in form until someone is.
		await expect( tab( page, 'Theme' ) ).toHaveAttribute(
			'aria-selected',
			'true'
		);
		await expect( patternBuilder.tile( 'Binding Sample' ) ).toBeVisible();

		await tab( page, 'My collections' ).click();
		await expect(
			page.getByRole( 'button', { name: 'Sign in & connect' } )
		).toBeVisible();

		await tab( page, 'Agent' ).click();
		await expect( tab( page, 'Agent' ) ).toHaveAttribute(
			'aria-selected',
			'true'
		);
		await expect(
			page.getByRole( 'main' ).getByRole( 'heading' ).first()
		).toBeVisible();

		expect( browserErrors ).toEqual( [] );
		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'opens on My collections for someone connected to the cloud', async ( {
		page,
		patternBuilder,
		browserErrors,
		site,
	} ) => {
		await site.connectCloudAccount();
		await patternBuilder.visit();

		await expect( tab( page, 'My collections' ) ).toHaveAttribute(
			'aria-selected',
			'true'
		);
		await expect(
			page.getByText( /Connected as E2E Account/ )
		).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: /Personal/ } )
		).toBeVisible();

		// Starting a blank theme pattern is this screen's job on every tab.
		await page
			.getByRole( 'button', { name: 'Add Theme Pattern', exact: true } )
			.click();
		const dialog = page.getByRole( 'dialog', {
			name: 'Create theme pattern',
		} );
		await dialog
			.getByRole( 'textbox', { name: 'Name' } )
			.fill( 'From My Collections' );
		await dialog
			.getByRole( 'button', { name: 'Add', exact: true } )
			.click();

		await patternBuilder.waitForEditor();
		expect( await site.themeFiles() ).toContain(
			'patterns/from-my-collections.php'
		);
		expect( browserErrors ).toEqual( [] );
		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'opens on the tab an address names, connected or not', async ( {
		page,
		admin,
		site,
	} ) => {
		await site.connectCloudAccount();
		await admin.visitAdminPage(
			'themes.php',
			'page=pattern-builder&tab=agents'
		);

		await expect( tab( page, 'Agent' ) ).toHaveAttribute(
			'aria-selected',
			'true'
		);

		await admin.visitAdminPage(
			'themes.php',
			'page=pattern-builder&tab=theme'
		);

		await expect( tab( page, 'Theme' ) ).toHaveAttribute(
			'aria-selected',
			'true'
		);
	} );

	for ( const old of [ 'user', 'plugin' ] ) {
		test( `an address naming the ${ old } tab opens Theme, with the way to the Site Editor`, async ( {
			page,
			admin,
			patternBuilder,
			site,
		} ) => {
			await site.connectCloudAccount();
			await admin.visitAdminPage(
				'themes.php',
				`page=pattern-builder&tab=${ old }`
			);

			await expect( tab( page, 'Theme' ) ).toHaveAttribute(
				'aria-selected',
				'true'
			);
			await expect(
				patternBuilder.tile( 'Binding Sample' )
			).toBeVisible();
			await expect(
				page.getByRole( 'link', { name: 'Manage all patterns' } )
			).toBeVisible();
		} );
	}

	test( 'Theme lists a pattern not shown in the inserter, which the Site Editor leaves out', async ( {
		page,
		patternBuilder,
		requestUtils,
		site,
	} ) => {
		await hideFromInserter( requestUtils );
		expect(
			await site.themeFile( 'patterns/theme_unsynced_pattern.php' )
		).toContain( 'Inserter: no' );

		await patternBuilder.visit();

		await expect( patternBuilder.tile( HIDDEN ) ).toBeVisible();

		// On its own, under the words the header uses.
		await page
			.getByRole( 'button', { name: /^Not shown in the inserter\s*1$/ } )
			.click();
		await expect( patternBuilder.tile( HIDDEN ) ).toBeVisible();
		await expect( patternBuilder.tile( 'Binding Sample' ) ).toHaveCount(
			0
		);

		// It still opens from here.
		await patternBuilder.select( HIDDEN );
		await patternBuilder.details
			.getByRole( 'button', { name: 'Edit', exact: true } )
			.click();
		await patternBuilder.waitForEditor();
		expect( new URL( page.url() ).searchParams.get( 'pattern' ) ).toBe(
			HIDDEN_ID
		);

		await patternBuilder.visitSiteEditorPatterns();
		await expect(
			patternBuilder.siteEditorPattern( 'Binding Sample' )
		).toBeVisible();
		await expect( patternBuilder.siteEditorPattern( HIDDEN ) ).toHaveCount(
			0
		);
	} );

	test( 'the Theme tab points at the Site Editor’s Patterns list', async ( {
		page,
		patternBuilder,
	} ) => {
		await patternBuilder.visit();
		await page.getByRole( 'link', { name: 'Manage all patterns' } ).click();

		await patternBuilder.siteEditorPatternActions.first().waitFor();
		expect( new URL( page.url() ).pathname ).toMatch( /site-editor\.php$/ );
		await expect(
			patternBuilder.siteEditorPattern( 'Binding Sample' )
		).toBeVisible();

		// Only Theme says so: the other tabs are not lists of patterns that moved.
		await patternBuilder.visit();
		await tab( page, 'Agent' ).click();
		await expect(
			page.getByRole( 'link', { name: 'Manage all patterns' } )
		).toHaveCount( 0 );
	} );

	test( 'a plugin’s pattern can still be exported, from its row in the Site Editor', async ( {
		page,
		patternBuilder,
		site,
	} ) => {
		await site.registerPluginPattern();
		await patternBuilder.visitSiteEditorPatterns();

		const download = page.waitForEvent( 'download' );
		await patternBuilder.siteEditorPatternAction(
			'Plugin Banner',
			'Export as JSON'
		);
		const file = await download;

		expect( file.suggestedFilename() ).toBe( 'banner.json' );

		const stream = await file.createReadStream();
		let body = '';
		for await ( const chunk of stream ) {
			body += chunk;
		}

		expect( JSON.parse( body ) ).toMatchObject( {
			title: 'Plugin Banner',
			slug: 'banner',
			content: expect.stringContaining( 'From a plugin' ),
		} );
	} );
} );

test.describe( 'Pattern Builder’s own screen, before WordPress 7.2', () => {
	skipUnlessWordPress( '< 7.2' );

	test( 'has the six tabs it has always had, and opens on Theme', async ( {
		page,
		patternBuilder,
		site,
	} ) => {
		await patternBuilder.visit();

		await expect( tabs( page ) ).toHaveText( [
			'Theme',
			'User',
			'Plugin',
			'Uploaded',
			'Directory',
			'Agents',
		] );
		await expect( tab( page, 'Theme' ) ).toHaveAttribute(
			'aria-selected',
			'true'
		);
		await expect(
			page.getByRole( 'link', { name: 'Manage all patterns' } )
		).toHaveCount( 0 );

		// Being connected changes nothing here.
		await site.connectCloudAccount();
		await patternBuilder.visit();
		await expect( tab( page, 'Theme' ) ).toHaveAttribute(
			'aria-selected',
			'true'
		);
	} );

	test( 'every tab loads, and an address still names one', async ( {
		page,
		admin,
		patternBuilder,
		requestUtils,
		browserErrors,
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

		await admin.visitAdminPage(
			'themes.php',
			'page=pattern-builder&tab=user'
		);
		await expect( tab( page, 'User' ) ).toHaveAttribute(
			'aria-selected',
			'true'
		);
		await expect( patternBuilder.tile( 'A site pattern' ) ).toBeVisible();

		await tab( page, 'Plugin' ).click();
		await expect( patternBuilder.tile( 'Plugin Banner' ) ).toBeVisible();

		await tab( page, 'Uploaded' ).click();
		await expect(
			page.getByRole( 'button', { name: 'Sign in & connect' } )
		).toBeVisible();

		await tab( page, 'Directory' ).click();
		await expect(
			page.getByRole( 'button', { name: 'Sign in & connect' } )
		).toBeVisible();

		await tab( page, 'Agents' ).click();
		await expect( tab( page, 'Agents' ) ).toHaveAttribute(
			'aria-selected',
			'true'
		);

		await tab( page, 'Theme' ).click();
		await expect( patternBuilder.tile( 'Binding Sample' ) ).toBeVisible();

		expect( browserErrors ).toEqual( [] );
		expect( await site.debugLog() ).toBe( '' );
	} );
} );
