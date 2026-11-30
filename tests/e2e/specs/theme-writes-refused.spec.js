const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( '../support' );

const HEADER = 'simple-theme//header';
const FONTS = path.join( __dirname, '../fixtures/fonts' );

const HOSTS = [
	{
		name: 'that allows no file changes',
		blocked: 'file-mods',
		reason: 'This site does not allow file changes',
	},
	{
		name: 'whose web server cannot write the theme',
		blocked: 'read-only',
		reason: 'The web server cannot write to',
	},
];

/**
 * Every file of the active theme, with what it holds.
 *
 * @param {Object} site The site.
 * @return {Promise<Object<string, string>>} Path inside the theme => contents.
 */
async function theme( site ) {
	const files = await site.themeFiles();
	const contents = await Promise.all(
		files.map( ( file ) => site.themeFile( file ) )
	);

	return Object.fromEntries(
		files.map( ( file, index ) => [ file, contents[ index ] ] )
	);
}

/**
 * Opens a template part in the Site Editor's canvas, with the site's styles
 * loaded.
 *
 * @param {Object} fixtures       The test's fixtures.
 * @param {Object} fixtures.admin The admin helper.
 * @param {Object} fixtures.page  The page.
 * @return {Promise<number>} The id of the site's Global Styles.
 */
async function openSiteEditor( { admin, page } ) {
	await admin.visitSiteEditor( {
		postId: HEADER,
		postType: 'wp_template_part',
		canvas: 'edit',
	} );
	await page
		.frameLocator( 'iframe[name="editor-canvas"]' )
		.locator( '.is-root-container' )
		.waitFor();
	await page.waitForFunction(
		( id ) =>
			window.wp.data
				.select( 'core' )
				.hasFinishedResolution( 'getEntityRecord', [
					'postType',
					'wp_template_part',
					id,
				] ) &&
			window.wp.data.select( 'core/block-editor' ).getBlockCount() > 0,
		HEADER
	);

	return page.evaluate( async () => {
		const { resolveSelect } = window.wp.data;
		const id =
			await resolveSelect(
				'core'
			).__experimentalGetCurrentGlobalStylesId();
		await resolveSelect( 'core' ).getEditedEntityRecord(
			'root',
			'globalStyles',
			id
		);
		await resolveSelect(
			'core'
		).__experimentalGetCurrentThemeBaseGlobalStyles();

		return id;
	} );
}

/**
 * Edits the site's styles the way the Styles panel does.
 *
 * @param {import('@playwright/test').Page} page  The page.
 * @param {number}                          id    The id of the Global Styles.
 * @param {Object}                          edits `settings` and `styles`.
 */
async function editStyles( page, id, edits ) {
	await page.evaluate(
		( [ recordId, changes ] ) =>
			window.wp.data
				.dispatch( 'core' )
				.editEntityRecord( 'root', 'globalStyles', recordId, changes ),
		[ id, edits ]
	);
}

/**
 * Presses WordPress's own Save, and the Save of the panel that lists what
 * changed when the editor opens one.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function saveInSiteEditor( page ) {
	await page
		.getByRole( 'region', { name: 'Editor top bar' } )
		.getByRole( 'button', { name: 'Save', exact: true } )
		.click();

	const panelSave = page
		.getByRole( 'region', { name: /(Editor publish|Save panel)/ } )
		.getByRole( 'button', { name: 'Save', exact: true } );
	const outcome = page
		.getByTestId( 'snackbar' )
		.or(
			page.getByText( /Nothing was saved|Saving failed|Updating failed/ )
		);

	await expect( panelSave.or( outcome ).first() ).toBeVisible();
	if ( await panelSave.isVisible() ) {
		await panelSave.click();
	}
}

/**
 * What the Site Editor says about a save, in a notice or a snackbar.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string}                          text What it says.
 * @return {import('@playwright/test').Locator} Where it says it.
 */
function said( page, text ) {
	return page
		.getByRole( 'region', { name: 'Editor content' } )
		.getByText( text )
		.or( page.getByTestId( 'snackbar' ).filter( { hasText: text } ) )
		.first();
}

/**
 * What the site keeps as its styles.
 *
 * @param {Object} requestUtils The REST client.
 * @param {number} id           The id of the Global Styles.
 * @return {Promise<Object>} The settings and styles, as they are stored.
 */
async function storedStyles( requestUtils, id ) {
	const record = await requestUtils.rest( {
		path: `/wp/v2/global-styles/${ id }`,
		params: { context: 'edit' },
	} );

	return { settings: record.settings, styles: record.styles };
}

/**
 * Installs a font as the Font Library does, with nothing in the site's styles
 * yet.
 *
 * @param {Object} requestUtils The REST client.
 * @return {Promise<Object>} The family, as the styles name it.
 */
async function installFont( requestUtils ) {
	const family = await requestUtils.rest( {
		method: 'POST',
		path: '/wp/v2/font-families',
		multipart: {
			font_family_settings: JSON.stringify( {
				name: 'PB Test',
				slug: 'pb-test',
				fontFamily: '"PB Test", sans-serif',
			} ),
		},
	} );
	const face = await requestUtils.rest( {
		method: 'POST',
		path: `/wp/v2/font-families/${ family.id }/font-faces`,
		multipart: {
			font_face_settings: JSON.stringify( {
				fontFamily: 'PB Test',
				fontWeight: '400',
				fontStyle: 'normal',
				src: 'font',
			} ),
			font: {
				name: 'pb-test-regular.woff2',
				mimeType: 'font/woff2',
				buffer: fs.readFileSync(
					path.join( FONTS, 'pb-test-regular.woff2' )
				),
			},
		},
	} );

	return {
		...family.font_family_settings,
		fontFace: [ face.font_face_settings ],
	};
}

for ( const host of HOSTS ) {
	test.describe( `A site ${ host.name }`, () => {
		test.skip(
			( { site } ) => host.blocked === 'read-only' && site.runsAsRoot,
			'The site’s PHP runs as root, which writes a read-only folder.'
		);

		test( 'says why on the browse screen and over a theme pattern, whose Save it takes away', async ( {
			page,
			patternBuilder,
			site,
		} ) => {
			await site.blockThemeWrites( host.blocked );
			const before = await theme( site );

			await patternBuilder.visit();
			await expect(
				page.locator( '.pattern-builder-browser__notice' )
			).toContainText( host.reason );

			await patternBuilder.editFromBrowser( 'Theme Unsynced Pattern' );
			await expect(
				page
					.getByRole( 'region', { name: 'Editor content' } )
					.getByText( host.reason )
			).toBeVisible();

			await patternBuilder.canvas
				.getByRole( 'document', { name: 'Block: Heading' } )
				.first()
				.click();
			await page.keyboard.type( ' Changed.' );
			await expect(
				page
					.getByRole( 'region', { name: 'Editor top bar' } )
					.getByRole( 'button', { name: 'Save', exact: true } )
			).toBeDisabled();

			expect( await theme( site ) ).toEqual( before );
			expect( await site.debugLog() ).toBe( '' );
		} );

		test( 'refuses Duplicate and Delete with the reason, and writes nothing', async ( {
			page,
			patternBuilder,
			site,
		} ) => {
			await site.blockThemeWrites( host.blocked );
			const before = await theme( site );

			await patternBuilder.visit();
			await patternBuilder.select( 'Theme Unsynced Pattern' );

			const refusals = page
				.locator( '.components-snackbar' )
				.filter( { hasText: host.reason } );

			await patternBuilder.action( 'Duplicate' );
			await expect( refusals ).toHaveCount( 1 );

			await patternBuilder.action( 'Delete' );
			await expect( refusals ).toHaveCount( 2 );

			await expect(
				patternBuilder.tile( 'Theme Unsynced Pattern' )
			).toHaveCount( 1 );
			expect( await theme( site ) ).toEqual( before );
			expect( await site.debugLog() ).toBe( '' );
		} );

		test( 'says why in Create theme pattern before a name is typed, and makes nothing', async ( {
			admin,
			editor,
			page,
			requestUtils,
			site,
		} ) => {
			const landing = await requestUtils.createPage( {
				title: 'Landing',
				status: 'publish',
				content:
					'<!-- wp:group {"layout":{"type":"constrained"}} -->\n<div class="wp-block-group"><!-- wp:paragraph -->\n<p>A section.</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:group -->',
			} );
			await site.blockThemeWrites( host.blocked );
			const before = await theme( site );

			await admin.editPost( landing.id );
			await editor.selectBlocks(
				editor.canvas.getByRole( 'document', { name: 'Block: Group' } )
			);
			await editor.clickBlockOptionsMenuItem( 'Create theme pattern' );

			const dialog = page.getByRole( 'dialog', {
				name: 'Create theme pattern',
			} );
			await expect( dialog ).toContainText( host.reason );
			await dialog
				.getByRole( 'textbox', { name: 'Name' } )
				.fill( 'Refused' );
			await expect(
				dialog.getByRole( 'button', { name: 'Add', exact: true } )
			).toBeDisabled();

			expect( await theme( site ) ).toEqual( before );
			expect( await editor.getEditedPostContent() ).toContain(
				'wp:group'
			);
		} );

		test( 'does not move a site pattern to the theme, and says why where it is offered', async ( {
			page,
			patternBuilder,
			requestUtils,
			site,
		} ) => {
			const pattern = await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/blocks',
				data: {
					title: 'A site pattern',
					status: 'publish',
					content:
						'<!-- wp:paragraph --><p>Mine</p><!-- /wp:paragraph -->',
				},
			} );
			await site.blockThemeWrites( host.blocked );
			const before = await theme( site );

			if ( site.isWordPress( '>= 7.2' ) ) {
				// The Patterns list offers nothing that would write the theme.
				await patternBuilder.visitSiteEditorPatterns();
				const menu =
					await patternBuilder.openSiteEditorPatternActions(
						'A site pattern'
					);
				await expect(
					menu.getByRole( 'menuitem', { name: 'Edit', exact: true } )
				).toBeVisible();
				await expect(
					menu.getByRole( 'menuitem', { name: 'Move to theme' } )
				).toHaveCount( 0 );
			} else {
				await patternBuilder.visit();
				await page
					.getByRole( 'tab', { name: 'User', exact: true } )
					.click();
				await patternBuilder.select( 'A site pattern' );
				await patternBuilder.action( 'Convert to Theme Pattern' );
				await expect(
					patternBuilder.snackbar( host.reason )
				).toBeVisible();
			}

			const kept = await requestUtils.rest( {
				path: `/wp/v2/blocks/${ pattern.id }`,
				params: { context: 'edit' },
			} );
			expect( kept.status ).toBe( 'publish' );
			expect( await theme( site ) ).toEqual( before );
			expect( await site.debugLog() ).toBe( '' );
		} );

		test( 'refuses a category added to the theme, and writes nothing', async ( {
			page,
			patternBuilder,
			site,
		} ) => {
			await site.blockThemeWrites( host.blocked );
			const before = await theme( site );

			await patternBuilder.editFromBrowser( 'Theme Unsynced Pattern' );
			if ( site.isWordPress( '>= 7.2' ) ) {
				await patternBuilder.settings
					.getByRole( 'tab' )
					.first()
					.click();
				await patternBuilder.settings
					.getByRole( 'button', { name: 'Edit Categories' } )
					.click();
			} else {
				await patternBuilder.openSettingsPanel( 'Theme Pattern' );
			}
			const categories = page.getByRole( 'combobox', {
				name: 'Categories',
			} );
			await categories.fill( 'Price lists' );
			await page
				.getByRole( 'option', {
					name: 'Add "Price lists" to the theme',
				} )
				.click();

			// The refusal, beneath the notice that was there before anything was done.
			await expect(
				page
					.getByRole( 'region', { name: 'Editor content' } )
					.getByText( host.reason )
			).toHaveCount( 2 );
			expect( await theme( site ) ).toEqual( before );
		} );

		test( 'refuses Reprocess All Theme Patterns with the reason, and writes nothing', async ( {
			page,
			patternBuilder,
			site,
		} ) => {
			await site.blockThemeWrites( host.blocked );
			const before = await theme( site );

			await patternBuilder.editFromBrowser( 'Theme Unsynced Pattern' );
			await page
				.getByRole( 'region', { name: 'Editor top bar' } )
				.getByRole( 'button', { name: 'Pattern Builder', exact: true } )
				.click();
			await page.getByRole( 'button', { name: 'Configuration' } ).click();
			await page
				.getByRole( 'button', { name: 'Reprocess All Theme Patterns' } )
				.click();

			// The refusal, beneath the notice that was there before anything was done.
			await expect(
				page
					.getByRole( 'region', { name: 'Editor content' } )
					.getByText( host.reason )
			).toHaveCount( 2 );
			expect( await theme( site ) ).toEqual( before );
			expect( await site.debugLog() ).toBe( '' );
		} );

		test( 'with Save goes to the theme on, refuses a template part’s save and keeps it nowhere', async ( {
			admin,
			editor,
			page,
			site,
		} ) => {
			await site.setSaveToTheme( true );
			await site.blockThemeWrites( host.blocked );
			const before = await theme( site );

			await openSiteEditor( { admin, page } );
			await editor.canvas
				.getByRole( 'document', { name: 'Block: Paragraph' } )
				.filter( { hasText: 'Header tagline' } )
				.fill( 'Not saved anywhere' );
			await saveInSiteEditor( page );

			await expect( said( page, host.reason ) ).toBeVisible();
			await expect( page.getByText( 'Saving failed.' ) ).toHaveCount( 0 );
			expect( await theme( site ) ).toEqual( before );
			expect( await site.posts( 'wp_template_part' ) ).toEqual( [] );
			expect( await site.debugLog() ).toBe( '' );
		} );

		test( 'with Save goes to the theme on, refuses a save of styles and keeps it nowhere', async ( {
			admin,
			page,
			requestUtils,
			site,
		} ) => {
			await site.setSaveToTheme( true );
			await site.blockThemeWrites( host.blocked );
			const before = await theme( site );

			const id = await openSiteEditor( { admin, page } );
			const stored = await storedStyles( requestUtils, id );
			await editStyles( page, id, {
				styles: { typography: { lineHeight: '1.9' } },
			} );
			await saveInSiteEditor( page );

			await expect( said( page, host.reason ) ).toBeVisible();
			await expect( page.getByText( 'Saving failed.' ) ).toHaveCount( 0 );
			expect( await theme( site ) ).toEqual( before );
			expect( await storedStyles( requestUtils, id ) ).toEqual( stored );
			expect( await site.debugLog() ).toBe( '' );
		} );

		test( 'with Save goes to the theme on, says once why a template part and styles saved together were refused', async ( {
			admin,
			editor,
			page,
			site,
		} ) => {
			await site.setSaveToTheme( true );
			await site.blockThemeWrites( host.blocked );
			const before = await theme( site );

			const id = await openSiteEditor( { admin, page } );
			await editStyles( page, id, {
				styles: { typography: { lineHeight: '1.9' } },
			} );
			await editor.canvas
				.getByRole( 'document', { name: 'Block: Paragraph' } )
				.filter( { hasText: 'Header tagline' } )
				.fill( 'Not saved anywhere' );
			await saveInSiteEditor( page );

			await expect( said( page, host.reason ) ).toBeVisible();
			await page.waitForFunction(
				() =>
					window.wp.data
						.select( 'core' )
						.__experimentalGetEntitiesBeingSaved().length === 0 &&
					! window.wp.data.select( 'core/editor' ).isSavingPost()
			);
			const refusals = await page.evaluate(
				( reason ) =>
					window.wp.data
						.select( 'core/notices' )
						.getNotices()
						.filter( ( { content } ) =>
							String( content ).includes( reason )
						)
						.map( ( { id: noticeId, content } ) => ( {
							id: noticeId,
							content: String( content ),
						} ) ),
				host.reason
			);
			// A refusal is said once per wording. Where the reason names no file the
			// part and the styles share one notice, the styles' own; where it names the
			// file, each file refused has its own notice.
			expect(
				refusals.map( ( { id: noticeId } ) => noticeId )
			).toContain( 'pattern-builder/styles-refused' );
			expect(
				new Set( refusals.map( ( { content } ) => content ) ).size
			).toBe( refusals.length );
			if ( host.blocked === 'read-only' ) {
				expect( refusals ).toHaveLength( 2 );
				expect(
					refusals.some( ( { content } ) =>
						content.includes( 'parts/header.html' )
					)
				).toBe( true );
			} else {
				expect( refusals ).toHaveLength( 1 );
			}
			await expect(
				page.getByText( /Saving failed|Updating failed/ )
			).toHaveCount( 0 );
			expect( await theme( site ) ).toEqual( before );
			expect( await site.debugLog() ).toBe( '' );
		} );

		test( 'with Save goes to the theme on, refuses a save of a font the styles use and copies nothing', async ( {
			admin,
			page,
			requestUtils,
			site,
		} ) => {
			const family = await installFont( requestUtils );
			await site.setSaveToTheme( true );
			await site.blockThemeWrites( host.blocked );
			const before = await theme( site );

			const id = await openSiteEditor( { admin, page } );
			const stored = await storedStyles( requestUtils, id );
			await editStyles( page, id, {
				settings: {
					typography: { fontFamilies: { custom: [ family ] } },
				},
				styles: {
					typography: {
						fontFamily: 'var(--wp--preset--font-family--pb-test)',
					},
				},
			} );
			await saveInSiteEditor( page );

			await expect( said( page, host.reason ) ).toBeVisible();
			await expect( page.getByText( 'Saving failed.' ) ).toHaveCount( 0 );
			expect( await theme( site ) ).toEqual( before );
			expect( await storedStyles( requestUtils, id ) ).toEqual( stored );
			expect( await site.debugLog() ).toBe( '' );
		} );

		test( 'with nobody having chosen, keeps a template part’s save on the site, as the browse screen says', async ( {
			admin,
			editor,
			page,
			patternBuilder,
			site,
		} ) => {
			await site.blockThemeWrites( host.blocked );
			const before = await theme( site );

			await patternBuilder.visit();
			await expect(
				page.locator( '.pattern-builder-browser__notice' )
			).toContainText(
				'Templates, template parts and styles saved in the Site Editor stay on the site'
			);

			await openSiteEditor( { admin, page } );
			await editor.canvas
				.getByRole( 'document', { name: 'Block: Paragraph' } )
				.filter( { hasText: 'Header tagline' } )
				.fill( 'Saved on the site' );
			await saveInSiteEditor( page );

			await expect
				.poll( () => site.posts( 'wp_template_part' ) )
				.toHaveLength( 1 );
			await expect( said( page, 'Saved to theme' ) ).toHaveCount( 0 );
			expect( await theme( site ) ).toEqual( before );
			expect( await site.debugLog() ).toBe( '' );
		} );
	} );
}
