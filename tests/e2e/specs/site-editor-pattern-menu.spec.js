const { test, expect, skipUnlessWordPress } = require( '../support' );

const PARAGRAPH = '<!-- wp:paragraph --><p>Mine</p><!-- /wp:paragraph -->';

/**
 * Makes a site pattern.
 *
 * @param {Object} requestUtils The REST helper.
 * @param {string} title        Its title.
 * @param {string} content      Its markup.
 * @return {Promise<Object>} The pattern.
 */
const createSitePattern = ( requestUtils, title, content = PARAGRAPH ) =>
	requestUtils.rest( {
		method: 'POST',
		path: '/wp/v2/blocks',
		data: {
			title,
			content,
			status: 'publish',
			meta: { wp_pattern_sync_status: 'unsynced' },
		},
	} );

/**
 * WordPress's own actions on a site pattern's row, as this plugin leaves them:
 * all of them, with Duplicate last among them.
 */
const CORE_SITE_MENU = [
	'Delete…',
	'Edit',
	'Rename…',
	'Export as JSON',
	'Duplicate…',
];

test.describe( 'The Actions menu in the Site Editor’s Patterns list', () => {
	skipUnlessWordPress( '>= 7.2' );

	test( 'opens a theme pattern, duplicates it, deletes one a page uses, and moves a site pattern to the theme', async ( {
		page,
		patternBuilder,
		requestUtils,
		site,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/pages',
			data: {
				title: 'A page that uses it',
				content:
					'<!-- wp:pattern {"slug":"simple-theme/theme-synced-pattern"} /-->',
				status: 'publish',
			},
		} );
		await createSitePattern( requestUtils, 'A site pattern' );

		// Opens a theme pattern from the list.
		await patternBuilder.visitSiteEditorPatterns();
		await patternBuilder.siteEditorPatternAction(
			'Theme Unsynced Pattern',
			'Edit'
		);
		await patternBuilder.waitForEditor();
		expect( new URL( page.url() ).searchParams.get( 'pattern' ) ).toBe(
			'simple-theme/theme-unsynced-pattern'
		);

		// Duplicates it: another theme pattern, not a site pattern.
		await patternBuilder.visitSiteEditorPatterns();
		await patternBuilder.siteEditorPatternAction(
			'Theme Unsynced Pattern',
			'Duplicate…'
		);
		const duplicate = page.getByRole( 'dialog', {
			name: 'Duplicate pattern',
		} );
		await expect( duplicate.getByLabel( 'Name' ) ).toHaveValue(
			'Theme Unsynced Pattern (Copy)'
		);
		await duplicate
			.getByRole( 'button', { name: 'Duplicate', exact: true } )
			.click();
		await expect(
			patternBuilder.snackbar(
				'"Theme Unsynced Pattern (Copy)" duplicated.'
			)
		).toBeVisible();
		await expect(
			patternBuilder
				.siteEditorPattern( 'Theme Unsynced Pattern (Copy)' )
				.getByText( 'Theme', { exact: true } )
		).toBeVisible();
		const afterDuplicate = await site.themeFiles();
		expect(
			afterDuplicate.filter( ( file ) => file.startsWith( 'patterns/' ) )
		).toHaveLength( 9 );

		// Deletes one a page uses: asked first, with the page named.
		await patternBuilder.siteEditorPatternAction(
			'Theme Synced Pattern',
			'Delete'
		);
		const question = page.getByRole( 'dialog', {
			name: 'Delete this pattern?',
		} );
		await expect( question ).toContainText( 'A page that uses it' );
		await question
			.getByRole( 'button', { name: 'Delete', exact: true } )
			.click();
		await expect(
			patternBuilder.snackbar( '"Theme Synced Pattern" deleted.' )
		).toBeVisible();
		await expect(
			patternBuilder.siteEditorPattern( 'Theme Synced Pattern' )
		).toHaveCount( 0 );
		expect( await site.themeFiles() ).not.toContain(
			'patterns/theme_synced_pattern.php'
		);

		// Moves a site pattern to the theme.
		await patternBuilder.siteEditorPatternAction(
			'A site pattern',
			'Move to theme'
		);
		await expect(
			patternBuilder.snackbar( '"A site pattern" moved to the theme.' )
		).toBeVisible();
		await expect(
			patternBuilder
				.siteEditorPattern( 'A site pattern' )
				.getByText( 'Theme', { exact: true } )
		).toBeVisible();
		expect(
			( await site.themeFiles() ).filter( ( file ) =>
				file.startsWith( 'patterns/' )
			)
		).toHaveLength( 9 );
		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'each kind of pattern has its own menu', async ( {
		patternBuilder,
		requestUtils,
		site,
		page,
	} ) => {
		await site.registerPluginPattern();
		await createSitePattern( requestUtils, 'A site pattern' );
		await patternBuilder.visitSiteEditorPatterns();

		const menuOf = async ( title ) => {
			const menu =
				await patternBuilder.openSiteEditorPatternActions( title );
			const items = await menu.getByRole( 'menuitem' ).allInnerTexts();
			await page.keyboard.press( 'Escape' );
			await expect( menu ).toBeHidden();
			return items;
		};

		// Not connected to the cloud, so there is no collection to save to.
		expect( await menuOf( 'Theme Unsynced Pattern' ) ).toEqual( [
			'Edit',
			'Rename…',
			'Duplicate…',
			'Move to site',
			'Delete',
		] );
		expect( await menuOf( 'Plugin Banner' ) ).toEqual( [
			'Copy to theme',
		] );
		expect( await menuOf( 'A site pattern' ) ).toEqual( [
			'Move to theme',
			...CORE_SITE_MENU,
		] );
	} );

	test( 'Rename changes a theme pattern’s title and nothing else', async ( {
		page,
		patternBuilder,
		site,
	} ) => {
		const before = await site.themeFile(
			'patterns/theme_unsynced_pattern.php'
		);

		await patternBuilder.visitSiteEditorPatterns();
		await patternBuilder.siteEditorPatternAction(
			'Theme Unsynced Pattern',
			'Rename…'
		);
		const rename = page.getByRole( 'dialog', { name: 'Rename' } );
		await expect( rename.getByLabel( 'Name' ) ).toHaveValue(
			'Theme Unsynced Pattern'
		);
		await rename.getByLabel( 'Name' ).fill( 'A better name' );
		await rename
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();

		await expect( patternBuilder.snackbar( 'Name updated' ) ).toBeVisible();
		await expect(
			patternBuilder
				.siteEditorPattern( 'A better name' )
				.getByRole( 'link', { name: 'A better name', exact: true } )
		).toBeVisible();

		const after = await site.themeFile(
			'patterns/theme_unsynced_pattern.php'
		);
		expect( after ).toContain( 'Title: A better name' );
		expect( after ).toBe(
			before.replace(
				'Title: Theme Unsynced Pattern',
				'Title: A better name'
			)
		);
	} );

	test( 'Delete does not ask about a pattern nothing uses', async ( {
		page,
		patternBuilder,
		site,
	} ) => {
		await patternBuilder.visitSiteEditorPatterns();
		await patternBuilder.siteEditorPatternAction(
			'Binding Sample',
			'Delete'
		);

		await expect(
			patternBuilder.snackbar( '"Binding Sample" deleted.' )
		).toBeVisible();
		await expect( page.getByRole( 'dialog' ) ).toHaveCount( 0 );
		await expect(
			patternBuilder.siteEditorPattern( 'Binding Sample' )
		).toHaveCount( 0 );
		expect( await site.themeFiles() ).not.toContain(
			'patterns/binding_sample.php'
		);
	} );

	test( 'Move to site turns a theme pattern into a site pattern', async ( {
		patternBuilder,
		site,
	} ) => {
		await patternBuilder.visitSiteEditorPatterns();
		await patternBuilder.siteEditorPatternAction(
			'Binding Sample',
			'Move to site'
		);

		await expect(
			patternBuilder.snackbar( '"Binding Sample" moved to the site.' )
		).toBeVisible();
		await expect(
			patternBuilder
				.siteEditorPattern( 'Binding Sample' )
				.getByText( 'Site · Synced', { exact: true } )
		).toBeVisible();
		expect( await site.themeFiles() ).not.toContain(
			'patterns/binding_sample.php'
		);
	} );

	test( 'Move to site is refused, with the reason, for a pattern a theme file places', async ( {
		page,
		patternBuilder,
		site,
	} ) => {
		await patternBuilder.visitSiteEditorPatterns();
		await patternBuilder.siteEditorPatternAction(
			'Theme Unsynced Pattern',
			'Move to site'
		);

		const refusal = page.getByRole( 'dialog', {
			name: 'This pattern is used by the theme',
		} );
		await expect( refusal ).toContainText(
			'patterns/theme_nested_pattern.php'
		);
		await refusal.getByText( 'Close', { exact: true } ).click();
		await expect( refusal ).toHaveCount( 0 );

		expect( await site.themeFiles() ).toContain(
			'patterns/theme_unsynced_pattern.php'
		);
		await expect(
			patternBuilder
				.siteEditorPattern( 'Theme Unsynced Pattern' )
				.getByText( 'Theme', { exact: true } )
		).toBeVisible();
	} );

	test( 'Copy to theme makes a theme pattern of a plugin’s', async ( {
		patternBuilder,
		site,
	} ) => {
		await site.registerPluginPattern();
		await patternBuilder.visitSiteEditorPatterns();
		await patternBuilder.siteEditorPatternAction(
			'Plugin Banner',
			'Copy to theme'
		);

		await expect(
			patternBuilder.snackbar( 'Copied into your theme.' )
		).toBeVisible();
		await expect(
			patternBuilder.siteEditorPatterns
				.getByRole( 'gridcell' )
				.filter( { hasText: 'Plugin Banner' } )
				.getByText( 'Theme', { exact: true } )
		).toBeVisible();
		expect(
			( await site.themeFiles() ).filter( ( file ) =>
				file.startsWith( 'patterns/' )
			)
		).toHaveLength( 9 );
	} );

	test( 'Move to theme asks once about a color the theme doesn’t have, and adds it', async ( {
		page,
		patternBuilder,
		requestUtils,
		site,
	} ) => {
		const [ theme ] = await requestUtils.rest( {
			path: '/wp/v2/themes',
			params: { status: 'active' },
		} );
		const styles = {
			id: theme._links[ 'wp:user-global-styles' ][ 0 ].href
				.split( '/' )
				.pop(),
		};
		// A color saved on the site while saves of styles stayed there: with the switch
		// on, saving it would have put it in the theme.
		await site.setSaveToTheme( false );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/global-styles/${ styles.id }`,
			data: {
				settings: {
					color: {
						palette: {
							custom: [
								{
									slug: 'e2e-brand',
									name: 'E2E Brand',
									color: '#123456',
								},
							],
						},
					},
				},
			},
		} );
		await site.setSaveToTheme( true );
		await createSitePattern(
			requestUtils,
			'A branded pattern',
			'<!-- wp:paragraph {"textColor":"e2e-brand"} --><p class="has-e2e-brand-color has-text-color">Mine</p><!-- /wp:paragraph -->'
		);

		await patternBuilder.visitSiteEditorPatterns();
		await patternBuilder.siteEditorPatternAction(
			'A branded pattern',
			'Move to theme'
		);

		const question = page.getByRole( 'dialog', { name: 'Move to theme?' } );
		const add = question.getByRole( 'checkbox', {
			name: 'This pattern uses 1 color your theme doesn’t have. Add it to the theme?',
		} );
		await expect( add ).toBeChecked();
		await expect( question ).toContainText( 'E2E Brand' );
		await question
			.getByRole( 'button', { name: 'Move to theme', exact: true } )
			.click();

		await expect(
			patternBuilder.snackbar( '"A branded pattern" moved to the theme.' )
		).toBeVisible();
		const themeJson = JSON.parse( await site.themeFile( 'theme.json' ) );
		expect( themeJson.settings.color.palette ).toContainEqual( {
			slug: 'e2e-brand',
			name: 'E2E Brand',
			color: '#123456',
		} );
	} );
	test( 'WordPress’s own Duplicate still duplicates a site pattern', async ( {
		page,
		patternBuilder,
		requestUtils,
	} ) => {
		await createSitePattern( requestUtils, 'A site pattern' );
		await patternBuilder.visitSiteEditorPatterns();
		await patternBuilder.siteEditorPatternAction(
			'A site pattern',
			'Duplicate…'
		);

		const duplicate = page.getByRole( 'dialog', {
			name: 'Duplicate pattern',
		} );
		await expect( duplicate.getByLabel( 'Name' ) ).toHaveValue(
			'A site pattern (Copy)'
		);
		await duplicate
			.getByRole( 'button', { name: 'Duplicate', exact: true } )
			.click();

		await expect(
			patternBuilder.snackbar( '"A site pattern (Copy)" duplicated.' )
		).toBeVisible();
		await expect(
			patternBuilder
				.siteEditorPattern( 'A site pattern (Copy)' )
				.getByText( 'Site', { exact: true } )
		).toBeVisible();
	} );

	test( 'none of the plugin’s actions is in the menu of a site pattern open in an editor', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		const pattern = await createSitePattern(
			requestUtils,
			'A site pattern'
		);
		const documentActions = async () => {
			await page
				.getByRole( 'region', { name: 'Editor settings' } )
				.getByRole( 'button', { name: 'Actions', exact: true } )
				.click();
			const menu = page.getByRole( 'menu', { name: 'Actions' } );
			await menu.waitFor();
			return menu.getByRole( 'menuitem' ).allInnerTexts();
		};
		const ours = /theme|site|collection/i;

		await admin.visitAdminPage(
			'site-editor.php',
			`p=%2Fwp_block%2F${ pattern.id }&canvas=edit`
		);
		const inSiteEditor = await documentActions();
		expect( inSiteEditor ).toContain( 'Duplicate…' );
		expect( inSiteEditor.filter( ( item ) => ours.test( item ) ) ).toEqual(
			[]
		);

		await admin.visitAdminPage(
			'post.php',
			`post=${ pattern.id }&action=edit`
		);
		const inPostEditor = await documentActions();
		expect( inPostEditor ).toContain( 'Duplicate…' );
		expect( inPostEditor.filter( ( item ) => ours.test( item ) ) ).toEqual(
			[]
		);
	} );

	test( 'a question does not follow the person to another screen', async ( {
		page,
		admin,
		patternBuilder,
	} ) => {
		// Reached from another of the Site Editor's screens, so Back stays inside it.
		await admin.visitAdminPage( 'site-editor.php' );
		await page
			.getByRole( 'button', { name: 'Patterns', exact: true } )
			.click();
		await patternBuilder.siteEditorPatternActions.first().waitFor();

		// Placed by another of the theme's patterns, so deleting it asks first.
		await patternBuilder.siteEditorPatternAction(
			'Theme Unsynced Pattern',
			'Delete'
		);
		const question = page.getByRole( 'dialog', {
			name: 'Delete this pattern?',
		} );
		await expect( question ).toBeVisible();

		await page.goBack();

		await expect( question ).toHaveCount( 0 );
		await expect( page.getByRole( 'dialog' ) ).toHaveCount( 0 );
	} );

	test.describe( 'when one of the plugin’s modules does not load', () => {
		const menuOf = async ( page, patternBuilder, title ) => {
			const menu =
				await patternBuilder.openSiteEditorPatternActions( title );
			const items = await menu.getByRole( 'menuitem' ).allInnerTexts();
			await page.keyboard.press( 'Escape' );
			await expect( menu ).toBeHidden();
			return items;
		};
		const uncaught = ( errors ) =>
			errors.filter( ( error ) => error.startsWith( 'Uncaught' ) );

		test( 'without the actions module a site pattern’s menu is WordPress’s own', async ( {
			page,
			patternBuilder,
			requestUtils,
			browserErrors,
		} ) => {
			await createSitePattern( requestUtils, 'A site pattern' );
			await page.route(
				'**/build/site-editor/pattern-actions.js*',
				( route ) => route.abort()
			);
			await patternBuilder.visitSiteEditorPatterns();

			expect(
				await menuOf( page, patternBuilder, 'A site pattern' )
			).toEqual( CORE_SITE_MENU );
			// Core's Duplicate is still kept off a theme pattern, which leaves it nothing to offer.
			await expect(
				patternBuilder
					.siteEditorPattern( 'Theme Unsynced Pattern' )
					.getByRole( 'button', { name: 'Actions', exact: true } )
			).toBeDisabled();
			expect( uncaught( browserErrors ) ).toEqual( [] );
		} );

		test( 'without the module that narrows it, only WordPress’s Duplicate is missing', async ( {
			page,
			patternBuilder,
			requestUtils,
			browserErrors,
		} ) => {
			await createSitePattern( requestUtils, 'A site pattern' );
			await page.route(
				'**/build/site-editor/core-pattern-actions.js*',
				( route ) => route.abort()
			);
			await patternBuilder.visitSiteEditorPatterns();

			expect(
				await menuOf( page, patternBuilder, 'A site pattern' )
			).toEqual( [
				'Move to theme',
				...CORE_SITE_MENU.filter( ( item ) => item !== 'Duplicate…' ),
			] );
			expect(
				await menuOf( page, patternBuilder, 'Theme Unsynced Pattern' )
			).toEqual( [
				'Edit',
				'Rename…',
				'Duplicate…',
				'Move to site',
				'Delete',
			] );
			expect( uncaught( browserErrors ) ).toEqual( [] );
		} );
	} );
} );
