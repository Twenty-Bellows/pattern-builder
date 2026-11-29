const { test, expect, skipUnlessWordPress } = require( '../support' );

const LOCK = 'This pattern cannot be edited.';

/**
 * What the list is expected to say about each kind of pattern.
 */
const LABELS = [
	[ 'Theme Unsynced Pattern', 'Theme' ],
	[ 'Theme Synced Pattern', 'Theme · Synced' ],
	[ 'A site pattern', 'Site' ],
	[ 'A synced site pattern', 'Site · Synced' ],
	[ 'Plugin Banner', 'Plugin' ],
];

test.describe( 'Titles and labels in the Site Editor’s Patterns list', () => {
	skipUnlessWordPress( '>= 7.2' );

	test.beforeEach( async ( { requestUtils, site } ) => {
		await site.registerPluginPattern();

		for ( const [ title, meta ] of [
			[ 'A site pattern', { wp_pattern_sync_status: 'unsynced' } ],
			[ 'A synced site pattern', {} ],
		] ) {
			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/blocks',
				data: {
					title,
					content:
						'<!-- wp:paragraph --><p>Mine</p><!-- /wp:paragraph -->',
					status: 'publish',
					meta,
				},
			} );
		}
	} );

	test( 'each pattern says where it comes from', async ( {
		patternBuilder,
		browserErrors,
		site,
	} ) => {
		await patternBuilder.visitSiteEditorPatterns();

		for ( const [ title, label ] of LABELS ) {
			await expect(
				patternBuilder
					.siteEditorPattern( title )
					.getByText( label, { exact: true } )
			).toBeVisible();
		}

		expect( browserErrors ).toEqual( [] );
		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'a theme pattern has no lock, and a plugin’s keeps the one it has', async ( {
		patternBuilder,
	} ) => {
		await patternBuilder.visitSiteEditorPatterns();

		await expect(
			patternBuilder
				.siteEditorPattern( 'Plugin Banner' )
				.getByText( LOCK )
		).toHaveCount( 1 );
		await expect(
			patternBuilder.siteEditorPatterns.getByText( LOCK )
		).toHaveCount( 1 );
	} );

	for ( const [ kind, title, slug ] of [
		[
			'an unsynced',
			'Theme Unsynced Pattern',
			'simple-theme/theme-unsynced-pattern',
		],
		[
			'a synced',
			'Theme Synced Pattern',
			'simple-theme/theme-synced-pattern',
		],
	] ) {
		test( `the title of ${ kind } theme pattern is a link that opens it in the editor`, async ( {
			page,
			patternBuilder,
		} ) => {
			await patternBuilder.visitSiteEditorPatterns();

			await patternBuilder
				.siteEditorPattern( title )
				.getByRole( 'link', { name: title, exact: true } )
				.click();
			await patternBuilder.waitForEditor();

			const url = new URL( page.url() );
			expect( url.searchParams.get( 'pattern' ) ).toBe( slug );
			expect( url.searchParams.get( 'back' ) ).toContain(
				'site-editor.php'
			);
			await expect(
				patternBuilder.canvas.locator( '[data-block]' ).first()
			).toBeVisible();
		} );
	}

	test( 'a site pattern’s title is still WordPress’s own, and a plugin’s is not a link', async ( {
		page,
		patternBuilder,
	} ) => {
		await patternBuilder.visitSiteEditorPatterns();

		await expect(
			patternBuilder
				.siteEditorPattern( 'Plugin Banner' )
				.getByRole( 'link' )
		).toHaveCount( 0 );

		await patternBuilder
			.siteEditorPattern( 'A site pattern' )
			.getByText( 'A site pattern', { exact: true } )
			.click();
		await expect( page ).toHaveURL( /site-editor\.php.*wp_block/ );
	} );

	test( 'the table says the same, sorts by the label, and shows Edit on a theme pattern’s row', async ( {
		page,
		patternBuilder,
	} ) => {
		await patternBuilder.visitSiteEditorPatterns();
		await patternBuilder.setSiteEditorPatternsLayout( 'Table' );

		for ( const [ title, label ] of LABELS ) {
			await expect(
				patternBuilder
					.siteEditorPatternRow( title )
					.getByRole( 'cell', { name: label, exact: true } )
			).toBeVisible();
		}
		await expect(
			patternBuilder.siteEditorPatterns.getByText( LOCK )
		).toHaveCount( 1 );

		const row = patternBuilder.siteEditorPatternRow(
			'Theme Synced Pattern'
		);
		await expect(
			row.getByRole( 'link', {
				name: 'Theme Synced Pattern',
				exact: true,
			} )
		).toBeVisible();
		await expect(
			row.getByRole( 'button', { name: 'Edit', exact: true } )
		).toHaveCount( 1 );
		await expect(
			patternBuilder
				.siteEditorPatternRow( 'Plugin Banner' )
				.getByRole( 'button', { name: 'Edit', exact: true } )
		).toHaveCount( 0 );

		await patternBuilder.siteEditorPatterns
			.getByRole( 'columnheader' )
			.getByRole( 'button', { name: 'Sync status', exact: true } )
			.click();
		await page
			.getByRole( 'menuitemradio', { name: /Sort ascending/ } )
			.click();
		await page.keyboard.press( 'Escape' );

		// Each label once, in the order the rows now come.
		const labelsInOrder = async () =>
			(
				await patternBuilder.siteEditorPatterns
					.getByRole( 'row' )
					.locator( '.fields-field__pattern-sync-status' )
					.allInnerTexts()
			).filter( ( label, index, all ) => all[ index - 1 ] !== label );

		await expect
			.poll( labelsInOrder )
			.toEqual( [
				'Theme · Synced',
				'Theme',
				'Site · Synced',
				'Site',
				'Plugin',
			] );
	} );

	test( 'WordPress’s sync status filter still finds the synced site patterns', async ( {
		page,
		patternBuilder,
	} ) => {
		await patternBuilder.visitSiteEditorPatterns();

		await patternBuilder.siteEditorPatterns
			.getByRole( 'button', { name: /Sync status/ } )
			.first()
			.click();
		await page.getByRole( 'option', { name: /^Synced/ } ).click();

		await expect(
			patternBuilder.siteEditorPattern( 'A synced site pattern' )
		).toBeVisible();
		await expect(
			patternBuilder.siteEditorPattern( 'A site pattern' )
		).toHaveCount( 0 );
	} );
} );
