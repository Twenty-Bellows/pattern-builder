const { test, expect, skipUnlessWordPress } = require( '../support' );

const HEADER = 'simple-theme//header';
const HEADER_FILE = 'parts/header.html';
const PAGE_FILE = 'templates/page.html';

/**
 * Opens a template or a template part in the Site Editor's canvas.
 *
 * @param {Object} fixtures       The test's fixtures.
 * @param {Object} fixtures.admin The admin helper.
 * @param {Object} fixtures.page  The page.
 * @param {string} postType       `wp_template` or `wp_template_part`.
 * @param {string} postId         The template's id.
 */
async function openInSiteEditor( { admin, page }, postType, postId ) {
	await admin.visitSiteEditor( { postId, postType, canvas: 'edit' } );
	await page
		.frameLocator( 'iframe[name="editor-canvas"]' )
		.locator( '.is-root-container' )
		.waitFor();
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
 * The snackbar that names a save.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string|RegExp}                   text What it says.
 * @return {import('@playwright/test').Locator} The snackbar.
 */
function snackbar( page, text ) {
	return page.getByTestId( 'snackbar' ).filter( { hasText: text } );
}

/**
 * A notice across the top of the editor, by what it says.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string|RegExp}                   text What it says.
 * @return {import('@playwright/test').Locator} Its text.
 */
function notice( page, text ) {
	return page
		.getByRole( 'region', { name: 'Editor content' } )
		.getByText( text );
}

/**
 * A button of the notice on a customized template.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string}                          name The button's label.
 * @return {import('@playwright/test').Locator} The button.
 */
function noticeButton( page, name ) {
	return page
		.getByRole( 'region', { name: 'Editor content' } )
		.getByRole( 'button', { name, exact: true } );
}

/**
 * Saves a customization of a template part the way WordPress does with the
 * plugin's switch off, and turns the switch back on.
 *
 * @param {Object} fixtures              The test's fixtures.
 * @param {Object} fixtures.requestUtils The REST client.
 * @param {Object} fixtures.site         The site.
 * @param {string} base                  `templates` or `template-parts`.
 * @param {string} id                    The template's id.
 * @param {string} content               Its markup.
 */
async function customize( { requestUtils, site }, base, id, content ) {
	await site.setSaveToTheme( false );
	await requestUtils.rest( {
		method: 'PUT',
		path: `/wp/v2/${ base }/${ id }`,
		data: { content },
	} );
	await site.setSaveToTheme( true );
}

test.describe( 'Saving a template part in the Site Editor', () => {
	test( 'writes the theme file, with its references and nothing of this site', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		const about = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/pages',
			data: { title: 'About', status: 'publish' },
		} );
		const before = await site.themeFile( HEADER_FILE );

		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );

		const tagline = editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.filter( { hasText: 'Header tagline' } );
		await tagline.fill( 'Edited in the Site Editor' );
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: {
				content: `<a href="${ about.link }">About us</a>`,
			},
		} );

		await saveInSiteEditor( page );

		await expect(
			snackbar( page, 'Saved to theme · parts/header.html' )
		).toBeVisible();

		const file = await site.themeFile( HEADER_FILE );
		expect( file ).toContain( '<p>Edited in the Site Editor</p>' );
		expect( file ).toContain( '<a href="/about/">About us</a>' );
		// Each reference the file held is still a reference.
		for ( const reference of before.match(
			/<!-- wp:pattern .*? \/-->/g
		) ) {
			expect( file ).toContain( reference );
		}
		expect( file ).toContain( '<!-- wp:navigation /-->' );
		// Nothing of this site: its address, a menu's ID, an attachment's.
		expect( file ).not.toContain( new URL( about.link ).host );
		expect( file ).not.toMatch( /"(ref|id)":/ );
		expect( file ).not.toContain( 'wp-image-' );
		expect( file ).not.toContain( 'patternName' );

		expect( await site.posts( 'wp_template_part' ) ).toEqual( [] );

		// The editor has what WordPress answers for a theme file, and nothing left to save.
		const record = await page.evaluate( ( id ) => {
			const { select } = window.wp.data;
			const saved = select( 'core' ).getEntityRecord(
				'postType',
				'wp_template_part',
				id
			);

			return {
				source: saved.source,
				wpId: saved.wp_id,
				dirty: select( 'core' ).hasEditsForEntityRecord(
					'postType',
					'wp_template_part',
					id
				),
			};
		}, HEADER );
		expect( record ).toEqual( { source: 'theme', wpId: 0, dirty: false } );
		await expect(
			notice( page, 'customizations that aren’t in the theme' )
		).toHaveCount( 0 );

		// The file is what the editor reads back.
		await page.reload();
		await expect(
			editor.canvas
				.getByRole( 'document', { name: 'Block: Paragraph' } )
				.filter( { hasText: 'Edited in the Site Editor' } )
		).toBeVisible();
		await expect(
			notice( page, 'customizations that aren’t in the theme' )
		).toHaveCount( 0 );
		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'writes a pattern that was changed here as blocks, and says the reference is gone', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );

		await editor.canvas
			.getByRole( 'document', { name: 'Block: Heading' } )
			.filter( { hasText: 'This is a Theme UNSYNCED Pattern' } )
			.fill( 'Changed in the header' );

		await saveInSiteEditor( page );

		await expect(
			snackbar( page, 'Saved to theme · parts/header.html' )
		).toBeVisible();
		await expect(
			notice(
				page,
				/The reference to simple-theme\/theme-unsynced-pattern is gone from the file/
			)
		).toBeVisible();

		const file = await site.themeFile( HEADER_FILE );
		expect( file ).toContain( 'Changed in the header' );
		expect( file ).not.toContain( 'simple-theme/theme-unsynced-pattern' );
		expect( file ).not.toContain( 'patternName' );
		// The pattern nobody touched is still a reference.
		expect( file ).toContain(
			'<!-- wp:pattern {"slug":"simple-theme/theme-image-test"} /-->'
		);
		expect( await site.posts( 'wp_template_part' ) ).toEqual( [] );
	} );

	test( 'fails, and says why, when the part holds a pattern stored on the site', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		const pattern = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/blocks',
			data: {
				title: 'Site Pattern',
				status: 'publish',
				content:
					'<!-- wp:paragraph --><p>On the site</p><!-- /wp:paragraph -->',
			},
		} );
		const before = await site.themeFile( HEADER_FILE );

		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await editor.insertBlock( {
			name: 'core/block',
			attributes: { ref: pattern.id },
		} );

		await saveInSiteEditor( page );

		const refusal = notice( page, 'Nothing was saved' );
		await expect( refusal ).toBeVisible();
		await expect( refusal ).toContainText( '“Site Pattern”' );
		await expect( refusal ).toContainText(
			'Move that pattern to the theme'
		);
		await expect( notice( page, 'Saving failed.' ) ).toHaveCount( 0 );
		await expect( snackbar( page, 'Saved to theme' ) ).toHaveCount( 0 );

		expect( await site.themeFile( HEADER_FILE ) ).toBe( before );
		expect( await site.posts( 'wp_template_part' ) ).toEqual( [] );
	} );

	test( 'is WordPress’s own save with the switch off', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		await site.setSaveToTheme( false );
		const before = await site.themeFile( HEADER_FILE );

		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.filter( { hasText: 'Header tagline' } )
			.fill( 'Saved on the site' );

		await saveInSiteEditor( page );

		await expect( page.getByTestId( 'snackbar' ).first() ).toBeVisible();
		await expect( snackbar( page, 'Saved to theme' ) ).toHaveCount( 0 );
		await expect
			.poll( () => site.posts( 'wp_template_part' ) )
			.toHaveLength( 1 );
		expect( await site.themeFile( HEADER_FILE ) ).toBe( before );
		// Nothing new on the screen either: the notice belongs to the switch.
		await page.reload();
		await expect(
			editor.canvas
				.getByRole( 'document', { name: 'Block: Paragraph' } )
				.filter( { hasText: 'Saved on the site' } )
		).toBeVisible();
		await expect(
			notice( page, 'customizations that aren’t in the theme' )
		).toHaveCount( 0 );
	} );
} );

test.describe( 'A template part with customizations that aren’t in the theme', () => {
	const CUSTOMIZED =
		'<!-- wp:paragraph -->\n<p>A client changed this</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:pattern {"slug":"simple-theme/theme-unsynced-pattern"} /-->';

	test( 'is saved to the theme from its notice', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		await customize(
			{ requestUtils, site },
			'template-parts',
			HEADER,
			CUSTOMIZED
		);
		expect( await site.posts( 'wp_template_part' ) ).toHaveLength( 1 );

		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );

		const customized = notice(
			page,
			'This template part has customizations that aren’t in the theme.'
		);
		await expect( customized ).toBeVisible();
		await expect( noticeButton( page, 'Reset' ) ).toBeVisible();
		await noticeButton( page, 'Save to theme' ).click();

		await expect(
			snackbar( page, 'Saved to theme · parts/header.html' )
		).toBeVisible();
		await expect( customized ).toHaveCount( 0 );

		expect( await site.themeFile( HEADER_FILE ) ).toBe( CUSTOMIZED + '\n' );
		expect( await site.posts( 'wp_template_part' ) ).toEqual( [] );
		// And it stays gone once the editor has read its lists again.
		await expect( customized ).toHaveCount( 0 );
	} );

	test( 'is reset from its notice, and the file stays as it was', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		const before = await site.themeFile( HEADER_FILE );
		await customize(
			{ requestUtils, site },
			'template-parts',
			HEADER,
			CUSTOMIZED
		);

		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );

		const customized = notice(
			page,
			'This template part has customizations that aren’t in the theme.'
		);
		await noticeButton( page, 'Reset' ).click();

		await expect( snackbar( page, '“Header” reset.' ) ).toBeVisible();
		await expect( customized ).toHaveCount( 0 );
		await expect(
			editor.canvas
				.getByRole( 'document', { name: 'Block: Paragraph' } )
				.filter( { hasText: 'Header tagline' } )
		).toBeVisible();

		expect( await site.themeFile( HEADER_FILE ) ).toBe( before );
		expect( await site.posts( 'wp_template_part' ) ).toEqual( [] );
		await expect( customized ).toHaveCount( 0 );
	} );
} );

test.describe( 'A customized template in the Templates list', () => {
	skipUnlessWordPress( '>= 7.2' );

	test( 'is saved to the theme from its row', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		const content =
			'<!-- wp:paragraph -->\n<p>Customized on the site</p>\n<!-- /wp:paragraph -->';
		await customize(
			{ requestUtils, site },
			'templates',
			'simple-theme//page',
			content
		);

		await admin.visitSiteEditor( { postType: 'wp_template' } );

		const menu = page.getByRole( 'menu', { name: 'Actions' } );
		const row = ( title ) =>
			page
				.getByRole( 'gridcell' )
				.filter( { has: page.getByText( title, { exact: true } ) } );

		// A template with nothing saved on the site has no such action.
		await row( 'Index' )
			.getByRole( 'button', { name: 'Actions', exact: true } )
			.click();
		await expect( menu ).toBeVisible();
		await expect(
			menu.getByRole( 'menuitem', { name: 'Save to theme' } )
		).toHaveCount( 0 );
		await page.keyboard.press( 'Escape' );

		await row( 'Pages' )
			.getByRole( 'button', { name: 'Actions', exact: true } )
			.click();
		await menu
			.getByRole( 'menuitem', { name: 'Save to theme', exact: true } )
			.click();

		await expect(
			snackbar( page, 'Saved to theme · templates/page.html' )
		).toBeVisible();
		expect( await site.themeFile( PAGE_FILE ) ).toBe( content + '\n' );
		expect( await site.posts( 'wp_template' ) ).toEqual( [] );
	} );
} );

test.describe( 'Saving several things at once in the Site Editor', () => {
	test( 'writes the template and the part to the theme and saves the rest as before', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		const settings = await requestUtils.rest( { path: '/wp/v2/settings' } );

		await openInSiteEditor(
			{ admin, page },
			'wp_template',
			'simple-theme//page'
		);

		// The template, edited in the canvas; and a part and a site setting, edited beside it.
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: { content: 'Added to the page template' },
		} );
		await page.evaluate( ( header ) => {
			const { editEntityRecord } = window.wp.data.dispatch( 'core' );

			editEntityRecord( 'postType', 'wp_template_part', header, {
				content:
					'<!-- wp:paragraph -->\n<p>Tagline edited from the template</p>\n<!-- /wp:paragraph -->',
			} );
			editEntityRecord( 'root', 'site', undefined, {
				title: 'Renamed in a browser test',
			} );
		}, HEADER );

		try {
			await saveInSiteEditor( page );

			// Every file is named, and WordPress's own words stay for what did not go
			// to the theme. How many snackbars that takes is WordPress's to decide.
			for ( const said of [ HEADER_FILE, PAGE_FILE, 'Site updated.' ] ) {
				await expect( snackbar( page, said ) ).toBeVisible();
			}
			await expect( snackbar( page, 'Saved to theme' ) ).not.toHaveCount(
				0
			);

			expect( await site.themeFile( HEADER_FILE ) ).toContain(
				'Tagline edited from the template'
			);
			const template = await site.themeFile( PAGE_FILE );
			expect( template ).toContain( 'Added to the page template' );
			expect( template ).toContain(
				'<!-- wp:template-part {"slug":"header","tagName":"header"} /-->'
			);
			for ( const slug of [
				'theme-unsynced-pattern',
				'theme-synced-pattern',
				'theme-nested-test',
			] ) {
				expect( template ).toContain(
					`<!-- wp:pattern {"slug":"simple-theme/${ slug }"} /-->`
				);
			}
			expect( await site.posts( 'wp_template' ) ).toEqual( [] );
			expect( await site.posts( 'wp_template_part' ) ).toEqual( [] );
			await expect
				.poll(
					async () =>
						(
							await requestUtils.rest( {
								path: '/wp/v2/settings',
							} )
						).title
				)
				.toBe( 'Renamed in a browser test' );
		} finally {
			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: { title: settings.title },
			} );
		}
	} );
} );

test.describe( 'A template made in the Site Editor', () => {
	// The steps to "Add template" differ between the two versions; what both end in is
	// this request, sent here the way the editor's data layer sends it.
	test( 'becomes a file in the theme, and the editor is told it is one', async ( {
		admin,
		page,
		site,
	} ) => {
		await openInSiteEditor(
			{ admin, page },
			'wp_template',
			'simple-theme//index'
		);

		const created = await page.evaluate( () =>
			window.wp.data
				.dispatch( 'core' )
				.saveEntityRecord( 'postType', 'wp_template', {
					slug: 'single-post',
					title: 'Single item: Post',
					status: 'publish',
					content:
						'<!-- wp:post-title /-->\n\n<!-- wp:post-content /-->',
				} )
		);

		await expect(
			snackbar( page, 'Saved to theme · templates/single-post.html' )
		).toBeVisible();
		expect( created.id ).toBe( 'simple-theme//single-post' );
		expect( created.source ).toBe( 'theme' );
		expect( created.wp_id ).toBe( 0 );
		expect( await site.themeFile( 'templates/single-post.html' ) ).toBe(
			'<!-- wp:post-title /-->\n\n<!-- wp:post-content /-->\n'
		);
		expect( await site.posts( 'wp_template' ) ).toEqual( [] );
	} );
} );

test.describe( 'The switch', () => {
	test( 'is a toggle in the editor’s Pattern Builder sidebar', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		const before = await site.themeFile( HEADER_FILE );

		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await page
			.getByRole( 'region', { name: 'Editor top bar' } )
			.getByRole( 'button', { name: 'Pattern Builder', exact: true } )
			.click();
		await page.getByRole( 'button', { name: 'Configuration' } ).click();

		const toggle = page.getByRole( 'checkbox', {
			name: 'Save templates to the theme',
		} );
		await expect( toggle ).toBeChecked();
		// What it costs is said once, here.
		await expect(
			page.getByText( 'WordPress keeps no revisions of a template' )
		).toBeVisible();

		const answered = page.waitForResponse(
			( response ) =>
				response
					.url()
					.includes( '/pattern-builder/v1/save-to-theme' ) &&
				response.ok()
		);
		await toggle.click();
		await answered;
		await expect( toggle ).not.toBeChecked();

		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.filter( { hasText: 'Header tagline' } )
			.fill( 'Saved with the switch off' );
		await saveInSiteEditor( page );

		await expect
			.poll( () => site.posts( 'wp_template_part' ) )
			.toHaveLength( 1 );
		expect( await site.themeFile( HEADER_FILE ) ).toBe( before );
	} );
} );
