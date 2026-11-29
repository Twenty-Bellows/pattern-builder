const fs = require( 'fs' );
const { join } = require( 'path' );
const { test, expect, skipUnlessWordPress } = require( '../support' );

/**
 * Patterns shaped like the ones a theme ships, each holding something the editor
 * rewrites as soon as it shows it.
 */
const SURVIVORS = join( __dirname, '../fixtures/save-to-theme-patterns' );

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
	// An edit made before the editor holds the record is an edit of nothing.
	await page.waitForFunction(
		( [ type, id ] ) =>
			window.wp.data
				.select( 'core' )
				.hasFinishedResolution( 'getEntityRecord', [
					'postType',
					type,
					id,
				] ) &&
			window.wp.data.select( 'core/block-editor' ).getBlockCount() > 0,
		[ postType, postId ]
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
				/The file no longer references simple-theme\/theme-unsynced-pattern/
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

		// It removes what is stored on the site, so it asks first, in WordPress's words.
		const question = page.getByRole( 'dialog' ).filter( {
			hasText: 'Reset to default and clear all customizations?',
		} );
		await expect( question ).toBeVisible();
		expect( await site.posts( 'wp_template_part' ) ).toHaveLength( 1 );
		await question
			.getByRole( 'button', { name: 'Reset', exact: true } )
			.click();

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

		// Each Navigation block takes the site's menu for itself once it is shown, which
		// the editor records as an edit of the part around it: one made after the
		// edit below would take its place.
		await page.waitForFunction( () => {
			const { getBlocksByName, getBlockAttributes } =
				window.wp.data.select( 'core/block-editor' );
			const menus = getBlocksByName( 'core/navigation' );

			return (
				menus.length === 2 &&
				menus.every( ( id ) => getBlockAttributes( id ).ref )
			);
		} );

		// The template, edited in the canvas; and a part and a site setting, edited beside it.
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: { content: 'Added to the page template' },
		} );
		await page.evaluate( async ( header ) => {
			const { editEntityRecord } = window.wp.data.dispatch( 'core' );

			// An edit of a record the editor does not hold yet is lost when it arrives.
			await window.wp.data
				.resolveSelect( 'core' )
				.getEntityRecord( 'postType', 'wp_template_part', header );
			await window.wp.data
				.resolveSelect( 'core' )
				.getEntityRecord( 'root', 'site' );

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

test.describe( 'A template part that is one pattern with a Navigation block in it', () => {
	test( 'keeps its reference, though the editor gives the block the site’s menu', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/navigation',
			data: {
				title: 'Main',
				status: 'publish',
				content: '<!-- wp:page-list /-->',
			},
		} );
		// Only this test needs them, so they are not the fixture theme's.
		await site.writeThemeFile(
			'patterns/theme_header_navigation.php',
			'<?php\n/**\n * Title: Theme Header With Navigation\n * Slug: simple-theme/theme-header-navigation\n */\n?>\n<!-- wp:group {"layout":{"type":"flex","justifyContent":"space-between"}} -->\n<div class="wp-block-group"><!-- wp:site-title /-->\n\n<!-- wp:navigation /--></div>\n<!-- /wp:group -->\n'
		);
		await site.writeThemeFile(
			'parts/header-pattern.html',
			'<!-- wp:pattern {"slug":"simple-theme/theme-header-navigation"} /-->\n'
		);

		await openInSiteEditor(
			{ admin, page },
			'wp_template_part',
			'simple-theme//header-pattern'
		);
		// The Navigation block has found the site's menu.
		await page.waitForFunction( () => {
			const all = ( blocks ) =>
				blocks.flatMap( ( block ) => [
					block,
					...all( block.innerBlocks ),
				] );

			return all(
				window.wp.data.select( 'core/block-editor' ).getBlocks()
			).some(
				( block ) =>
					block.name === 'core/navigation' && block.attributes.ref
			);
		} );
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: { content: 'Below the header' },
		} );

		await saveInSiteEditor( page );

		await expect(
			snackbar( page, 'Saved to theme · parts/header-pattern.html' )
		).toBeVisible();
		expect( await site.themeFile( 'parts/header-pattern.html' ) ).toBe(
			'<!-- wp:pattern {"slug":"simple-theme/theme-header-navigation"} /-->\n\n<!-- wp:paragraph -->\n<p>Below the header</p>\n<!-- /wp:paragraph -->\n'
		);
		// Nobody changed the pattern, and nothing says anyone did.
		await expect( notice( page, /no longer references/ ) ).toHaveCount( 0 );
	} );
} );

test.describe( 'A menu chosen for a Navigation block', () => {
	test( 'is written into the block, and the site shows the same two menus', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		const menu = ( title, label ) =>
			requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/navigation',
				data: {
					title,
					status: 'publish',
					content: `<!-- wp:navigation-link {"label":"${ label }","url":"/${ label.toLowerCase() }/","kind":"custom"} /-->`,
				},
			} );
		const headerMenu = await menu( 'Header menu', 'Products' );
		const footerMenu = await menu( 'Footer menu', 'Imprint' );
		const about = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/pages',
			data: { title: 'About', status: 'publish' },
		} );

		// The header is given the older menu, which is not the one a Navigation block
		// shows by itself. The footer's block names none, and shows the newer.
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		// Once the block has taken the site's menu for itself, which it does unasked.
		await page.waitForFunction( () => {
			const all = ( blocks ) =>
				blocks.flatMap( ( block ) => [
					block,
					...all( block.innerBlocks ),
				] );

			return all(
				window.wp.data.select( 'core/block-editor' ).getBlocks()
			).some(
				( block ) =>
					block.name === 'core/navigation' && block.attributes.ref
			);
		} );
		await page.evaluate( ( chosen ) => {
			const { select, dispatch } = window.wp.data;
			const all = ( blocks ) =>
				blocks.flatMap( ( block ) => [
					block,
					...all( block.innerBlocks ),
				] );
			const navigation = all(
				select( 'core/block-editor' ).getBlocks()
			).find( ( block ) => block.name === 'core/navigation' );

			// The block's own choice was made as a change not worth saving; this one is.
			dispatch(
				'core/block-editor'
			).__unstableMarkLastChangeAsPersistent();
			dispatch( 'core/block-editor' ).updateBlockAttributes(
				navigation.clientId,
				{ ref: chosen }
			);
		}, headerMenu.id );
		await page.waitForFunction(
			( id ) =>
				window.wp.data
					.select( 'core' )
					.hasEditsForEntityRecord(
						'postType',
						'wp_template_part',
						id
					),
			HEADER
		);
		await saveInSiteEditor( page );
		await expect(
			snackbar( page, 'Saved to theme · parts/header.html' )
		).toBeVisible();

		await openInSiteEditor(
			{ admin, page },
			'wp_template_part',
			'simple-theme//footer'
		);
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.filter( { hasText: 'Footer text' } )
			.fill( 'Footer, saved' );
		await saveInSiteEditor( page );
		await expect(
			snackbar( page, 'Saved to theme · parts/footer.html' )
		).toBeVisible();

		const header = await site.themeFile( HEADER_FILE );
		const footer = await site.themeFile( 'parts/footer.html' );
		// The chosen menu is in its block; the block that named none still names none.
		expect( header ).toContain(
			'<!-- wp:navigation -->\n<!-- wp:navigation-link {"label":"Products","url":"/products/","kind":"custom"} /-->\n<!-- /wp:navigation -->'
		);
		expect( footer ).toContain( '<!-- wp:navigation /-->' );
		expect( header + footer ).not.toMatch( /"ref":/ );
		expect( footerMenu.id ).toBeGreaterThan( headerMenu.id );

		// The front end shows each menu where it was chosen.
		await page.goto( about.link );
		await expect(
			page.locator( 'header' ).getByRole( 'link', { name: 'Products' } )
		).toBeVisible();
		await expect(
			page.locator( 'footer' ).getByRole( 'link', { name: 'Imprint' } )
		).toBeVisible();
		await expect(
			page.locator( 'header' ).getByRole( 'link', { name: 'Imprint' } )
		).toHaveCount( 0 );

		// Opened and saved again, the file is the same and no menu was made for it.
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await page
			.frameLocator( 'iframe[name="editor-canvas"]' )
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.filter( { hasText: 'Header tagline' } )
			.fill( 'Saved a second time' );
		await saveInSiteEditor( page );
		await expect(
			snackbar( page, 'Saved to theme · parts/header.html' )
		).toBeVisible();

		expect( await site.themeFile( HEADER_FILE ) ).toBe(
			header.replace( 'Header tagline', 'Saved a second time' )
		);
		expect( await site.posts( 'wp_navigation' ) ).toHaveLength( 2 );
	} );
} );

test.describe( 'An image from the media library in a template part', () => {
	test( 'is moved into the theme as one pattern, however often the part is saved', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		const media = await requestUtils.uploadMedia(
			require( 'path' ).resolve(
				__dirname,
				'../fixtures/simple-theme/assets/images/twenty_bellows_logo.png'
			)
		);

		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await editor.insertBlock( {
			name: 'core/image',
			attributes: {
				id: media.id,
				url: media.source_url,
				alt: 'Logo',
				sizeSlug: 'full',
				linkDestination: 'none',
			},
		} );
		await saveInSiteEditor( page );

		await expect(
			snackbar( page, 'Saved to theme · parts/header.html' )
		).toBeVisible();
		await expect(
			notice( page, /moved into the theme as the pattern “Header image”/ )
		).toBeVisible();

		const reference =
			'<!-- wp:pattern {"slug":"simple-theme/template-media-header-image"} /-->';
		expect( await site.themeFile( HEADER_FILE ) ).toContain( reference );
		const pattern = await site.themeFile(
			'patterns/template-media-header-image.php'
		);
		expect( pattern ).toContain( 'Inserter: no' );
		expect( pattern ).toContain( 'get_theme_file_uri(' );
		expect( pattern ).not.toContain( 'uploads/' );
		expect( pattern ).not.toContain( 'wp-image-' );
		expect( await site.themeFile( HEADER_FILE ) ).not.toContain(
			'uploads/'
		);

		// The editor is now sent the pattern as a copy; another save puts the same
		// reference back, and makes no second pattern.
		await page.reload();
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.filter( { hasText: 'Header tagline' } )
			.fill( 'Saved again' );
		await saveInSiteEditor( page );
		await expect(
			snackbar( page, 'Saved to theme · parts/header.html' )
		).toBeVisible();

		const file = await site.themeFile( HEADER_FILE );
		expect( file ).toContain( 'Saved again' );
		expect( file ).toContain( reference );
		expect(
			( await site.themeFiles() ).filter( ( path ) =>
				path.startsWith( 'patterns/template-media-' )
			)
		).toEqual( [ 'patterns/template-media-header-image.php' ] );
		expect( await site.posts( 'wp_template_part' ) ).toEqual( [] );
		expect( await site.debugLog() ).toBe( '' );
	} );
} );

test.describe( 'A pattern nobody touched', () => {
	test( 'keeps its reference through a save, whatever the editor rewrote in it', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		test.slow();
		const names = fs
			.readdirSync( SURVIVORS )
			.filter( ( file ) => file.endsWith( '.php' ) )
			.map( ( file ) => file.replace( '.php', '' ) )
			.sort();
		const reference = ( name ) =>
			`<!-- wp:pattern {"slug":"simple-theme/survive-${ name }"} /-->`;

		for ( const name of names ) {
			await site.writeThemeFile(
				`patterns/survive-${ name }.php`,
				fs.readFileSync( join( SURVIVORS, `${ name }.php` ), 'utf8' )
			);
			await site.writeThemeFile(
				`parts/survive-${ name }.html`,
				reference( name ) + '\n'
			);
		}

		// What the editor sent for each, kept when a capture is asked for: the tests
		// of the server compare against exactly this.
		const sent = {};
		page.on( 'request', ( request ) => {
			const part =
				/template-parts\/simple-theme\/\/survive-([a-z-]+)/.exec(
					decodeURIComponent( request.url() )
				);
			if ( part && request.method() !== 'GET' ) {
				sent[ part[ 1 ] ] = request.postDataJSON();
			}
		} );

		const written = {};
		for ( const name of names ) {
			await openInSiteEditor(
				{ admin, page },
				'wp_template_part',
				`simple-theme//survive-${ name }`
			);
			// Until the pattern is in the editor as blocks and they have stopped changing.
			let last = '';
			await expect( async () => {
				const now = await page.evaluate( () =>
					window.wp.blocks.serialize(
						window.wp.data.select( 'core/block-editor' ).getBlocks()
					)
				);
				const settled = now === last && ! now.includes( 'wp:pattern' );
				last = now;
				expect( settled ).toBe( true );
			} ).toPass( { intervals: [ 400 ] } );

			await page.evaluate( () => {
				const { dispatch, select } = window.wp.data;
				dispatch( 'core/block-editor' ).insertBlock(
					window.wp.blocks.createBlock( 'core/paragraph', {
						content: 'Below',
					} ),
					select( 'core/block-editor' ).getBlockCount(),
					'',
					false
				);
			} );
			await saveInSiteEditor( page );
			await expect(
				snackbar(
					page,
					`Saved to theme · parts/survive-${ name }.html`
				)
			).toBeVisible();

			written[ name ] = await site.themeFile(
				`parts/survive-${ name }.html`
			);
		}

		if ( process.env.PATTERN_BUILDER_CAPTURE ) {
			const registered = await requestUtils.rest( {
				path: '/wp/v2/block-patterns/patterns',
			} );
			fs.writeFileSync(
				process.env.PATTERN_BUILDER_CAPTURE,
				JSON.stringify(
					{
						wordpress: site.wpVersion,
						siteUrl: process.env.WP_BASE_URL,
						patterns: names.map( ( name ) => {
							const slug = `simple-theme/survive-${ name }`;
							const pattern = registered.find(
								( candidate ) => candidate.name === slug
							);

							return {
								slug,
								title: pattern.title,
								content: pattern.content,
								saved: sent[ name ].content,
								witness:
									sent[ name ].pattern_builder_witnesses[
										slug
									],
							};
						} ),
					},
					null,
					'\t'
				) + '\n'
			);
		}

		for ( const name of names ) {
			expect
				.soft( written[ name ], name )
				.toBe(
					reference( name ) +
						'\n\n<!-- wp:paragraph -->\n<p>Below</p>\n<!-- /wp:paragraph -->\n'
				);
		}
		// Nothing was made of any of them: the patterns are the files they were.
		expect(
			( await site.themeFiles() ).filter( ( file ) =>
				file.startsWith( 'patterns/' )
			)
		).toHaveLength( names.length + 7 );
	} );
} );

/**
 * Adds a link to the menu of the first Navigation block on screen, as the block's own
 * controls do, and waits for the menu to hold it.
 *
 * @param {import('@playwright/test').Page} page  The page.
 * @param {string}                          label The link's label.
 */
async function addMenuLink( page, label ) {
	await page.evaluate( async () => {
		const { select, dispatch } = window.wp.data;
		const [ navigation ] =
			select( 'core/block-editor' ).getBlocksByName( 'core/navigation' );

		await dispatch( 'core/block-editor' ).selectBlock( navigation );
	} );
	// The block shows links: a menu of the site's, whose blocks are a list of the
	// block's own, or the links the file gave it, which are the template's.
	await page.waitForFunction( () => {
		const { select } = window.wp.data;
		const { getBlocksByName, getBlockAttributes, getBlocks } =
			select( 'core/block-editor' );
		const [ navigation ] = getBlocksByName( 'core/navigation' );
		const ref = getBlockAttributes( navigation ).ref;

		return (
			getBlocks( navigation ).length > 0 &&
			( ! ref ||
				select( 'core' ).getEntityRecord(
					'postType',
					'wp_navigation',
					ref
				) )
		);
	} );
	await page.evaluate( ( text ) => {
		const { select, dispatch } = window.wp.data;
		const { getBlocksByName, getBlocks } = select( 'core/block-editor' );
		const [ navigation ] = getBlocksByName( 'core/navigation' );

		dispatch( 'core/block-editor' ).insertBlock(
			window.wp.blocks.createBlock( 'core/navigation-link', {
				label: text,
				url: '/' + text.toLowerCase() + '/',
				kind: 'custom',
			} ),
			getBlocks( navigation ).length,
			navigation,
			false
		);
	}, label );
	// The link is in a menu of the site's, which the editor makes of the file's links
	// when there was none, and there is something to save.
	await page.waitForFunction( ( text ) => {
		const { select } = window.wp.data;
		const { getBlocksByName, getBlockAttributes, getBlocks } =
			select( 'core/block-editor' );
		const [ navigation ] = getBlocksByName( 'core/navigation' );
		const ref = getBlockAttributes( navigation ).ref;

		return (
			ref &&
			getBlocks( navigation ).some(
				( block ) => block.attributes.label === text
			) &&
			select( 'core' ).getEditedEntityRecord(
				'postType',
				'wp_navigation',
				ref
			)?.id === ref &&
			select( 'core' ).__experimentalGetDirtyEntityRecords().length > 0
		);
	}, label );
}

test.describe( 'A menu built from a Navigation block', () => {
	test( 'is written into a block that named none, though the editor saved only the menu', async ( {
		admin,
		page,
		site,
	} ) => {
		await site.writeThemeFile( HEADER_FILE, '<!-- wp:navigation /-->\n' );

		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await addMenuLink( page, 'Shop' );
		await saveInSiteEditor( page );

		await expect(
			snackbar( page, 'Saved to theme · parts/header.html' )
		).toBeVisible();
		const header = await site.themeFile( HEADER_FILE );
		expect( header ).toContain(
			'<!-- wp:navigation-link {"label":"Shop","url":"/shop/","kind":"custom"} /-->'
		);
		expect( header ).toMatch( /^<!-- wp:navigation -->\n/ );
		expect( header ).not.toMatch( /"ref":/ );
		await expect(
			notice( page, /was written into its Navigation block/ )
		).toBeVisible();
	} );

	test( 'is written into the part that shows it, from the template around the part', async ( {
		admin,
		page,
		site,
	} ) => {
		const pageBefore = await site.themeFile( PAGE_FILE );

		await openInSiteEditor(
			{ admin, page },
			'wp_template',
			'simple-theme//page'
		);
		// The header's Navigation block and the footer's, each inside its part.
		await page.waitForFunction(
			() =>
				window.wp.data
					.select( 'core/block-editor' )
					.getBlocksByName( 'core/navigation' ).length === 2
		);
		await addMenuLink( page, 'Shop' );
		await saveInSiteEditor( page );

		// Both parts show the one menu the site has, so both now carry it; the
		// template around them was not changed and is not written.
		await expect(
			snackbar( page, /Saved to theme · parts\// )
		).toBeVisible();
		const link =
			'<!-- wp:navigation-link {"label":"Shop","url":"/shop/","kind":"custom"} /-->';
		await expect
			.poll( async () =>
				[
					await site.themeFile( HEADER_FILE ),
					await site.themeFile( 'parts/footer.html' ),
				].every( ( file ) => file.includes( link ) )
			)
			.toBe( true );
		expect( await site.themeFile( PAGE_FILE ) ).toBe( pageBefore );
		expect( await site.posts( 'wp_template_part' ) ).toEqual( [] );
	} );

	test( 'is written again each time links are added to a menu the file carries', async ( {
		admin,
		page,
		site,
	} ) => {
		test.slow();
		const home =
			'<!-- wp:navigation-link {"label":"Home","url":"/","kind":"custom"} /-->';
		await site.writeThemeFile(
			HEADER_FILE,
			`<!-- wp:navigation -->\n${ home }\n<!-- /wp:navigation -->\n`
		);

		for ( const label of [ 'First', 'Second' ] ) {
			await openInSiteEditor(
				{ admin, page },
				'wp_template_part',
				HEADER
			);
			await addMenuLink( page, label );
			await saveInSiteEditor( page );
			await expect(
				snackbar( page, 'Saved to theme · parts/header.html' )
			).toBeVisible();
		}

		const link = ( label ) =>
			`<!-- wp:navigation-link {"label":"${ label }","url":"/${ label.toLowerCase() }/","kind":"custom"} /-->`;
		expect( await site.themeFile( HEADER_FILE ) ).toBe(
			`<!-- wp:navigation -->\n${ home }\n\n${ link(
				'First'
			) }\n\n${ link( 'Second' ) }\n<!-- /wp:navigation -->\n`
		);
	} );
} );
