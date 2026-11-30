const fs = require( 'fs' );
const { join } = require( 'path' );
const { test, expect, skipUnlessWordPress } = require( '../support' );

/**
 * Patterns shaped like the ones a theme ships, each holding something the editor
 * rewrites as soon as it shows it.
 */
const SURVIVORS = join( __dirname, '../fixtures/save-to-theme-patterns' );
const FONTS = join( __dirname, '../fixtures/fonts' );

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
 * Presses WordPress's own Save and, in the panel that lists what changed, leaves out
 * everything but what is named, as a person does by unticking it.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {RegExp}                          keep The label of what is to be saved.
 */
async function saveOnly( page, keep ) {
	await page
		.getByRole( 'region', { name: 'Editor top bar' } )
		.getByRole( 'button', { name: 'Save', exact: true } )
		.click();

	const panel = page.getByRole( 'region', {
		name: /(Editor publish|Save panel)/,
	} );
	const save = panel.getByRole( 'button', { name: 'Save', exact: true } );
	await expect( save ).toBeVisible();

	const boxes = panel.getByRole( 'checkbox' );
	for ( let i = 0; i < ( await boxes.count() ); i++ ) {
		const box = boxes.nth( i );
		const label = await box.evaluate(
			( input ) => input.labels?.[ 0 ]?.textContent ?? ''
		);
		if ( ! keep.test( label ) ) {
			await box.uncheck();
		}
	}
	await save.click();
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

/**
 * Keeps the words of every notice that says a save went through, from now on: a
 * snackbar raised under the id of another is gone from the screen at once.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<Function>} Returns a promise of the words kept so far.
 */
async function keepSuccesses( page ) {
	await page.evaluate( () => {
		const seen = new WeakSet();
		window.pbSuccesses = [];
		const keep = () => {
			for ( const raised of window.wp.data
				.select( 'core/notices' )
				.getNotices() ) {
				if ( ! seen.has( raised ) && raised.status === 'success' ) {
					seen.add( raised );
					window.pbSuccesses.push( String( raised.content ) );
				}
			}
		};
		keep();
		window.wp.data.subscribe( keep );
	} );

	return () => page.evaluate( () => window.pbSuccesses );
}

/**
 * Adds a paragraph to each of some templates the editor holds, as edits still to save.
 *
 * @param {import('@playwright/test').Page} page  The page.
 * @param {Array[]}                         edits Each `[ postType, id, words ]`.
 */
async function addParagraphs( page, edits ) {
	await page.evaluate( async ( list ) => {
		const { dispatch, resolveSelect } = window.wp.data;
		for ( const [ type, id, words ] of list ) {
			const record = await resolveSelect( 'core' ).getEditedEntityRecord(
				'postType',
				type,
				id
			);
			const content =
				typeof record.content === 'string'
					? record.content
					: record.content.raw;
			dispatch( 'core' ).editEntityRecord( 'postType', type, id, {
				content: `${ content }\n\n<!-- wp:paragraph -->\n<p>${ words }</p>\n<!-- /wp:paragraph -->`,
			} );
		}
	}, edits );
}

/**
 * Holds back the answer to every save whose URL holds some text.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string}                          text What the URL holds, decoded.
 * @param {number}                          ms   How long, in milliseconds.
 * @return {Promise<void>}
 */
function holdSaves( page, text, ms ) {
	return page.route(
		( url ) => decodeURIComponent( url.toString() ).includes( text ),
		async ( route ) => {
			if ( [ 'POST', 'PUT' ].includes( route.request().method() ) ) {
				await new Promise( ( resolve ) => setTimeout( resolve, ms ) );
			}
			return route.fallback();
		}
	);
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

/**
 * Adds a note to the save to the theme that each answer to a save whose URL holds
 * some text reports.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string}                          text What the URL holds, decoded.
 * @param {string}                          note The note.
 * @param {number}                          [ms] How long to hold the answer back.
 * @return {Promise<void>}
 */
function addNoteToSaves( page, text, note, ms = 0 ) {
	return page.route(
		( url ) => decodeURIComponent( url.toString() ).includes( text ),
		async ( route ) => {
			if ( ! [ 'POST', 'PUT' ].includes( route.request().method() ) ) {
				return route.fallback();
			}
			if ( ms ) {
				await new Promise( ( resolve ) => setTimeout( resolve, ms ) );
			}
			const response = await route.fetch();
			const json = await response.json();
			if ( json?.pattern_builder_theme_save ) {
				json.pattern_builder_theme_save.notes = [
					...( json.pattern_builder_theme_save.notes ?? [] ),
					note,
				];
			}
			return route.fulfill( { response, json } );
		}
	);
}

/**
 * What the notice of a Save's notes says, if it is up.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<?string>} Its words, or null.
 */
function notesShown( page ) {
	return page.evaluate(
		() =>
			window.wp.data
				.select( 'core/notices' )
				.getNotices()
				.find(
					( { id } ) => id === 'pattern-builder/saved-to-theme-notes'
				)?.content ?? null
	);
}

/**
 * Gives the site's styles a customization saved the way WordPress does with the
 * plugin's switch off, and opens the header with the styles' notice up.
 *
 * @param {Object} fixtures              The test's fixtures.
 * @param {Object} fixtures.admin        The admin screens.
 * @param {Object} fixtures.page         The page.
 * @param {Object} fixtures.requestUtils The REST client.
 * @param {Object} fixtures.site         The site.
 */
async function openWithCustomizedStyles( { admin, page, requestUtils, site } ) {
	await site.setSaveToTheme( false );
	await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
	const id = await page.evaluate( () =>
		window.wp.data
			.resolveSelect( 'core' )
			.__experimentalGetCurrentGlobalStylesId()
	);
	await requestUtils.rest( {
		method: 'POST',
		path: `/wp/v2/global-styles/${ id }`,
		data: { settings: {}, styles: { color: { background: '#c0ffee' } } },
	} );
	await site.setSaveToTheme( true );

	await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
	await page.evaluate( async ( stylesId ) => {
		const { resolveSelect } = window.wp.data;
		await resolveSelect( 'core' ).getEditedEntityRecord(
			'root',
			'globalStyles',
			stylesId
		);
		await resolveSelect(
			'core'
		).__experimentalGetCurrentThemeBaseGlobalStyles();
	}, id );
	await expect(
		notice(
			page,
			'These styles have customizations that aren’t in the theme.'
		)
	).toBeVisible();
}

/**
 * A button of the notice that says some words.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string}                          text What the notice says.
 * @param {string}                          name The button's label.
 * @return {import('@playwright/test').Locator} The button.
 */
function buttonOfNotice( page, text, name ) {
	const button = page.getByRole( 'button', { name, exact: true } );

	return page
		.getByRole( 'region', { name: 'Editor content' } )
		.locator( 'div' )
		.filter( { hasText: text, has: button } )
		.last()
		.getByRole( 'button', { name, exact: true } );
}

const PART_CUSTOMIZED =
	'This template part has customizations that aren’t in the theme.';
const STYLES_CUSTOMIZED =
	'These styles have customizations that aren’t in the theme.';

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

	test( 'is reset from its notice while a Save of other templates goes on, which still names every file it wrote', async ( {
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
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await expect( noticeButton( page, 'Reset' ) ).toBeVisible();

		await addParagraphs( page, [
			[ 'wp_template_part', 'simple-theme//footer', 'Footer, saved' ],
			[ 'wp_template', 'simple-theme//page', 'Page, saved' ],
		] );

		// Reset is answered once the Save's footer has gone through and before its page has.
		await holdSaves( page, `/template-parts/${ HEADER }`, 3000 );
		await holdSaves( page, '/templates/simple-theme//page', 7000 );

		await noticeButton( page, 'Reset' ).click();
		await page
			.getByRole( 'dialog' )
			.filter( {
				hasText: 'Reset to default and clear all customizations?',
			} )
			.getByRole( 'button', { name: 'Reset', exact: true } )
			.click();
		await saveOnly( page, /Footer|Pages/ );

		await expect( snackbar( page, '“Header” reset.' ) ).toBeVisible();
		const named = snackbar( page, /templates\/page\.html/ );
		await expect( named ).toBeVisible( { timeout: 20000 } );
		await expect( named ).toContainText( 'parts/footer.html' );
		expect( await site.themeFile( 'parts/footer.html' ) ).toContain(
			'Footer, saved'
		);
		expect( await site.themeFile( PAGE_FILE ) ).toContain( 'Page, saved' );
	} );

	test( 'is saved to the theme from its notice while a Save of other templates goes on, and each names only its own files', async ( {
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
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await expect( noticeButton( page, 'Save to theme' ) ).toBeVisible();
		const successes = await keepSuccesses( page );

		await addParagraphs( page, [
			[ 'wp_template_part', 'simple-theme//footer', 'Footer, saved' ],
			[ 'wp_template', 'simple-theme//page', 'Page, saved' ],
		] );

		// The header is answered once the Save's footer has gone through and before its page has.
		await holdSaves( page, `/template-parts/${ HEADER }`, 1500 );
		await holdSaves( page, '/templates/simple-theme//page', 6000 );

		await saveOnly( page, /Footer|Pages/ );
		await noticeButton( page, 'Save to theme' ).click();

		const named = snackbar( page, /templates\/page\.html/ );
		await expect( named ).toBeVisible( { timeout: 20000 } );
		await expect( named ).toContainText( 'parts/footer.html' );
		await expect( named ).not.toContainText( 'header' );
		expect( await successes() ).toContain(
			'Saved to theme · parts/header.html'
		);
		expect(
			( await successes() ).filter( ( words ) =>
				/header\.html/.test( words )
			)
		).toEqual( [ 'Saved to theme · parts/header.html' ] );

		expect( await site.themeFile( HEADER_FILE ) ).toBe( CUSTOMIZED + '\n' );
		expect( await site.themeFile( 'parts/footer.html' ) ).toContain(
			'Footer, saved'
		);
		expect( await site.themeFile( PAGE_FILE ) ).toContain( 'Page, saved' );
	} );

	test( 'is saved to the theme from its notice after a Save of other templates was answered, and the notes of both stay', async ( {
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
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await expect( noticeButton( page, 'Save to theme' ) ).toBeVisible();

		await addParagraphs( page, [
			[ 'wp_template_part', 'simple-theme//footer', 'Footer, saved' ],
			[ 'wp_template', 'simple-theme//page', 'Page, saved' ],
		] );
		// The header is sent while the Save is under way, and answered after the
		// Save's own notice is up.
		await addNoteToSaves(
			page,
			'/templates/simple-theme//page',
			'A note of the page.',
			1500
		);
		await addNoteToSaves(
			page,
			`/template-parts/${ HEADER }`,
			'A note of the header.',
			4000
		);

		await saveOnly( page, /Footer|Pages/ );
		await page.waitForTimeout( 300 );
		await noticeButton( page, 'Save to theme' ).click();

		await expect(
			snackbar( page, 'Saved to theme · parts/header.html' )
		).toBeVisible( { timeout: 20000 } );
		await settled( page );
		await page.waitForTimeout( 500 );

		const notes = await notesShown( page );
		expect( notes ).toContain( 'A note of the page.' );
		expect( notes ).toContain( 'A note of the header.' );
		expect( notes.indexOf( 'A note of the page.' ) ).toBeLessThan(
			notes.indexOf( 'A note of the header.' )
		);
		await expect( notice( page, 'A note of the page.' ) ).toBeVisible();
	} );

	test( 'is saved to the theme from its notice before a Save of other templates is answered, and its notes stay', async ( {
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
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await expect( noticeButton( page, 'Save to theme' ) ).toBeVisible();

		await addParagraphs( page, [
			[ 'wp_template_part', 'simple-theme//footer', 'Footer, saved' ],
		] );
		await addNoteToSaves(
			page,
			`/template-parts/${ HEADER }`,
			'A note of the header.'
		);
		// The Save's footer is answered after the header.
		await holdSaves( page, '/template-parts/simple-theme//footer', 3000 );

		await saveOnly( page, /Footer/ );
		await page.waitForTimeout( 300 );
		await noticeButton( page, 'Save to theme' ).click();

		await expect(
			snackbar( page, 'Saved to theme · parts/footer.html' )
		).toBeVisible( { timeout: 20000 } );
		await settled( page );
		await page.waitForTimeout( 500 );

		expect( await notesShown( page ) ).toContain( 'A note of the header.' );
		await expect( notice( page, 'A note of the header.' ) ).toBeVisible();
	} );

	test( 'is saved anyway from its notice when Save to theme was refused over a file that changed', async ( {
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
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await expect( noticeButton( page, 'Save to theme' ) ).toBeVisible();
		await site.writeThemeFile( HEADER_FILE, fileWith( 'Changed on disk' ) );

		await noticeButton( page, 'Save to theme' ).click();
		const refused = notice(
			page,
			'Nothing was saved, because parts/header.html changed after this editor read it'
		).filter( { visible: true } );
		await expect( refused ).toBeVisible();
		await settled( page );
		expect( await site.themeFile( HEADER_FILE ) ).toBe(
			fileWith( 'Changed on disk' )
		);

		const sent = [];
		page.on( 'request', ( request ) => {
			if ( [ 'POST', 'PUT' ].includes( request.method() ) ) {
				sent.push( decodeURIComponent( request.url() ) );
			}
		} );
		await noticeButton( page, 'Save anyway' ).click();

		await expect(
			snackbar( page, 'Saved to theme · parts/header.html' )
		).toBeVisible();
		await expect
			.poll( () => site.themeFile( HEADER_FILE ) )
			.toBe( CUSTOMIZED + '\n' );
		expect( sent.filter( ( url ) => url.includes( HEADER ) ) ).toHaveLength(
			1
		);
		await expect( refused ).toHaveCount( 0 );
		expect( await site.posts( 'wp_template_part' ) ).toEqual( [] );
	} );
} );

test.describe( 'Two of the plugin’s own saves at once', () => {
	const CUSTOMIZED =
		'<!-- wp:paragraph -->\n<p>A client changed this</p>\n<!-- /wp:paragraph -->';

	test( 'Save to theme on a template part’s notice and on the styles’ notice name both files in one snackbar', async ( {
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
		await openWithCustomizedStyles( { admin, page, requestUtils, site } );
		await expect(
			buttonOfNotice( page, PART_CUSTOMIZED, 'Save to theme' )
		).toBeVisible();
		const successes = await keepSuccesses( page );

		// The header is answered first.
		await holdSaves( page, `/template-parts/${ HEADER }`, 1000 );
		await holdSaves( page, '/global-styles/', 2500 );
		await buttonOfNotice( page, PART_CUSTOMIZED, 'Save to theme' ).click();
		await buttonOfNotice(
			page,
			STYLES_CUSTOMIZED,
			'Save to theme'
		).click();

		const both = snackbar(
			page,
			'Saved to theme · parts/header.html, theme.json'
		);
		await expect( both ).toBeVisible( { timeout: 20000 } );
		await settled( page );
		await expect( both ).toBeVisible();
		await expect( page.getByTestId( 'snackbar' ) ).toHaveText( [
			'Saved to theme · parts/header.html, theme.json',
		] );
		expect( await successes() ).toEqual( [
			'Saved to theme · parts/header.html',
			'Saved to theme · parts/header.html, theme.json',
		] );

		expect( await site.themeFile( HEADER_FILE ) ).toBe( CUSTOMIZED + '\n' );
		expect(
			JSON.parse( await site.themeFile( 'theme.json' ) ).styles.color
				.background
		).toBe( '#c0ffee' );
	} );

	test( 'Reset on a template part’s notice and Save to theme on the styles’ notice each say what they did', async ( {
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
		await openWithCustomizedStyles( { admin, page, requestUtils, site } );
		await expect(
			buttonOfNotice( page, PART_CUSTOMIZED, 'Reset' )
		).toBeVisible();

		// Reset is answered first.
		await holdSaves( page, `/template-parts/${ HEADER }`, 1000 );
		await holdSaves( page, '/global-styles/', 2500 );
		await buttonOfNotice( page, PART_CUSTOMIZED, 'Reset' ).click();
		await page
			.getByRole( 'dialog' )
			.filter( {
				hasText: 'Reset to default and clear all customizations?',
			} )
			.getByRole( 'button', { name: 'Reset', exact: true } )
			.click();
		await buttonOfNotice(
			page,
			STYLES_CUSTOMIZED,
			'Save to theme'
		).click();

		await expect(
			snackbar( page, 'Saved to theme · theme.json' )
		).toBeVisible( { timeout: 20000 } );
		await settled( page );
		await expect( snackbar( page, '“Header” reset.' ) ).toBeVisible();
		await expect(
			snackbar( page, 'Saved to theme · theme.json' )
		).toBeVisible();
		expect( await site.posts( 'wp_template_part' ) ).toEqual( [] );
	} );

	test.describe( 'on WordPress 7.2', () => {
		skipUnlessWordPress( '>= 7.2' );

		test( 'Save to theme on a row and on the styles’ notice name both files in one snackbar', async ( {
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
			await openWithCustomizedStyles( {
				admin,
				page,
				requestUtils,
				site,
			} );
			const successes = await keepSuccesses( page );

			// The row is answered first.
			await holdSaves( page, '/global-styles/', 2500 );
			await buttonOfNotice(
				page,
				STYLES_CUSTOMIZED,
				'Save to theme'
			).click();
			// The row's action, as the Templates list runs it, in the same page.
			await page.evaluate( async ( module ) => {
				const { default: actions } = await import( module );
				await actions[ 'pattern-builder-save-to-theme' ].callback( [
					{ type: 'wp_template', id: 'simple-theme//page' },
				] );
			}, '@pattern-builder/template-actions' );

			const both = snackbar(
				page,
				'Saved to theme · templates/page.html, theme.json'
			);
			await expect( both ).toBeVisible( { timeout: 20000 } );
			await settled( page );
			expect( await successes() ).toEqual( [
				'Saved to theme · templates/page.html',
				'Saved to theme · templates/page.html, theme.json',
			] );
			expect( await site.themeFile( PAGE_FILE ) ).toBe( content + '\n' );
		} );
	} );
} );

test.describe( 'Styles with customizations that aren’t in the theme', () => {
	for ( const [ when, stylesMs, pageMs ] of [
		[ 'before the Save’s page', 2000, 6000 ],
		[ 'after the Save’s notice', 4000, 0 ],
	] ) {
		test( `are saved to the theme from their notice while a Save of templates goes on, answered ${ when }, and each names only its own files`, async ( {
			admin,
			page,
			requestUtils,
			site,
		} ) => {
			await site.setSaveToTheme( false );
			await openInSiteEditor(
				{ admin, page },
				'wp_template_part',
				HEADER
			);
			const id = await page.evaluate( () =>
				window.wp.data
					.resolveSelect( 'core' )
					.__experimentalGetCurrentGlobalStylesId()
			);
			await requestUtils.rest( {
				method: 'POST',
				path: `/wp/v2/global-styles/${ id }`,
				data: {
					settings: {},
					styles: { color: { background: '#c0ffee' } },
				},
			} );
			await site.setSaveToTheme( true );

			await openInSiteEditor(
				{ admin, page },
				'wp_template_part',
				HEADER
			);
			await page.evaluate( async ( stylesId ) => {
				const { resolveSelect } = window.wp.data;
				await resolveSelect( 'core' ).getEditedEntityRecord(
					'root',
					'globalStyles',
					stylesId
				);
				await resolveSelect(
					'core'
				).__experimentalGetCurrentThemeBaseGlobalStyles();
			}, id );
			await expect(
				notice(
					page,
					'These styles have customizations that aren’t in the theme.'
				)
			).toBeVisible();
			const successes = await keepSuccesses( page );

			await addParagraphs( page, [
				[ 'wp_template_part', 'simple-theme//footer', 'Footer, saved' ],
				[ 'wp_template', 'simple-theme//page', 'Page, saved' ],
			] );

			await holdSaves( page, '/global-styles/', stylesMs );
			await holdSaves( page, '/templates/simple-theme//page', pageMs );

			await saveOnly( page, /Footer|Pages/ );
			await noticeButton( page, 'Save to theme' ).click();

			const named = snackbar( page, /templates\/page\.html/ );
			await expect( named ).toBeVisible( { timeout: 20000 } );
			await expect( named ).toContainText( 'parts/footer.html' );
			await expect
				.poll( async () =>
					( await successes() ).filter( ( words ) =>
						/theme\.json/.test( words )
					)
				)
				.toEqual( [ 'Saved to theme · theme.json' ] );
			await settled( page );
			expect(
				( await successes() ).filter( ( words ) =>
					/theme\.json/.test( words )
				)
			).toEqual( [ 'Saved to theme · theme.json' ] );

			expect(
				JSON.parse( await site.themeFile( 'theme.json' ) ).styles.color
					.background
			).toBe( '#c0ffee' );
			expect( await site.themeFile( 'parts/footer.html' ) ).toContain(
				'Footer, saved'
			);
			expect( await site.themeFile( PAGE_FILE ) ).toContain(
				'Page, saved'
			);
		} );
	}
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

	test( 'says a refusal from its row as it reads', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		await customize(
			{ requestUtils, site },
			'templates',
			'simple-theme//page',
			'<!-- wp:paragraph -->\n<p>Customized on the site</p>\n<!-- /wp:paragraph -->'
		);
		// The server builds its words from a title, whose entities stay encoded.
		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					'/templates/simple-theme//page'
				),
			( route ) =>
				isSave( route )
					? refuse(
							'Nothing was saved, because it places the synced pattern “Tom &amp; Jerry &lt;b&gt;”, which is stored on this site.'
					  )( route )
					: route.fallback()
		);

		await admin.visitSiteEditor( { postType: 'wp_template' } );
		await page
			.getByRole( 'gridcell' )
			.filter( { has: page.getByText( 'Pages', { exact: true } ) } )
			.getByRole( 'button', { name: 'Actions', exact: true } )
			.click();
		await page
			.getByRole( 'menu', { name: 'Actions' } )
			.getByRole( 'menuitem', { name: 'Save to theme', exact: true } )
			.click();

		await expect(
			snackbar(
				page,
				'Nothing was saved, because it places the synced pattern “Tom & Jerry <b>”, which is stored on this site.'
			)
		).toBeVisible();
		await expect( snackbar( page, /&amp;|&lt;/ ) ).toHaveCount( 0 );
	} );

	test( 'leaves nothing it saved for the next save to name', async ( {
		admin,
		editor,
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

		// The header is refused over a file that changed under the editor.
		await site.writeThemeFile( HEADER_FILE, fileWith( 'As the file was' ) );
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.first()
			.fill( 'Mine' );
		await site.writeThemeFile( HEADER_FILE, fileWith( 'Theirs' ) );
		await saveInSiteEditor( page );
		await expect( noticeButton( page, 'Save anyway' ) ).toBeVisible();
		await settled( page );

		// The row's action, as the Templates list runs it, in the same page.
		await page.evaluate( async ( module ) => {
			const { default: actions } = await import( module );
			await actions[ 'pattern-builder-save-to-theme' ].callback( [
				{ type: 'wp_template', id: 'simple-theme//page' },
			] );
		}, '@pattern-builder/template-actions' );
		await expect(
			snackbar( page, 'Saved to theme · templates/page.html' )
		).toBeVisible();
		expect( await site.themeFile( PAGE_FILE ) ).toBe( content + '\n' );
		await settled( page );

		// Save anyway names what it wrote, and nothing the row saved.
		await noticeButton( page, 'Save anyway' ).click();
		await expect(
			snackbar( page, 'Saved to theme · parts/header.html' )
		).toBeVisible();
		await expect( snackbar( page, /templates\/page\.html/ ) ).toHaveCount(
			0
		);
		expect( await site.themeFile( HEADER_FILE ) ).toContain( 'Mine' );
	} );

	test( 'leaves standing the refusal of a row its Save to theme never reached', async ( {
		admin,
		browserErrors,
		editor,
		page,
		site,
	} ) => {
		const refused =
			'Nothing was saved, because the header holds what belongs to this site.';
		const footerRefused =
			'Nothing was saved, because the footer holds what belongs to this site.';
		const refuseSavesOf = ( id, words ) =>
			page.route(
				( url ) =>
					decodeURIComponent( url.toString() ).includes(
						`/template-parts/${ id }`
					),
				( route ) =>
					isSave( route )
						? refuse( words )( route )
						: route.fallback()
			);

		const before = await site.themeFile( HEADER_FILE );
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.first()
			.fill( 'Header, refused' );
		await refuseSavesOf( HEADER, refused );
		await saveInSiteEditor( page );
		await expect( notice( page, refused ) ).toBeVisible();
		await settled( page );

		// An event that says nothing of what was saved is no word that a save ended.
		await page.evaluate( () =>
			window.dispatchEvent(
				new window.CustomEvent( 'pattern-builder-own-save-ended' )
			)
		);
		await expect( notice( page, refused ) ).toBeVisible();
		expect(
			browserErrors.filter( ( error ) => error.startsWith( 'Uncaught' ) )
		).toEqual( [] );

		const sent = [];
		page.on( 'request', ( request ) => {
			if ( request.method() !== 'GET' ) {
				sent.push( decodeURIComponent( request.url() ) );
			}
		} );
		await refuseSavesOf( 'simple-theme//footer', footerRefused );

		// The row's action on two rows, as the list runs it: the first is refused.
		await page.evaluate(
			async ( [ module, header ] ) => {
				const { default: actions } = await import( module );
				await actions[ 'pattern-builder-save-to-theme' ].callback( [
					{ type: 'wp_template_part', id: 'simple-theme//footer' },
					{ type: 'wp_template_part', id: header },
				] );
			},
			[ '@pattern-builder/template-actions', HEADER ]
		);
		await expect( snackbar( page, footerRefused ) ).toBeVisible();
		await settled( page );
		await page.waitForTimeout( 500 );

		expect( sent.filter( ( url ) => url.includes( HEADER ) ) ).toEqual(
			[]
		);
		await expect( notice( page, refused ) ).toBeVisible();
		expect(
			( await failures( page ) ).filter(
				( { content } ) => content === footerRefused
			)
		).toHaveLength( 1 );
		expect( await site.themeFile( HEADER_FILE ) ).toBe( before );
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
			name: 'Save to the theme',
		} );
		await expect( toggle ).toBeChecked();
		// What it costs is said once, here.
		await expect(
			page.getByText( 'WordPress keeps no revisions of what is saved' )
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

		// Saved again without reloading, the page still holds the picture as it placed
		// it; the save writes the pattern as it is, and says nothing of moving a file.
		const madeFirst = await site.themeFile(
			'patterns/template-media-header-image.php'
		);
		const answered = page.waitForResponse(
			( response ) =>
				response.request().method() !== 'GET' &&
				/template-parts\/simple-theme\/\/header/.test(
					decodeURIComponent( response.url() )
				)
		);
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.filter( { hasText: 'Header tagline' } )
			.fill( 'Saved without reloading' );
		await saveInSiteEditor( page );
		const second = await ( await answered ).json();
		expect(
			second.pattern_builder_theme_save.notes.join( ' ' )
		).not.toMatch( /Header image/ );
		await expect(
			notice( page, /moved into the theme as the pattern/ )
		).toBeHidden();
		expect( await site.themeFile( HEADER_FILE ) ).toContain(
			'Saved without reloading'
		);
		expect(
			await site.themeFile( 'patterns/template-media-header-image.php' )
		).toBe( madeFirst );

		// The editor is now sent the pattern as a copy; another save puts the same
		// reference back, and makes no second pattern.
		await page.reload();
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.filter( { hasText: 'Saved without reloading' } )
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
				const steady = now === last && ! now.includes( 'wp:pattern' );
				last = now;
				expect( steady ).toBe( true );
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
		// template around them was not changed and is not written. Each part is
		// named once, by the Save or by the save that follows the menu: the editor
		// sometimes gives a part's Navigation block the menu's `ref` as an edit,
		// and then that part goes with the Save.
		for ( const file of [ HEADER_FILE, 'parts/footer.html' ] ) {
			await expect( snackbar( page, file ) ).toBeVisible();
		}
		const link =
			'<!-- wp:navigation-link {"label":"Shop","url":"/shop/","kind":"custom"} /-->';
		for ( const file of [ HEADER_FILE, 'parts/footer.html' ] ) {
			await expect
				.poll( () => site.themeFile( file ), { message: file } )
				.toContain( link );
		}
		expect( await site.themeFile( PAGE_FILE ) ).toBe( pageBefore );
		expect( await site.posts( 'wp_template_part' ) ).toEqual( [] );
	} );

	test( 'is named for the Save and for the save that follows it, each in its own snackbar', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		// The footer names the menu, so the editor never gives its block the menu as
		// an edit, and it is always the save that follows the menu.
		const menu = await requestUtils.createNavigationMenu( {
			title: 'Main',
			content:
				'<!-- wp:navigation-link {"label":"Home","url":"/","kind":"custom"} /-->',
		} );
		await site.writeThemeFile(
			'parts/footer.html',
			`<!-- wp:navigation {"ref":${ menu.id }} /-->\n`
		);

		await openInSiteEditor(
			{ admin, page },
			'wp_template',
			'simple-theme//page'
		);
		await page.waitForFunction(
			() =>
				window.wp.data
					.select( 'core/block-editor' )
					.getBlocksByName( 'core/navigation' ).length === 2
		);
		await addMenuLink( page, 'Shop' );
		// An edit of the header's own puts it in the Save.
		await page.evaluate( () => {
			const { select, dispatch } = window.wp.data;
			const { getBlocksByName, getBlockAttributes } =
				select( 'core/block-editor' );
			const tagline = getBlocksByName( 'core/paragraph' ).find(
				( clientId ) =>
					String( getBlockAttributes( clientId ).content ) ===
					'Header tagline'
			);

			dispatch( 'core/block-editor' ).updateBlockAttributes( tagline, {
				content: 'Said in the header',
			} );
		} );
		await page.waitForFunction( () =>
			window.wp.data
				.select( 'core' )
				.hasEditsForEntityRecord(
					'postType',
					'wp_template_part',
					'simple-theme//header'
				)
		);

		// The follow-up's answer arrives long after the Save's.
		let releaseFooter;
		const footerHeld = new Promise( ( resolve ) => {
			releaseFooter = resolve;
		} );
		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					'/template-parts/simple-theme//footer'
				),
			async ( route ) => {
				if ( route.request().method() !== 'POST' ) {
					return route.continue();
				}
				const response = await route.fetch();
				await footerHeld;
				await route.fulfill( { response } );
			}
		);

		await saveInSiteEditor( page );

		const saved = snackbar( page, 'Saved to theme' );
		await expect( saved ).toHaveText( [
			/^Site updated\. Saved to theme · parts\/header\.html/,
		] );

		releaseFooter();
		await expect( saved ).toHaveText( [
			/^Site updated\. Saved to theme · parts\/header\.html/,
			'Saved to theme · parts/footer.html',
		] );
		expect( await site.themeFile( 'parts/footer.html' ) ).toContain(
			'<!-- wp:navigation-link {"label":"Shop","url":"/shop/","kind":"custom"} /-->'
		);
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

/**
 * The markup of every template and part of the theme, by path.
 *
 * @param {Object} site The site.
 * @return {Promise<Object<string, string>>} Path => content.
 */
async function templateFiles( site ) {
	const files = {};
	for ( const file of await site.themeFiles() ) {
		if ( /^(parts|templates)\//.test( file ) ) {
			files[ file ] = await site.themeFile( file );
		}
	}

	return files;
}

test.describe( 'A menu changed where the blocks on screen are no template’s', () => {
	test( 'in a page in the post editor, saves the menu and writes nothing to the theme', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		const menu = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/navigation',
			data: {
				title: 'Main',
				status: 'publish',
				content:
					'<!-- wp:navigation-link {"label":"Home","url":"/","kind":"custom"} /-->',
			},
		} );
		const post = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/pages',
			data: {
				title: 'Contact',
				status: 'publish',
				content: `<!-- wp:paragraph -->\n<p>The page’s own words.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:navigation {"ref":${ menu.id }} /-->`,
			},
		} );
		const before = await templateFiles( site );
		const templateSaves = [];
		page.on( 'request', ( request ) => {
			if (
				request.method() !== 'GET' &&
				/wp\/v2\/(templates|template-parts)/.test(
					decodeURIComponent( request.url() )
				)
			) {
				templateSaves.push( decodeURIComponent( request.url() ) );
			}
		} );

		await admin.editPost( post.id );
		// The page by itself, which is how the post editor opens one.
		await page.evaluate( () =>
			window.wp.data
				.dispatch( 'core/editor' )
				.setRenderingMode( 'post-only' )
		);
		await page.waitForFunction( ( id ) => {
			const { getBlocksByName, getBlockAttributes, getBlocks } =
				window.wp.data.select( 'core/block-editor' );
			const [ navigation ] = getBlocksByName( 'core/navigation' );

			return (
				navigation &&
				Number( getBlockAttributes( navigation ).ref ) === id &&
				getBlocks( navigation ).length > 0
			);
		}, menu.id );
		await addMenuLink( page, 'Shop' );

		await page
			.getByRole( 'region', { name: 'Editor top bar' } )
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();
		const panelSave = page
			.getByRole( 'region', { name: /(Editor publish|Save panel)/ } )
			.getByRole( 'button', { name: 'Save', exact: true } );
		await expect(
			panelSave.or( page.getByTestId( 'snackbar' ) ).first()
		).toBeVisible();
		if ( await panelSave.isVisible() ) {
			await panelSave.click();
		}

		// The menu is saved, and the editor has had time to send whatever it was going to.
		await expect
			.poll(
				async () =>
					(
						await requestUtils.rest( {
							path: `/wp/v2/navigation/${ menu.id }`,
							params: { context: 'edit' },
						} )
					).content.raw
			)
			.toContain( '"label":"Shop"' );
		await page.waitForFunction(
			() =>
				window.wp.data
					.select( 'core' )
					.__experimentalGetEntitiesBeingSaved().length === 0
		);
		// Nothing is meant to happen next, and that takes waiting for.
		await page.waitForTimeout( 1500 );

		expect( templateSaves ).toEqual( [] );
		expect( await templateFiles( site ) ).toEqual( before );
		expect( await site.posts( 'wp_template' ) ).toEqual( [] );
	} );
} );

test.describe( 'A template part someone else saved while it was open here', () => {
	const theirs =
		'<!-- wp:navigation /-->\n\n<!-- wp:paragraph -->\n<p>Someone else’s newer work</p>\n<!-- /wp:paragraph -->';

	test( 'is not written over by the save that follows a menu, and that is said', async ( {
		admin,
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
				content:
					'<!-- wp:navigation-link {"label":"Home","url":"/","kind":"custom"} /-->',
			},
		} );
		await site.writeThemeFile(
			HEADER_FILE,
			'<!-- wp:navigation /-->\n\n<!-- wp:paragraph -->\n<p>As the file was when this editor opened it</p>\n<!-- /wp:paragraph -->\n'
		);

		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await page.waitForFunction( () => {
			const { getBlocksByName, getBlockAttributes, getBlocks } =
				window.wp.data.select( 'core/block-editor' );
			const [ navigation ] = getBlocksByName( 'core/navigation' );

			return (
				navigation &&
				getBlockAttributes( navigation ).ref &&
				getBlocks( navigation ).length > 0
			);
		} );

		// Someone else saves the part.
		await requestUtils.rest( {
			method: 'PUT',
			path: `/wp/v2/template-parts/${ HEADER }`,
			data: { content: theirs },
		} );

		// Here, only the menu is changed, and saved.
		await addMenuLink( page, 'Shop' );
		await saveInSiteEditor( page );

		await expect(
			notice( page, /parts\/header\.html was not updated with it/ )
		).toBeVisible();
		expect( await site.themeFile( HEADER_FILE ) ).toBe( theirs + '\n' );

		// The next Save the person starts takes it down.
		await editStyles( page );
		await saveInSiteEditor( page );
		await expect(
			snackbar( page, 'Saved to theme · theme.json' )
		).toBeVisible();
		await expect(
			notice( page, /parts\/header\.html was not updated with it/ )
		).toHaveCount( 0 );
	} );

	test( 'is not written over with an old customization by the save that follows a menu', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		const file =
			'<!-- wp:navigation /-->\n\n<!-- wp:paragraph -->\n<p>The theme file’s newer words</p>\n<!-- /wp:paragraph -->\n';
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/navigation',
			data: {
				title: 'Main',
				status: 'publish',
				content:
					'<!-- wp:navigation-link {"label":"Home","url":"/","kind":"custom"} /-->',
			},
		} );
		// A newer file came from git; an old customization is still on the site.
		await site.writeThemeFile( HEADER_FILE, file );
		await customize(
			{ requestUtils, site },
			'template-parts',
			HEADER,
			'<!-- wp:navigation /-->\n\n<!-- wp:paragraph -->\n<p>An old customization</p>\n<!-- /wp:paragraph -->'
		);
		const rows = await site.posts( 'wp_template_part' );
		expect( rows ).toHaveLength( 1 );

		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await addMenuLink( page, 'Shop' );
		await saveInSiteEditor( page );

		await expect(
			notice( page, /parts\/header\.html was not updated with it/ )
		).toBeVisible();
		expect( await site.themeFile( HEADER_FILE ) ).toBe( file );
		expect( await site.posts( 'wp_template_part' ) ).toEqual( rows );
	} );

	test( 'is still written when it is only this editor that rewrote a part written by hand', async ( {
		admin,
		page,
		site,
	} ) => {
		// Markup as a person writes it, which WordPress 7.2 rewrites as it parses it:
		// a button's width, a text alignment, a Post Date.
		const written = ( name ) =>
			fs
				.readFileSync( join( SURVIVORS, `${ name }.php` ), 'utf8' )
				.replace( /^[\s\S]*?\?>\n/, '' );
		await site.writeThemeFile(
			HEADER_FILE,
			'<!-- wp:navigation /-->\n\n' +
				written( 'wide-button' ) +
				'\n' +
				written( 'post-date' )
		);

		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await addMenuLink( page, 'Shop' );
		await saveInSiteEditor( page );

		await expect(
			snackbar( page, 'Saved to theme · parts/header.html' )
		).toBeVisible();
		await expect( notice( page, /was not updated with it/ ) ).toHaveCount(
			0
		);
		expect( await site.themeFile( HEADER_FILE ) ).toContain(
			'<!-- wp:navigation-link {"label":"Shop","url":"/shop/","kind":"custom"} /-->'
		);
	} );

	/**
	 * Opens the page template, changes it and the footer here, and changes both
	 * files elsewhere before this editor saves them.
	 *
	 * @param {Object} fixtures        The test's fixtures.
	 * @param {Object} fixtures.admin  The admin helper.
	 * @param {Object} fixtures.editor The editor helper.
	 * @param {Object} fixtures.page   The page.
	 * @param {Object} fixtures.site   The site.
	 */
	async function changeBothFilesUnderTheEditor( {
		admin,
		editor,
		page,
		site,
	} ) {
		await openInSiteEditor(
			{ admin, page },
			'wp_template',
			'simple-theme//page'
		);
		await page.waitForFunction( () => {
			const { getBlocksByName, getBlockAttributes } =
				window.wp.data.select( 'core/block-editor' );
			const menus = getBlocksByName( 'core/navigation' );

			return (
				menus.length === 2 &&
				menus.every( ( id ) => getBlockAttributes( id ).ref )
			);
		} );
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: { content: 'Added to the page template' },
		} );
		await page.evaluate( () =>
			window.wp.data
				.dispatch( 'core' )
				.editEntityRecord(
					'postType',
					'wp_template_part',
					'simple-theme//footer',
					{
						content:
							'<!-- wp:paragraph -->\n<p>Footer, changed here</p>\n<!-- /wp:paragraph -->',
					}
				)
		);

		await site.writeThemeFile(
			PAGE_FILE,
			( await site.themeFile( PAGE_FILE ) ) +
				'\n<!-- wp:site-tagline /-->\n'
		);
		await site.writeThemeFile(
			'parts/footer.html',
			( await site.themeFile( 'parts/footer.html' ) ) +
				'\n<!-- wp:site-tagline /-->\n'
		);
	}

	/**
	 * Expects one refusal for each of the two files, each with its own Save anyway,
	 * and none of WordPress's notices of the same failure, once every save of the
	 * Save is answered: the editor saves the template it holds a second time, and
	 * WordPress raises a notice for each of the two.
	 *
	 * @param {import('@playwright/test').Page} page The page.
	 */
	async function expectOneRefusalForEachFile( page ) {
		for ( const file of [ 'templates/page.html', 'parts/footer.html' ] ) {
			// On 7.2 WordPress's own notice of the failure, until it is taken down, holds
			// the same words in details it keeps hidden.
			await expect(
				notice(
					page,
					`Nothing was saved, because ${ file } changed after this editor read it`
				).filter( { visible: true } )
			).toBeVisible();
		}
		await page.waitForFunction(
			() =>
				window.wp.data
					.select( 'core' )
					.__experimentalGetEntitiesBeingSaved().length === 0 &&
				! window.wp.data.select( 'core/editor' ).isSavingPost()
		);

		expect(
			await page.evaluate( () =>
				window.wp.data
					.select( 'core/notices' )
					.getNotices()
					.filter( ( { status } ) => status === 'error' )
					.map( ( { id } ) => id )
					.sort()
			)
		).toEqual( [
			'pattern-builder/save-to-theme-refused/wp_template/simple-theme//page',
			'pattern-builder/save-to-theme-refused/wp_template_part/simple-theme//footer',
		] );
		await expect(
			page.getByText( /Updating failed|Saving failed/ )
		).toHaveCount( 0 );
		await expect( noticeButton( page, 'Save anyway' ) ).toHaveCount( 2 );
	}

	test( 'offers Save anyway for each file of one Save that changed', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		await changeBothFilesUnderTheEditor( { admin, editor, page, site } );
		await saveInSiteEditor( page );

		await expectOneRefusalForEachFile( page );

		await noticeButton( page, 'Save anyway' ).first().click();
		await expect( noticeButton( page, 'Save anyway' ) ).toHaveCount( 1 );
		await noticeButton( page, 'Save anyway' ).click();

		await expect
			.poll( () => site.themeFile( PAGE_FILE ) )
			.toContain( 'Added to the page template' );
		await expect
			.poll( () => site.themeFile( 'parts/footer.html' ) )
			.toContain( 'Footer, changed here' );
	} );

	// The template is saved twice, by the Save panel and then by the editor, and
	// each order of the three refusals ended with one of WordPress's notices left.
	for ( const [ order, delays ] of [
		[
			'the part’s refusal comes between the template’s two',
			{ page: [ 0, 1500 ], footer: [ 500 ] },
		],
		[
			'the part’s refusal comes after the template’s two',
			{ page: [ 0, 0 ], footer: [ 1500 ] },
		],
	] ) {
		test( `says each refusal once and takes down WordPress’s notices when ${ order }`, async ( {
			admin,
			editor,
			page,
			site,
		} ) => {
			await changeBothFilesUnderTheEditor( {
				admin,
				editor,
				page,
				site,
			} );

			const answered = { page: 0, footer: 0 };
			await page.route(
				( url ) =>
					/\/(templates\/simple-theme\/\/page|template-parts\/simple-theme\/\/footer)(\?|$)/.test(
						decodeURIComponent( url.pathname + url.search )
					),
				async ( route ) => {
					if ( route.request().method() !== 'POST' ) {
						return route.fallback();
					}
					const which = route.request().url().includes( 'footer' )
						? 'footer'
						: 'page';
					const delay = delays[ which ][ answered[ which ]++ ] ?? 0;
					const response = await route.fetch();
					await new Promise( ( resolve ) =>
						setTimeout( resolve, delay )
					);
					await route.fulfill( { response } );
				}
			);
			await saveInSiteEditor( page );

			await expectOneRefusalForEachFile( page );
			expect( answered ).toEqual( { page: 2, footer: 1 } );
		} );
	}

	test( 'refuses this editor’s own Save until the person chooses to save anyway', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		await site.writeThemeFile(
			HEADER_FILE,
			'<!-- wp:paragraph -->\n<p>As the file was</p>\n<!-- /wp:paragraph -->\n'
		);
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		const paragraph = editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.first();

		// Two saves one after the other, with nobody else about, are two saves.
		for ( const words of [ 'Saved once', 'Saved twice' ] ) {
			await paragraph.fill( words );
			await saveInSiteEditor( page );
			await expect
				.poll( () => site.themeFile( HEADER_FILE ) )
				.toContain( words );
			await expect(
				notice( page, /changed after this editor read it/ )
			).toHaveCount( 0 );
		}

		await requestUtils.rest( {
			method: 'PUT',
			path: `/wp/v2/template-parts/${ HEADER }`,
			data: { content: theirs },
		} );
		await paragraph.fill( 'Saved a third time' );
		await saveInSiteEditor( page );

		await expect(
			notice(
				page,
				/Nothing was saved, because parts\/header\.html changed after this editor read it/
			)
		).toBeVisible();
		expect( await site.themeFile( HEADER_FILE ) ).toBe( theirs + '\n' );

		await noticeButton( page, 'Save anyway' ).click();

		await expect
			.poll( () => site.themeFile( HEADER_FILE ) )
			.toBe(
				'<!-- wp:paragraph -->\n<p>Saved a third time</p>\n<!-- /wp:paragraph -->\n'
			);
	} );
} );

const fileWith = ( words ) =>
	`<!-- wp:paragraph -->\n<p>${ words }</p>\n<!-- /wp:paragraph -->\n`;

/**
 * Answers a save as a server that refuses it in plain words.
 *
 * @param {string} message What the server says.
 * @return {Function} The route handler.
 */
const refuse = ( message ) => ( route ) =>
	route.fulfill( {
		status: 403,
		contentType: 'application/json',
		body: JSON.stringify( {
			code: 'rest_forbidden',
			message,
			data: { status: 403 },
		} ),
	} );

/**
 * Answers a save as a server that failed.
 *
 * @param {string} [message] What it says, if anything.
 * @return {Function} The route handler.
 */
const fail = ( message ) => ( route ) =>
	route.fulfill( {
		status: 500,
		contentType: 'application/json',
		body: JSON.stringify( {
			code: 'internal_server_error',
			...( message ? { message } : {} ),
			data: { status: 500 },
		} ),
	} );

const isSave = ( route ) =>
	[ 'POST', 'PUT' ].includes( route.request().method() );

/**
 * Changes the site's styles in the editor.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<Object>} The styles as they were saved before.
 */
function editStyles( page ) {
	return page.evaluate( async () => {
		const { resolveSelect, select, dispatch } = window.wp.data;
		const id =
			await resolveSelect(
				'core'
			).__experimentalGetCurrentGlobalStylesId();
		await resolveSelect( 'core' ).getEditedEntityRecord(
			'root',
			'globalStyles',
			id
		);
		const saved =
			select( 'core' ).getRawEntityRecord( 'root', 'globalStyles', id )
				?.styles ?? {};
		dispatch( 'core' ).editEntityRecord( 'root', 'globalStyles', id, {
			styles: { color: { background: '#123456' } },
		} );

		return saved;
	} );
}

/**
 * Has every save of styles refused because the theme's styles changed under the
 * page.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function refuseStylesAsChanged( page ) {
	await page.route(
		( url ) =>
			decodeURIComponent( url.toString() ).includes(
				'/wp/v2/global-styles/'
			),
		( route ) =>
			isSave( route )
				? route.fulfill( {
						status: 409,
						contentType: 'application/json',
						body: JSON.stringify( {
							code: 'pattern_builder_theme_changed',
							message:
								'The theme’s styles changed since this page read them.',
							data: { status: 409 },
						} ),
				  } )
				: route.fallback()
	);
}

/**
 * Waits until nothing is saving.
 *
 * @param {import('@playwright/test').Page} page      The page.
 * @param {number}                          [timeout] How long to wait, in milliseconds.
 */
async function settled( page, timeout ) {
	await page.waitForFunction(
		() =>
			window.wp.data
				.select( 'core' )
				.__experimentalGetEntitiesBeingSaved().length === 0 &&
			! window.wp.data.select( 'core/editor' ).isSavingPost(),
		null,
		timeout ? { timeout } : {}
	);
}

/**
 * Whether a request is the save or the read of one menu.
 *
 * @param {URL}    url The request's URL.
 * @param {number} id  The menu's ID.
 * @return {boolean} Whether it is of that menu, and of no other whose ID begins the same.
 */
const isOfMenu = ( url, id ) =>
	new RegExp( `/wp/v2/navigation/${ id }(?:[?&]|$)` ).test(
		decodeURIComponent( url.toString() )
	);

/**
 * The error notices and snackbars on screen.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<{id: string, content: string}[]>} Each, by id and words.
 */
function failures( page ) {
	return page.evaluate( () =>
		window.wp.data
			.select( 'core/notices' )
			.getNotices()
			.filter( ( { status } ) => status === 'error' )
			.map( ( { id, content } ) => ( {
				id,
				content: String( content ),
			} ) )
	);
}

/**
 * WordPress's own notices of failures, which are not the editor's notice of the
 * template it holds.
 *
 * @param {{id: string}[]} notices The error notices on screen.
 * @return {{id: string}[]} Those of the Save panel.
 */
const panelFailures = ( notices ) =>
	notices.filter(
		( { id } ) =>
			! id.startsWith( 'pattern-builder/' ) && id !== 'editor-save'
	);

/**
 * The menu the first Navigation block on screen shows, once the editor holds it.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<number>} The menu's ID.
 */
async function menuOfFirstNavigation( page ) {
	await page.evaluate( () => {
		const { select, dispatch } = window.wp.data;
		const [ navigation ] =
			select( 'core/block-editor' ).getBlocksByName( 'core/navigation' );

		return dispatch( 'core/block-editor' ).selectBlock( navigation );
	} );
	const ref = await page.waitForFunction( () => {
		const { select } = window.wp.data;
		const [ navigation ] =
			select( 'core/block-editor' ).getBlocksByName( 'core/navigation' );
		const id =
			select( 'core/block-editor' ).getBlockAttributes( navigation ).ref;

		return (
			id &&
			select( 'core' ).getEntityRecord(
				'postType',
				'wp_navigation',
				id
			) &&
			id
		);
	} );

	return ref.jsonValue();
}

test.describe( 'One Save that ends in several failures', () => {
	/**
	 * Opens the header and has the next save of it refused for a file that changed
	 * under the editor, twice: by the Save, and by the Save anyway after it.
	 *
	 * @param {Object} fixtures        The test's fixtures.
	 * @param {Object} fixtures.admin  The admin helper.
	 * @param {Object} fixtures.editor The editor helper.
	 * @param {Object} fixtures.page   The page.
	 * @param {Object} fixtures.site   The site.
	 * @return {Promise<import('@playwright/test').Locator>} The paragraph edited.
	 */
	async function refusedTwice( { admin, editor, page, site } ) {
		await site.writeThemeFile( HEADER_FILE, fileWith( 'As the file was' ) );
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		const paragraph = editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.first();
		await paragraph.fill( 'Mine once' );

		await site.writeThemeFile( HEADER_FILE, fileWith( 'Theirs once' ) );
		await saveInSiteEditor( page );
		await expect( noticeButton( page, 'Save anyway' ) ).toBeVisible();
		await settled( page );

		await site.writeThemeFile( HEADER_FILE, fileWith( 'Theirs twice' ) );
		await noticeButton( page, 'Save anyway' ).click();
		await expect( noticeButton( page, 'Save anyway' ) ).toBeVisible();
		await settled( page );
		expect( await site.themeFile( HEADER_FILE ) ).toBe(
			fileWith( 'Theirs twice' )
		);

		return paragraph;
	}

	test( 'goes through on a second Save anyway after the first was refused again', async ( {
		admin,
		browserErrors,
		editor,
		page,
		site,
	} ) => {
		await refusedTwice( { admin, editor, page, site } );

		await noticeButton( page, 'Save anyway' ).click();

		await expect
			.poll( () => site.themeFile( HEADER_FILE ) )
			.toBe( fileWith( 'Mine once' ) );
		await expect(
			snackbar( page, 'Saved to theme · parts/header.html' )
		).toBeVisible();
		await settled( page );
		await expect(
			notice( page, /changed after this editor read it/ )
		).toHaveCount( 0 );
		expect( browserErrors.filter( ( e ) => /Uncaught/.test( e ) ) ).toEqual(
			[]
		);
	} );

	test( 'says a failure of the next Save after a Save anyway that was refused again', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		const paragraph = await refusedTwice( { admin, editor, page, site } );

		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					`/template-parts/${ HEADER }`
				),
			( route ) =>
				isSave( route )
					? fail( 'The server could not save this.' )( route )
					: route.fallback()
		);
		await paragraph.fill( 'Mine twice' );
		await saveInSiteEditor( page );

		// WordPress says it, in its own notice of the editor's save.
		await expect( notice( page, /Updating failed/ ) ).toBeVisible();
		await settled( page );
		await expect(
			notice( page, /changed after this editor read it/ )
		).toHaveCount( 0 );
		expect( ( await failures( page ) ).map( ( { id } ) => id ) ).toEqual( [
			'editor-save',
		] );
	} );

	/**
	 * Opens the page template with both its parts' menus in hand, and changes the
	 * template and the footer.
	 *
	 * @param {Object} fixtures        The test's fixtures.
	 * @param {Object} fixtures.admin  The admin helper.
	 * @param {Object} fixtures.editor The editor helper.
	 * @param {Object} fixtures.page   The page.
	 */
	async function changePageAndFooter( { admin, editor, page } ) {
		await openInSiteEditor(
			{ admin, page },
			'wp_template',
			'simple-theme//page'
		);
		await page.waitForFunction( () => {
			const { getBlocksByName, getBlockAttributes } =
				window.wp.data.select( 'core/block-editor' );
			const menus = getBlocksByName( 'core/navigation' );

			return (
				menus.length === 2 &&
				menus.every( ( id ) => getBlockAttributes( id ).ref )
			);
		} );
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: { content: 'Added to the page template' },
		} );
		await page.evaluate( () =>
			window.wp.data
				.dispatch( 'core' )
				.editEntityRecord(
					'postType',
					'wp_template_part',
					'simple-theme//footer',
					{
						content:
							'<!-- wp:paragraph -->\n<p>Footer, changed here</p>\n<!-- /wp:paragraph -->',
					}
				)
		);
	}

	for ( const [ second, goesThrough ] of [
		[ 'refused again', false ],
		[ 'going through', true ],
	] ) {
		test( `says each of two reasons, the editor’s second save of its template ${ second }`, async ( {
			admin,
			browserErrors,
			editor,
			page,
		} ) => {
			await changePageAndFooter( { admin, editor, page } );

			let pageSaves = 0;
			await page.route(
				( url ) =>
					/\/(templates\/simple-theme\/\/page|template-parts\/simple-theme\/\/footer)(\?|$)/.test(
						decodeURIComponent( url.pathname + url.search )
					),
				async ( route ) => {
					if ( ! isSave( route ) ) {
						return route.fallback();
					}
					if ( route.request().url().includes( 'footer' ) ) {
						await new Promise( ( resolve ) =>
							setTimeout( resolve, 400 )
						);
						return refuse(
							'The footer was refused for one reason.'
						)( route );
					}
					pageSaves++;
					if ( pageSaves === 1 || ! goesThrough ) {
						return refuse(
							'The page template was refused for another.'
						)( route );
					}
					await new Promise( ( resolve ) =>
						setTimeout( resolve, 1200 )
					);
					return route.fallback();
				}
			);
			await saveInSiteEditor( page );

			await expect(
				notice( page, 'The footer was refused for one reason.' )
			).toBeVisible();
			await settled( page );
			await expect.poll( () => pageSaves ).toBe( 2 );
			await expect(
				notice( page, 'The page template was refused for another.' )
			).toHaveCount( goesThrough ? 0 : 1 );
			await expect(
				notice( page, 'The footer was refused for one reason.' )
			).toHaveCount( 1 );
			expect( panelFailures( await failures( page ) ) ).toEqual( [] );
			await expect(
				page.getByText( /Updating failed|Saving failed/ )
			).toHaveCount( 0 );
			expect(
				browserErrors.filter( ( e ) => /Uncaught/.test( e ) )
			).toEqual( [] );
		} );
	}

	test( 'says why a part waiting for a menu it shows that failed was not saved, writes the template that shows none, and leaves WordPress’s word of the menu', async ( {
		admin,
		browserErrors,
		editor,
		page,
		site,
	} ) => {
		await changePageAndFooter( { admin, editor, page } );
		const ref = await page.evaluate( () => {
			const { select } = window.wp.data;
			const [ navigation ] =
				select( 'core/block-editor' ).getBlocksByName(
					'core/navigation'
				);

			return select( 'core/block-editor' ).getBlockAttributes(
				navigation
			).ref;
		} );
		await page.waitForFunction(
			( id ) =>
				!! window.wp.data
					.select( 'core' )
					.getEntityRecord( 'postType', 'wp_navigation', id ),
			ref
		);
		await page.evaluate(
			( id ) =>
				window.wp.data
					.dispatch( 'core' )
					.editEntityRecord( 'postType', 'wp_navigation', id, {
						content:
							'<!-- wp:navigation-link {"label":"Shop","url":"/shop/","kind":"custom"} /-->',
					} ),
			ref
		);
		const footer = await site.themeFile( 'parts/footer.html' );

		// The menu answers late, and fails: the template and the part wait for it, and
		// only the part shows it.
		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					`/wp/v2/navigation/${ ref }`
				),
			async ( route ) => {
				if ( ! isSave( route ) ) {
					return route.fallback();
				}
				await new Promise( ( resolve ) => setTimeout( resolve, 800 ) );
				return fail( 'The menu could not be saved.' )( route );
			}
		);
		await saveInSiteEditor( page );

		await expect(
			notice( page, /a menu saved with it could not be saved/ )
		).toBeVisible();
		await settled( page );
		await expect(
			notice( page, /a menu saved with it could not be saved/ )
		).toHaveCount( 1 );
		// On 7.2 the Save panel's snackbar carries the first failure's words, and
		// those of the menu's are the ones the refusals don't say.
		expect(
			panelFailures( await failures( page ) ).map(
				( { content } ) => content
			)
		).toEqual( [
			site.isWordPress( '>= 7.2' )
				? 'The menu could not be saved.'
				: 'Saving failed.',
		] );
		expect( await site.themeFile( 'parts/footer.html' ) ).toBe( footer );
		expect( await site.themeFile( PAGE_FILE ) ).toContain(
			'Added to the page template'
		);
		expect( browserErrors.filter( ( e ) => /Uncaught/.test( e ) ) ).toEqual(
			[]
		);
	} );

	test( 'refuses the editor’s second save of a part whose menu failed in the same Save', async ( {
		admin,
		browserErrors,
		editor,
		page,
		site,
	} ) => {
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		const menu = await menuOfFirstNavigation( page );
		await page.evaluate(
			( id ) =>
				window.wp.data
					.dispatch( 'core' )
					.editEntityRecord( 'postType', 'wp_navigation', id, {
						content:
							'<!-- wp:navigation-link {"label":"Shop","url":"/shop/","kind":"custom"} /-->',
					} ),
			menu
		);
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.first()
			.fill( 'Header, changed here' );
		const header = await site.themeFile( HEADER_FILE );

		// The panel's save of the part waits for the menu, which fails; the editor's
		// own save of the part comes after, when no menu is saving any more.
		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					`/wp/v2/navigation/${ menu }`
				),
			async ( route ) => {
				if ( ! isSave( route ) ) {
					return route.fallback();
				}
				await new Promise( ( resolve ) => setTimeout( resolve, 800 ) );
				return fail( 'The menu could not be saved.' )( route );
			}
		);
		await saveInSiteEditor( page );

		await expect(
			notice( page, /a menu saved with it could not be saved/ )
		).toBeVisible();
		await settled( page );
		await page.waitForTimeout( 1000 );
		expect( await site.themeFile( HEADER_FILE ) ).toBe( header );
		await expect(
			notice( page, /a menu saved with it could not be saved/ )
		).toHaveCount( 1 );
		await expect( snackbar( page, 'Saved to theme' ) ).toHaveCount( 0 );
		const said = await failures( page );
		expect( said.map( ( { id } ) => id ) ).not.toContain( 'editor-save' );
		expect(
			panelFailures( said ).map( ( { content } ) => content )
		).toEqual( [
			site.isWordPress( '>= 7.2' )
				? 'The menu could not be saved.'
				: 'Saving failed.',
		] );
		expect( browserErrors.filter( ( e ) => /Uncaught/.test( e ) ) ).toEqual(
			[]
		);
	} );

	test( 'leaves WordPress’s word of a page that failed beside a part that was refused', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const { id } = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/pages',
			data: { title: 'A page', status: 'publish' },
		} );
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.first()
			.fill( 'Mine once' );
		await page.evaluate( async ( pageId ) => {
			await window.wp.data
				.resolveSelect( 'core' )
				.getEntityRecord( 'postType', 'page', pageId );
			window.wp.data
				.dispatch( 'core' )
				.editEntityRecord( 'postType', 'page', pageId, {
					title: 'A page, renamed',
				} );
		}, id );

		// The page's failure has no words, so the Save panel's snackbar on 7.2
		// carries the part's.
		await page.route(
			( url ) =>
				/\/wp\/v2\/(pages\/\d+|template-parts\/simple-theme\/\/header)/.test(
					decodeURIComponent( url.toString() )
				),
			( route ) => {
				if ( ! isSave( route ) ) {
					return route.fallback();
				}
				return route.request().url().includes( '/pages/' )
					? fail()( route )
					: refuse( 'The header was refused.' )( route );
			}
		);
		await saveInSiteEditor( page );

		await expect( notice( page, 'The header was refused.' ) ).toBeVisible();
		await settled( page );
		// The refusal is said once, and WordPress's notice says that something else
		// failed in its own words, not the refusal's again.
		await expect
			.poll( async () =>
				panelFailures( await failures( page ) ).map(
					( { content } ) => content
				)
			)
			.toEqual( [ 'Saving failed.' ] );
		expect(
			( await failures( page ) ).filter( ( { content } ) =>
				content.includes( 'The header was refused.' )
			)
		).toHaveLength( 1 );
	} );

	test( 'says a refusal of styles and of a part beside each other', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await editStyles( page );
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.first()
			.fill( 'Mine once' );
		await site.writeThemeFile(
			HEADER_FILE,
			( await site.themeFile( HEADER_FILE ) ) +
				'\n<!-- wp:site-tagline /-->\n'
		);
		await refuseStylesAsChanged( page );
		await saveInSiteEditor( page );

		await expect(
			notice(
				page,
				'The theme’s styles changed since this page read them.'
			)
		).toBeVisible();
		await expect(
			notice(
				page,
				/parts\/header\.html changed after this editor read it/
			)
		).toBeVisible();
		await settled( page );
		await expect( noticeButton( page, 'Reload' ) ).toHaveCount( 1 );
		await expect( noticeButton( page, 'Save anyway' ) ).toHaveCount( 1 );
		expect( panelFailures( await failures( page ) ) ).toEqual( [] );
		await expect(
			page.getByText( /Updating failed|Saving failed/ )
		).toHaveCount( 0 );

		// Save anyway is not a new Save: the styles are still unsaved, and their
		// refusal still stands.
		await noticeButton( page, 'Save anyway' ).click();
		await expect
			.poll( () => site.themeFile( HEADER_FILE ) )
			.toContain( 'Mine once' );
		await expect(
			snackbar( page, 'Saved to theme · parts/header.html' )
		).toBeVisible();
		await settled( page );
		await page.waitForTimeout( 1000 );
		await expect( noticeButton( page, 'Save anyway' ) ).toHaveCount( 0 );
		await expect(
			notice(
				page,
				'The theme’s styles changed since this page read them.'
			)
		).toBeVisible();
		await expect( noticeButton( page, 'Reload' ) ).toHaveCount( 1 );
	} );

	test( 'keeps a refusal of styles through the save that follows their Save’s menu', async ( {
		admin,
		page,
		site,
	} ) => {
		await openInSiteEditor(
			{ admin, page },
			'wp_template',
			'simple-theme//page'
		);
		await page.waitForFunction(
			() =>
				window.wp.data
					.select( 'core/block-editor' )
					.getBlocksByName( 'core/navigation' ).length === 2
		);
		await addMenuLink( page, 'Shop' );
		await editStyles( page );
		await refuseStylesAsChanged( page );
		await saveInSiteEditor( page );

		await expect(
			notice(
				page,
				'The theme’s styles changed since this page read them.'
			)
		).toBeVisible();
		// The parts that show the menu are written after the Save, by the save that
		// follows it, which nobody started.
		const link =
			'<!-- wp:navigation-link {"label":"Shop","url":"/shop/","kind":"custom"} /-->';
		for ( const file of [ HEADER_FILE, 'parts/footer.html' ] ) {
			await expect
				.poll( () => site.themeFile( file ), { message: file } )
				.toContain( link );
		}
		await settled( page );
		await page.waitForTimeout( 1500 );
		await expect(
			notice(
				page,
				'The theme’s styles changed since this page read them.'
			)
		).toBeVisible();
		await expect( noticeButton( page, 'Reload' ) ).toHaveCount( 1 );
	} );

	test( 'takes down a refusal of styles that a Save leaves out, and says it again when they are saved', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await editStyles( page );
		const paragraph = editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.first();
		await paragraph.fill( 'Mine once' );
		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					'/wp/v2/global-styles/'
				),
			( route ) =>
				isSave( route )
					? refuse( 'The styles were refused.' )( route )
					: route.fallback()
		);
		await saveInSiteEditor( page );
		await expect(
			notice( page, 'The styles were refused.' )
		).toBeVisible();
		await expect
			.poll( () => site.themeFile( HEADER_FILE ) )
			.toContain( 'Mine once' );
		await settled( page );

		// The person leaves the styles out of the next Save.
		await paragraph.fill( 'Mine twice' );
		await saveOnly( page, /Header/ );
		await expect
			.poll( () => site.themeFile( HEADER_FILE ) )
			.toContain( 'Mine twice' );
		// The Save panel's own notice says the Save went through.
		await expect
			.poll( () =>
				page.evaluate(
					() =>
						window.wp.data
							.select( 'core/notices' )
							.getNotices()
							.find(
								( { id, status } ) =>
									id === 'site-editor-save-success' &&
									status === 'success'
							)?.content
				)
			)
			.toMatch( /Saved to theme · parts\/header\.html/ );
		await settled( page );
		await page.waitForTimeout( 1000 );
		await expect( notice( page, 'The styles were refused.' ) ).toHaveCount(
			0
		);
		expect( panelFailures( await failures( page ) ) ).toEqual( [] );
		expect(
			await page.evaluate( () => {
				const { select } = window.wp.data;

				return select( 'core' ).hasEditsForEntityRecord(
					'root',
					'globalStyles',
					select( 'core' ).__experimentalGetCurrentGlobalStylesId()
				);
			} )
		).toBe( true );

		// Saved again, they are refused again, and that is said again.
		await saveInSiteEditor( page );
		await expect(
			notice( page, 'The styles were refused.' )
		).toBeVisible();
	} );

	test( 'takes down a refusal of a part that a Save leaves out', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		const refused =
			'Nothing was saved, because the header holds what belongs to this site.';
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.first()
			.fill( 'Header, refused' );
		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					`/template-parts/${ HEADER }`
				),
			( route ) =>
				isSave( route ) ? refuse( refused )( route ) : route.fallback()
		);
		await saveInSiteEditor( page );
		await expect( notice( page, refused ) ).toBeVisible();
		await settled( page );

		// The styles are changed, and saved alone: the header is left out.
		await editStyles( page );
		await saveOnly( page, /Styles/ );
		await expect
			.poll( () => site.themeFile( 'theme.json' ) )
			.toContain( '#123456' );
		await expect(
			snackbar( page, 'Saved to theme · theme.json' )
		).toBeVisible();
		await settled( page );
		await page.waitForTimeout( 1000 );
		await expect( notice( page, refused ) ).toHaveCount( 0 );
		expect( await failures( page ) ).toEqual( [] );
		expect(
			await page.evaluate(
				( id ) =>
					window.wp.data
						.select( 'core' )
						.hasEditsForEntityRecord(
							'postType',
							'wp_template_part',
							id
						),
				HEADER
			)
		).toBe( true );
	} );

	test( 'keeps a refusal of a part that a Save of menus alone leaves out, after a save no notice ended, and names none of that save’s files', async ( {
		admin,
		editor,
		page,
	} ) => {
		const refused =
			'Nothing was saved, because the header holds what belongs to this site.';
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		const menu = await menuOfFirstNavigation( page );
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.first()
			.fill( 'Header, refused' );
		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					`/template-parts/${ HEADER }`
				),
			( route ) =>
				isSave( route ) ? refuse( refused )( route ) : route.fallback()
		);
		await saveInSiteEditor( page );
		await expect( notice( page, refused ) ).toBeVisible();
		await settled( page );

		// The footer is saved as WordPress's own Rename and Reset save a part: with no
		// notice of WordPress's to end that save.
		const saved = await page.evaluate( async () => {
			try {
				await window.wp.data
					.dispatch( 'core' )
					.saveEntityRecord(
						'postType',
						'wp_template_part',
						{ id: 'simple-theme//footer' },
						{ throwOnError: true }
					);
				return true;
			} catch {
				return false;
			}
		} );
		expect( saved ).toBe( true );
		await settled( page );

		// The menu is changed, and saved alone: the header is left out.
		await page.evaluate(
			( [ id, content ] ) =>
				window.wp.data
					.dispatch( 'core' )
					.editEntityRecord( 'postType', 'wp_navigation', id, {
						content,
					} ),
			[
				menu,
				'<!-- wp:navigation-link {"label":"Shop","url":"/shop/","kind":"custom"} /-->',
			]
		);
		await saveOnly( page, /^(?!.*Header)/ );
		await expect( snackbar( page, 'Site updated.' ) ).toBeVisible();
		await settled( page );
		await page.waitForTimeout( 1500 );

		await expect( notice( page, refused ) ).toBeVisible();
		await expect( snackbar( page, /parts\/footer\.html/ ) ).toHaveCount(
			0
		);
		expect(
			await page.evaluate(
				( id ) =>
					window.wp.data
						.select( 'core' )
						.hasEditsForEntityRecord(
							'postType',
							'wp_template_part',
							id
						),
				HEADER
			)
		).toBe( true );
	} );

	test( 'keeps a refusal of a part through a font installed from the Font Library', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		const refused =
			'Nothing was saved, because the header holds what belongs to this site.';
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.first()
			.fill( 'Header, refused' );
		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					`/template-parts/${ HEADER }`
				),
			( route ) =>
				isSave( route ) ? refuse( refused )( route ) : route.fallback()
		);
		await saveInSiteEditor( page );
		await expect( notice( page, refused ) ).toBeVisible();
		await settled( page );

		// The Font Library is opened in the same page: on 7.2 from the Site Editor's
		// navigation, and from the editor's Styles sidebar before it.
		if ( site.isWordPress( '>= 7.2' ) ) {
			await page
				.getByRole( 'link', { name: 'Open Navigation' } )
				.or( page.getByRole( 'button', { name: 'Open Navigation' } ) )
				.first()
				.click();
			const navigation = page.getByRole( 'region', {
				name: 'Navigation',
			} );
			await navigation.getByRole( 'button', { name: 'Back' } ).click();
			await navigation
				.getByRole( 'button', { name: 'Styles', exact: true } )
				.click();
		} else {
			await page
				.getByRole( 'region', { name: 'Editor top bar' } )
				.getByRole( 'button', { name: 'Styles', exact: true } )
				.click();
		}
		await page
			.getByRole( 'button', { name: 'Typography', exact: true } )
			.click();
		await page
			.getByRole( 'button', { name: /^(Manage|Add) fonts$/ } )
			.click();
		const library = page.getByRole( 'dialog', { name: 'Fonts' } );
		await library.getByRole( 'tab', { name: 'Upload' } ).click();
		await library
			.locator( 'input[type="file"]' )
			.setInputFiles( join( FONTS, 'pb-test-regular.woff2' ) );
		await expect(
			library.getByText( 'Fonts were installed successfully.' )
		).toBeVisible();
		await settled( page );
		await page.keyboard.press( 'Escape' );
		await expect( library ).toBeHidden();
		await page.waitForTimeout( 1000 );

		expect(
			( await failures( page ) ).map( ( { content } ) => content )
		).toEqual( [ refused ] );
		expect(
			await page.evaluate(
				( id ) =>
					window.wp.data
						.select( 'core' )
						.hasEditsForEntityRecord(
							'postType',
							'wp_template_part',
							id
						),
				HEADER
			)
		).toBe( true );
	} );

	test( 'says a refusal whose words carry an HTML entity as they read', async ( {
		admin,
		editor,
		page,
	} ) => {
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.first()
			.fill( 'Header, refused' );
		// The server builds its words from a title, whose entities stay encoded.
		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					`/template-parts/${ HEADER }`
				),
			( route ) =>
				isSave( route )
					? refuse(
							'Nothing was saved, because it places the synced pattern “Tom &amp; Jerry”, which is stored on this site.'
					  )( route )
					: route.fallback()
		);
		await saveInSiteEditor( page );

		const words =
			'Nothing was saved, because it places the synced pattern “Tom & Jerry”, which is stored on this site.';
		await expect( notice( page, words ) ).toBeVisible();
		await settled( page );
		await page.waitForTimeout( 1000 );
		await expect( notice( page, words ) ).toHaveCount( 1 );
		await expect( notice( page, /&amp;/ ) ).toHaveCount( 0 );
		expect( panelFailures( await failures( page ) ) ).toEqual( [] );
	} );

	test( 'says nothing failed of a Save whose template went through on its second save', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		await changePageAndFooter( { admin, editor, page } );

		// The template's first save is refused and its second goes through, both
		// before the footer's answer, which ends the Save.
		let pageSaves = 0;
		await page.route(
			( url ) =>
				/\/(templates\/simple-theme\/\/page|template-parts\/simple-theme\/\/footer)(\?|$)/.test(
					decodeURIComponent( url.pathname + url.search )
				),
			async ( route ) => {
				if ( ! isSave( route ) ) {
					return route.fallback();
				}
				if ( route.request().url().includes( 'footer' ) ) {
					await new Promise( ( resolve ) =>
						setTimeout( resolve, 3000 )
					);
					return route.fallback();
				}
				pageSaves++;
				return pageSaves === 1
					? refuse( 'The page template was refused, once.' )( route )
					: route.fallback();
			}
		);
		await saveInSiteEditor( page );

		await expect
			.poll( () => site.themeFile( 'parts/footer.html' ) )
			.toContain( 'Footer, changed here' );
		await settled( page );
		await page.waitForTimeout( 1500 );
		expect( pageSaves ).toBe( 2 );
		expect( await site.themeFile( PAGE_FILE ) ).toContain(
			'Added to the page template'
		);
		expect( await failures( page ) ).toEqual( [] );
	} );
} );

test.describe( 'A menu saved in the same Save as a part that shows it', () => {
	const link =
		'<!-- wp:navigation-link {"label":"Shop","url":"/shop/","kind":"custom"} /-->';

	/**
	 * Opens the header, changes it and the menu it shows, and has WordPress read that
	 * menu again, slowly: the menu's save waits for the read to end before it starts.
	 *
	 * @param {Object}   fixtures        The test's fixtures.
	 * @param {Object}   fixtures.admin  The admin helper.
	 * @param {Object}   fixtures.editor The editor helper.
	 * @param {Object}   fixtures.page   The page.
	 * @param {Function} answer          Answers the menu's save.
	 * @return {Promise<number>} The menu's ID.
	 */
	async function menuSavedAfterARead( { admin, editor, page }, answer ) {
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		const menu = await menuOfFirstNavigation( page );
		await page.evaluate(
			( [ id, content ] ) =>
				window.wp.data
					.dispatch( 'core' )
					.editEntityRecord( 'postType', 'wp_navigation', id, {
						content,
					} ),
			[ menu, link ]
		);
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.first()
			.fill( 'Header, beside its menu' );

		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					`/wp/v2/navigation/${ menu }`
				),
			async ( route ) => {
				if ( ! isSave( route ) ) {
					await new Promise( ( resolve ) =>
						setTimeout( resolve, 600 )
					);
					return route.fallback();
				}
				await new Promise( ( resolve ) => setTimeout( resolve, 300 ) );
				return answer( route );
			}
		);
		// A resolver holds the menu's lock while it reads it.
		await page.evaluate( ( id ) => {
			const { dispatch, resolveSelect } = window.wp.data;
			dispatch( 'core' ).invalidateResolution( 'getEntityRecord', [
				'postType',
				'wp_navigation',
				id,
			] );
			resolveSelect( 'core' ).getEntityRecord(
				'postType',
				'wp_navigation',
				id
			);
		}, menu );

		return menu;
	}

	test( 'is in the part’s file, though the menu’s save started after the part’s', async ( {
		admin,
		browserErrors,
		editor,
		page,
		site,
	} ) => {
		await menuSavedAfterARead( { admin, editor, page }, ( route ) =>
			route.fallback()
		);
		await saveInSiteEditor( page );

		await expect(
			snackbar( page, 'Saved to theme · parts/header.html' )
		).toBeVisible();
		await settled( page );
		const header = await site.themeFile( HEADER_FILE );
		expect( header ).toContain( 'Header, beside its menu' );
		expect( header ).toContain( link );
		expect( await failures( page ) ).toEqual( [] );
		expect( browserErrors.filter( ( e ) => /Uncaught/.test( e ) ) ).toEqual(
			[]
		);
	} );

	test( 'that failed after the part’s save started, leaves the part unwritten and says so', async ( {
		admin,
		browserErrors,
		editor,
		page,
		site,
	} ) => {
		const header = await site.themeFile( HEADER_FILE );
		await menuSavedAfterARead(
			{ admin, editor, page },
			fail( 'The menu could not be saved.' )
		);
		await saveInSiteEditor( page );

		await expect(
			notice( page, /a menu saved with it could not be saved/ )
		).toBeVisible();
		await settled( page );
		await page.waitForTimeout( 1000 );
		expect( await site.themeFile( HEADER_FILE ) ).toBe( header );
		await expect(
			notice( page, /a menu saved with it could not be saved/ )
		).toHaveCount( 1 );
		await expect( snackbar( page, 'Saved to theme' ) ).toHaveCount( 0 );
		expect(
			panelFailures( await failures( page ) ).map(
				( { content } ) => content
			)
		).toEqual( [
			site.isWordPress( '>= 7.2' )
				? 'The menu could not be saved.'
				: 'Saving failed.',
		] );
		expect(
			await page.evaluate(
				( id ) =>
					window.wp.data
						.select( 'core' )
						.hasEditsForEntityRecord(
							'postType',
							'wp_template_part',
							id
						),
				HEADER
			)
		).toBe( true );
		expect( browserErrors.filter( ( e ) => /Uncaught/.test( e ) ) ).toEqual(
			[]
		);
	} );

	test( 'that failed, while another menu of the Save took longer than the part waits, leaves the part unwritten and says so at once', async ( {
		admin,
		browserErrors,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		test.setTimeout( 120000 );
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		const menu = await menuOfFirstNavigation( page );
		const other = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/navigation',
			data: { title: 'Slow menu', status: 'publish', content: '' },
		} );
		await page.evaluate(
			async ( [ id, otherId, content ] ) => {
				const { dispatch, resolveSelect } = window.wp.data;
				await resolveSelect( 'core' ).getEntityRecord(
					'postType',
					'wp_navigation',
					otherId
				);
				dispatch( 'core' ).editEntityRecord(
					'postType',
					'wp_navigation',
					id,
					{ content }
				);
				dispatch( 'core' ).editEntityRecord(
					'postType',
					'wp_navigation',
					otherId,
					{ title: 'Slow menu, renamed' }
				);
			},
			[ menu, other.id, link ]
		);
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.first()
			.fill( 'Header, beside two menus' );
		const header = await site.themeFile( HEADER_FILE );

		// The part's menu fails at once. The other menu, which the part does not show,
		// answers after the part has stopped waiting for menus.
		await page.route(
			( url ) => isOfMenu( url, menu ),
			( route ) =>
				isSave( route )
					? fail( 'The menu could not be saved.' )( route )
					: route.fallback()
		);
		await page.route(
			( url ) => isOfMenu( url, other.id ),
			async ( route ) => {
				if ( isSave( route ) ) {
					await new Promise( ( resolve ) =>
						setTimeout( resolve, 22000 )
					);
				}
				return route.fallback();
			}
		);
		await saveInSiteEditor( page );

		await expect(
			notice( page, /a menu saved with it could not be saved/ )
		).toBeVisible( { timeout: 10000 } );
		await settled( page, 60000 );
		await page.waitForTimeout( 1000 );
		expect( await site.themeFile( HEADER_FILE ) ).toBe( header );
		await expect(
			notice( page, /a menu saved with it could not be saved/ )
		).toHaveCount( 1 );
		await expect( snackbar( page, 'Saved to theme' ) ).toHaveCount( 0 );
		expect(
			await page.evaluate(
				( id ) =>
					window.wp.data
						.select( 'core' )
						.hasEditsForEntityRecord(
							'postType',
							'wp_template_part',
							id
						),
				HEADER
			)
		).toBe( true );
		expect( browserErrors.filter( ( e ) => /Uncaught/.test( e ) ) ).toEqual(
			[]
		);
	} );

	test( 'whose read outlasts the part’s wait, leaves the part unwritten, and that is still said once the menu is saved', async ( {
		admin,
		browserErrors,
		editor,
		page,
		site,
	} ) => {
		test.setTimeout( 120000 );
		const loading = /a menu it shows was still loading/;
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		const menu = await menuOfFirstNavigation( page );
		await page.evaluate(
			( [ id, content ] ) =>
				window.wp.data
					.dispatch( 'core' )
					.editEntityRecord( 'postType', 'wp_navigation', id, {
						content,
					} ),
			[ menu, link ]
		);
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.first()
			.fill( 'Header, beside a slow read' );
		const header = await site.themeFile( HEADER_FILE );

		// The menu's save waits for the read, which ends after the part has stopped
		// waiting for it.
		await page.route(
			( url ) => isOfMenu( url, menu ),
			async ( route ) => {
				if ( ! isSave( route ) ) {
					await new Promise( ( resolve ) =>
						setTimeout( resolve, 25000 )
					);
				}
				return route.fallback();
			}
		);
		await page.evaluate( ( id ) => {
			const { dispatch, resolveSelect } = window.wp.data;
			dispatch( 'core' ).invalidateResolution( 'getEntityRecord', [
				'postType',
				'wp_navigation',
				id,
			] );
			resolveSelect( 'core' ).getEntityRecord(
				'postType',
				'wp_navigation',
				id
			);
		}, menu );
		await saveInSiteEditor( page );

		await expect( notice( page, loading ) ).toBeVisible( {
			timeout: 40000,
		} );
		await expect
			.poll(
				() =>
					page.evaluate(
						( id ) =>
							window.wp.data
								.select( 'core' )
								.hasEditsForEntityRecord(
									'postType',
									'wp_navigation',
									id
								),
						menu
					),
				{ timeout: 30000 }
			)
			.toBe( false );
		await settled( page, 30000 );
		await page.waitForTimeout( 1500 );
		expect( await site.themeFile( HEADER_FILE ) ).toBe( header );
		await expect( notice( page, loading ) ).toHaveCount( 1 );
		expect( panelFailures( await failures( page ) ) ).toEqual( [] );
		expect(
			await page.evaluate(
				( id ) =>
					window.wp.data
						.select( 'core' )
						.hasEditsForEntityRecord(
							'postType',
							'wp_template_part',
							id
						),
				HEADER
			)
		).toBe( true );
		expect( browserErrors.filter( ( e ) => /Uncaught/.test( e ) ) ).toEqual(
			[]
		);
	} );
} );

test.describe( 'A menu that failed to save', () => {
	test( 'outside any Save, as a menu made from a Navigation block, refuses nothing of the next Save', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		await page.route(
			( url ) =>
				/\/wp\/v2\/navigation(\?|$)/.test(
					decodeURIComponent( url.pathname + url.search )
				),
			( route ) =>
				route.request().method() === 'POST'
					? fail( 'Could not create the menu.' )( route )
					: route.fallback()
		);
		// As the Navigation block does when "Create new menu" is chosen.
		const made = await page.evaluate( async () => {
			try {
				await window.wp.data.dispatch( 'core' ).saveEntityRecord(
					'postType',
					'wp_navigation',
					{
						title: 'Another menu',
						status: 'publish',
						content: '',
					},
					{ throwOnError: true }
				);
				return true;
			} catch {
				return false;
			}
		} );
		expect( made ).toBe( false );
		await settled( page );
		await page.unrouteAll( { behavior: 'ignoreErrors' } );

		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.first()
			.fill( 'Header, after the menu failed' );
		await saveInSiteEditor( page );

		await expect(
			snackbar( page, 'Saved to theme · parts/header.html' )
		).toBeVisible();
		expect( await site.themeFile( HEADER_FILE ) ).toContain(
			'Header, after the menu failed'
		);
		await expect( notice( page, /menu saved with it/ ) ).toHaveCount( 0 );
	} );

	test( 'outside any Save, as a menu renamed, refuses nothing of the next Save that saves it', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		const menu = await menuOfFirstNavigation( page );
		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					`/wp/v2/navigation/${ menu }`
				),
			( route ) =>
				isSave( route )
					? fail( 'The menu could not be renamed.' )( route )
					: route.fallback()
		);
		// As Design → Navigation renames a menu.
		await page.evaluate( async ( id ) => {
			const { dispatch } = window.wp.data;
			dispatch( 'core' ).editEntityRecord(
				'postType',
				'wp_navigation',
				id,
				{
					title: 'Renamed',
				}
			);
			try {
				await dispatch( 'core' ).saveEditedEntityRecord(
					'postType',
					'wp_navigation',
					id,
					{ throwOnError: true }
				);
			} catch {}
		}, menu );
		await settled( page );
		await page.unrouteAll( { behavior: 'ignoreErrors' } );

		// The menu is still renamed, and goes with the part this time.
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.first()
			.fill( 'Header, after the rename failed' );
		await saveInSiteEditor( page );

		await expect(
			snackbar( page, 'Saved to theme · parts/header.html' )
		).toBeVisible();
		expect( await site.themeFile( HEADER_FILE ) ).toContain(
			'Header, after the rename failed'
		);
		await settled( page );
		await expect( notice( page, /menu saved with it/ ) ).toHaveCount( 0 );
	} );

	test( 'outside any Save, as a menu renamed, is not said again beside a refusal of the next Save that leaves it out', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		const refused =
			'Nothing was saved, because the header holds what belongs to this site.';
		await openInSiteEditor( { admin, page }, 'wp_template_part', HEADER );
		const menu = await menuOfFirstNavigation( page );
		await page.route(
			( url ) => isOfMenu( url, menu ),
			( route ) =>
				isSave( route )
					? fail( 'The menu could not be renamed.' )( route )
					: route.fallback()
		);
		// As Design → Navigation renames a menu: WordPress raises no notice of it.
		await page.evaluate( async ( id ) => {
			const { dispatch } = window.wp.data;
			dispatch( 'core' ).editEntityRecord(
				'postType',
				'wp_navigation',
				id,
				{
					title: 'Renamed',
				}
			);
			try {
				await dispatch( 'core' ).saveEditedEntityRecord(
					'postType',
					'wp_navigation',
					id,
					{ throwOnError: true }
				);
			} catch {}
		}, menu );
		await settled( page );
		expect( await failures( page ) ).toEqual( [] );

		// The header is refused, and the menu, still renamed, is left out.
		const before = await site.themeFile( HEADER_FILE );
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.first()
			.fill( 'Header, refused after the rename failed' );
		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					`/template-parts/${ HEADER }`
				),
			( route ) =>
				isSave( route ) ? refuse( refused )( route ) : route.fallback()
		);
		await saveOnly( page, /Header/ );

		await expect( notice( page, refused ) ).toBeVisible();
		await settled( page );
		await page.waitForTimeout( 1500 );
		expect(
			( await failures( page ) ).map( ( { content } ) => content )
		).toEqual( [ refused ] );
		expect( await site.themeFile( HEADER_FILE ) ).toBe( before );
	} );

	test( 'beside the menu the parts show, leaves the parts to be written with theirs', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		const other = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/navigation',
			data: {
				title: 'Other menu',
				status: 'publish',
				content:
					'<!-- wp:navigation-link {"label":"Old","url":"/old/","kind":"custom"} /-->',
			},
		} );
		// Newer, so it is the menu a block that names none shows.
		await new Promise( ( resolve ) => setTimeout( resolve, 1100 ) );
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/navigation',
			data: {
				title: 'Main menu',
				status: 'publish',
				content:
					'<!-- wp:navigation-link {"label":"Home","url":"/","kind":"custom"} /-->',
			},
		} );

		await openInSiteEditor(
			{ admin, page },
			'wp_template',
			'simple-theme//page'
		);
		await page.waitForFunction(
			() =>
				window.wp.data
					.select( 'core/block-editor' )
					.getBlocksByName( 'core/navigation' ).length === 2
		);
		await addMenuLink( page, 'Shop' );
		await page.evaluate( async ( id ) => {
			const { resolveSelect, dispatch } = window.wp.data;
			await resolveSelect( 'core' ).getEntityRecord(
				'postType',
				'wp_navigation',
				id
			);
			dispatch( 'core' ).editEntityRecord(
				'postType',
				'wp_navigation',
				id,
				{
					title: 'Other menu, renamed',
				}
			);
		}, other.id );
		await page.route(
			( url ) =>
				decodeURIComponent( url.toString() ).includes(
					`/wp/v2/navigation/${ other.id }`
				),
			( route ) =>
				isSave( route )
					? fail( 'The other menu could not be saved.' )( route )
					: route.fallback()
		);
		await saveInSiteEditor( page );

		const link =
			'<!-- wp:navigation-link {"label":"Shop","url":"/shop/","kind":"custom"} /-->';
		for ( const file of [ HEADER_FILE, 'parts/footer.html' ] ) {
			await expect
				.poll( () => site.themeFile( file ), { message: file } )
				.toContain( link );
		}
		await settled( page );
		await page.waitForTimeout( 1500 );
		await expect( notice( page, /menu saved with it/ ) ).toHaveCount( 0 );
		expect(
			panelFailures( await failures( page ) ).map(
				( { content } ) => content
			)
		).toEqual( [
			site.isWordPress( '>= 7.2' )
				? 'The other menu could not be saved.'
				: 'Saving failed.',
		] );
	} );
} );

test.describe( 'A pattern that is one block bound to a source', () => {
	test( 'keeps its reference, whatever the pattern is titled', async ( {
		admin,
		page,
		site,
	} ) => {
		await site.writeThemeFile(
			'patterns/event-date.php',
			'<?php\n/**\n * Title: Event date\n * Slug: simple-theme/event-date\n * Description: The event’s date.\n * Inserter: no\n */\n?>\n<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"core/post-meta","args":{"key":"event_date"}}}}} -->\n<p></p>\n<!-- /wp:paragraph -->\n'
		);
		const reference =
			'<!-- wp:pattern {"slug":"simple-theme/event-date"} /-->';
		await site.writeThemeFile( 'parts/bound.html', reference + '\n' );

		await openInSiteEditor(
			{ admin, page },
			'wp_template_part',
			'simple-theme//bound'
		);
		await page.waitForFunction(
			() =>
				window.wp.data
					.select( 'core/block-editor' )
					.getBlocksByName( 'core/paragraph' ).length > 0
		);
		await page.evaluate( () => {
			const { dispatch, select } = window.wp.data;
			dispatch( 'core/block-editor' ).insertBlock(
				window.wp.blocks.createBlock( 'core/site-tagline' ),
				select( 'core/block-editor' ).getBlockCount(),
				'',
				false
			);
		} );
		await saveInSiteEditor( page );

		await expect(
			snackbar( page, 'Saved to theme · parts/bound.html' )
		).toBeVisible();
		expect( await site.themeFile( 'parts/bound.html' ) ).toBe(
			reference + '\n\n<!-- wp:site-tagline /-->\n'
		);
	} );
} );

test.describe( 'A site with a classic menu and no block menu', () => {
	test( 'keeps the reference to a pattern whose Navigation block WordPress made a menu for', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		const classic = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/menus',
			data: { name: 'Classic' },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/menu-items',
			data: {
				title: 'About',
				url: 'https://example.org/about/',
				menus: classic.id,
				status: 'publish',
			},
		} );
		await site.writeThemeFile(
			'patterns/classic-header.php',
			'<?php\n/**\n * Title: Classic Header\n * Slug: simple-theme/classic-header\n * Inserter: no\n */\n?>\n<!-- wp:group {"layout":{"type":"flex","justifyContent":"space-between"}} -->\n<div class="wp-block-group"><!-- wp:site-title /-->\n\n<!-- wp:navigation /--></div>\n<!-- /wp:group -->\n'
		);
		const reference =
			'<!-- wp:pattern {"slug":"simple-theme/classic-header"} /-->';
		await site.writeThemeFile( 'parts/classic.html', reference + '\n' );

		await openInSiteEditor(
			{ admin, page },
			'wp_template_part',
			'simple-theme//classic'
		);
		// WordPress has made a block menu of the classic one, and the block shows it.
		await page.waitForFunction( () => {
			const { getBlocksByName, getBlockAttributes } =
				window.wp.data.select( 'core/block-editor' );
			const [ navigation ] = getBlocksByName( 'core/navigation' );

			return navigation && getBlockAttributes( navigation ).ref;
		} );
		expect( await site.posts( 'wp_navigation' ) ).toHaveLength( 1 );
		await page.evaluate( () => {
			const { dispatch, select } = window.wp.data;
			dispatch( 'core/block-editor' ).insertBlock(
				window.wp.blocks.createBlock( 'core/site-tagline' ),
				select( 'core/block-editor' ).getBlockCount(),
				'',
				false
			);
		} );
		await saveInSiteEditor( page );

		await expect(
			snackbar( page, 'Saved to theme · parts/classic.html' )
		).toBeVisible();
		expect( await site.themeFile( 'parts/classic.html' ) ).toBe(
			reference + '\n\n<!-- wp:site-tagline /-->\n'
		);
	} );
} );

/**
 * Edits a person makes inside the copy of a pattern, each by what it does in the editor
 * and by what the file has to show for it.
 */
const EDITS = {
	'the heading’s words, typed': {
		async edit( page, canvas ) {
			await canvas
				.getByRole( 'document', { name: /Block: Heading/ } )
				.click();
			await page.keyboard.press( 'ControlOrMeta+a' );
			await page.keyboard.type( 'Changed heading' );
		},
		kept: ( file ) =>
			file.includes( 'Changed heading' ) &&
			! file.includes( 'Original heading' ),
	},
	'a text colour': {
		block: [ 'core/paragraph', 'First paragraph' ],
		attributes: { style: { color: { text: '#ff0000' } } },
		kept: ( file ) => /#ff0000/i.test( file ),
	},
	'a button’s link': {
		block: [ 'core/button' ],
		attributes: { url: 'https://example.com/changed' },
		kept: ( file ) => file.includes( 'example.com/changed' ),
	},
	'one block deleted': {
		async edit( page ) {
			await page.evaluate( () => {
				const { select, dispatch } = window.wp.data;
				const store = select( 'core/block-editor' );
				dispatch( 'core/block-editor' ).removeBlock(
					store
						.getClientIdsWithDescendants()
						.find( ( id ) =>
							String(
								store.getBlockAttributes( id ).content ?? ''
							).includes( 'Last paragraph' )
						)
				);
			} );
		},
		kept: ( file ) =>
			! file.includes( 'Last paragraph' ) &&
			file.includes( 'Second paragraph' ),
	},
	'a space typed before a paragraph’s words': {
		async edit( page, canvas ) {
			await canvas.getByText( 'First paragraph text.' ).click();
			await page.keyboard.press( 'Home' );
			await page.keyboard.type( ' ' );
		},
		kept: ( file ) => /<p>(\s|&nbsp;)+First paragraph/.test( file ),
	},
	'a space typed after a paragraph’s words': {
		async edit( page, canvas ) {
			await canvas.getByText( 'First paragraph text.' ).click();
			await page.keyboard.press( 'End' );
			await page.keyboard.type( ' ' );
		},
		kept: ( file ) =>
			/First paragraph text\.(\s|&nbsp;)+<\/p>/.test( file ),
	},
	'an anchor on the Spacer': {
		block: [ 'core/spacer' ],
		attributes: { anchor: 'jump-here' },
		kept: ( file ) => file.includes( 'id="jump-here"' ),
	},
	'a class on the Spacer': {
		block: [ 'core/spacer' ],
		attributes: { className: 'is-mine' },
		kept: ( file ) => file.includes( 'is-mine' ),
	},
	'the Spacer’s height': {
		block: [ 'core/spacer' ],
		attributes: { height: '64px' },
		kept: ( file ) => file.includes( '64px' ),
	},
	'the heading’s level': {
		block: [ 'core/heading' ],
		attributes: { level: 3 },
		kept: ( file ) => file.includes( '<h3' ),
	},
	'an anchor on a paragraph': {
		block: [ 'core/paragraph', 'Second paragraph' ],
		attributes: { anchor: 'para-anchor' },
		kept: ( file ) => file.includes( 'id="para-anchor"' ),
	},
	'the group given a name': {
		block: [ 'core/group' ],
		attributes: { metadata: { name: 'My group' } },
		kept: ( file ) => file.includes( 'My group' ),
	},
	'the group’s own name taken off': {
		block: [ 'core/group' ],
		attributes: { metadata: {} },
		named: true,
		kept: ( file ) => ! file.includes( 'Hero' ),
	},
};

test.describe( 'An edit made inside the copy of a pattern', () => {
	test( 'is in the file, as blocks, every time', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		test.slow();
		const pattern = ( slug, name ) =>
			`<?php\n/**\n * Title: Edited Here\n * Slug: simple-theme/${ slug }\n * Inserter: no\n */\n?>\n<!-- wp:group {${ name }"layout":{"type":"constrained"}} -->\n<div class="wp-block-group"><!-- wp:heading -->\n<h2 class="wp-block-heading">Original heading</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>First paragraph text.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Second paragraph.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:buttons -->\n<div class="wp-block-buttons"><!-- wp:button -->\n<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.com/original">Go</a></div>\n<!-- /wp:button --></div>\n<!-- /wp:buttons -->\n\n<!-- wp:spacer {"height":"40px"} -->\n<div style="height:40px" aria-hidden="true" class="wp-block-spacer"></div>\n<!-- /wp:spacer -->\n\n<!-- wp:paragraph -->\n<p>Last paragraph.</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:group -->\n`;
		await site.writeThemeFile(
			'patterns/edited-here.php',
			pattern( 'edited-here', '' )
		);
		await site.writeThemeFile(
			'patterns/edited-named.php',
			pattern( 'edited-named', '"metadata":{"name":"Hero"},' )
		);

		const lost = [];
		let part = 0;
		for ( const [ what, change ] of Object.entries( EDITS ) ) {
			const name = `edited-${ ++part }`;
			const slug = change.named ? 'edited-named' : 'edited-here';
			await site.writeThemeFile(
				`parts/${ name }.html`,
				`<!-- wp:pattern {"slug":"simple-theme/${ slug }"} /-->\n`
			);

			await openInSiteEditor(
				{ admin, page },
				'wp_template_part',
				`simple-theme//${ name }`
			);
			await page.waitForFunction(
				() =>
					window.wp.data
						.select( 'core/block-editor' )
						.getBlocksByName( 'core/spacer' ).length > 0
			);

			if ( change.edit ) {
				await change.edit( page, editor.canvas );
			} else {
				await page.evaluate(
					( [ [ blockName, text ], attributes ] ) => {
						const { select, dispatch } = window.wp.data;
						const store = select( 'core/block-editor' );
						const id = store
							.getBlocksByName( blockName )
							.find(
								( candidate ) =>
									! text ||
									String(
										store.getBlockAttributes( candidate )
											.content ?? ''
									).includes( text )
							);

						dispatch( 'core/block-editor' ).updateBlockAttributes(
							id,
							attributes
						);
					},
					[ change.block, change.attributes ]
				);
			}
			await page.waitForFunction(
				( id ) =>
					window.wp.data
						.select( 'core' )
						.hasEditsForEntityRecord(
							'postType',
							'wp_template_part',
							id
						),
				`simple-theme//${ name }`
			);
			await saveInSiteEditor( page );
			await expect(
				snackbar( page, `Saved to theme · parts/${ name }.html` )
			).toBeVisible();

			const file = await site.themeFile( `parts/${ name }.html` );
			if ( file.includes( 'wp:pattern' ) || ! change.kept( file ) ) {
				lost.push( what );
			}
		}

		expect( lost ).toEqual( [] );
	} );
} );

/**
 * Every text file of the theme, by path.
 *
 * @param {Object} site The site.
 * @return {Promise<Object<string, string>>} Path => content.
 */
async function themeText( site ) {
	const files = {};
	for ( const file of await site.themeFiles() ) {
		if ( /\.(html|php|json|css)$/.test( file ) ) {
			files[ file ] = await site.themeFile( file );
		}
	}

	return files;
}

test.describe( 'A picture of the media library placed in a template', () => {
	test( 'goes into the theme by way of a pattern, and stays one pattern and one file', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		const media = await requestUtils.uploadMedia(
			join(
				__dirname,
				'../fixtures/simple-theme/assets/images/twenty_bellows_logo.png'
			)
		);
		const file = media.source_url.split( '/' ).pop();
		const index = 'simple-theme//index';

		// An image block, and a group with a background image, placed in the template.
		await openInSiteEditor( { admin, page }, 'wp_template', index );
		await editor.insertBlock( {
			name: 'core/heading',
			attributes: { content: 'A heading elsewhere' },
		} );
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
		await editor.insertBlock( {
			name: 'core/group',
			attributes: {
				style: {
					background: {
						backgroundImage: {
							url: media.source_url,
							id: media.id,
							source: 'file',
							title: 'Logo',
						},
					},
				},
			},
			innerBlocks: [
				{
					name: 'core/paragraph',
					attributes: { content: 'Over the background' },
				},
			],
		} );
		await saveInSiteEditor( page );
		await expect(
			snackbar( page, 'Saved to theme · templates/index.html' )
		).toBeVisible();

		const call = `<?php echo esc_url( get_theme_file_uri( 'assets/images/${ file }' ) ); ?>`;
		const check = async () => {
			const files = await site.themeFiles();
			const text = await themeText( site );

			// The file is the theme's.
			expect( files ).toContain( `assets/images/${ file }` );
			// Each block is a pattern that loads it from the theme.
			const image = text[ 'patterns/template-media-index-image.php' ];
			const group =
				text[ 'patterns/template-media-index-background.php' ];
			expect( image ).toContain( `src="${ call }"` );
			expect( image ).toContain( 'Inserter: no' );
			expect( image ).toContain( 'Template Media: templates/index' );
			expect( image ).not.toContain( 'wp-image-' );
			expect( group ).toContain( `"url":"${ call }"` );
			expect( group ).toContain( 'Over the background' );
			expect( group ).not.toContain( '"id":' );
			// The template references the patterns.
			const template = text[ 'templates/index.html' ];
			expect( template ).toContain(
				'<!-- wp:pattern {"slug":"simple-theme/template-media-index-image"} /-->'
			);
			expect( template ).toContain(
				'<!-- wp:pattern {"slug":"simple-theme/template-media-index-background"} /-->'
			);
			expect( template ).not.toContain( 'wp:image' );
			// And nothing in the theme names this site or its media library.
			for ( const [ path, content ] of Object.entries( text ) ) {
				expect( content, path ).not.toContain( 'uploads/' );
				expect( content, path ).not.toContain(
					new URL( process.env.WP_BASE_URL ).host
				);
			}

			return files;
		};
		const before = await check();
		await expect(
			notice( page, /moved into the theme as the pattern “Index image”/ )
		).toBeVisible();

		// Opened again, something else is changed and saved.
		await page.reload();
		await openInSiteEditor( { admin, page }, 'wp_template', index );
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Heading' } )
			.filter( { hasText: 'A heading elsewhere' } )
			.fill( 'The heading, changed' );
		await saveInSiteEditor( page );
		await expect(
			snackbar( page, 'Saved to theme · templates/index.html' )
		).toBeVisible();

		expect( await site.themeFile( 'templates/index.html' ) ).toContain(
			'The heading, changed'
		);
		// The same patterns and the same file, and no more of either.
		expect( await check() ).toEqual( before );
		expect( await site.posts( 'wp_template' ) ).toEqual( [] );
		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'taken out and another placed, goes into the pattern the first one left', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		const upload = ( name ) =>
			requestUtils.uploadMedia( join( __dirname, '../fixtures', name ) );
		const first = await upload(
			'simple-theme/assets/images/twenty_bellows_logo.png'
		);
		const index = 'simple-theme//index';
		const image = ( media ) => ( {
			name: 'core/image',
			attributes: { id: media.id, url: media.source_url, alt: 'Logo' },
		} );
		const saved = async () => {
			await saveInSiteEditor( page );
			await expect(
				snackbar( page, 'Saved to theme · templates/index.html' )
			).toBeVisible();
		};
		const made = async () =>
			( await site.themeFiles() ).filter( ( file ) =>
				file.startsWith( 'patterns/template-media-' )
			);

		await openInSiteEditor( { admin, page }, 'wp_template', index );
		await editor.insertBlock( image( first ) );
		await saved();
		expect( await made() ).toEqual( [
			'patterns/template-media-index-image.php',
		] );

		// Opened again, the picture is taken out.
		await page.reload();
		await openInSiteEditor( { admin, page }, 'wp_template', index );
		await page.evaluate( () => {
			const { select, dispatch } = window.wp.data;
			const [ picture ] =
				select( 'core/block-editor' ).getBlocksByName( 'core/image' );
			dispatch( 'core/block-editor' ).removeBlock( picture, false );
		} );
		await saved();
		expect( await site.themeFile( 'templates/index.html' ) ).not.toContain(
			'template-media-index-image'
		);

		// And another placed.
		const second = await upload( 'create-theme-pattern-photo.png' );
		await page.reload();
		await openInSiteEditor( { admin, page }, 'wp_template', index );
		await editor.insertBlock( image( second ) );
		await saved();

		expect( await made() ).toEqual( [
			'patterns/template-media-index-image.php',
		] );
		expect(
			await site.themeFile( 'patterns/template-media-index-image.php' )
		).toContain( second.source_url.split( '/' ).pop() );
		expect( await site.themeFile( 'templates/index.html' ) ).toContain(
			'<!-- wp:pattern {"slug":"simple-theme/template-media-index-image"} /-->'
		);
	} );

	test( 'in a fixed or a repeated Cover, opens again with every block valid', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		const media = await requestUtils.uploadMedia(
			join(
				__dirname,
				'../fixtures/simple-theme/assets/images/twenty_bellows_logo.png'
			)
		);
		const index = 'simple-theme//index';
		const cover = ( setting, words ) => ( {
			name: 'core/cover',
			attributes: {
				url: media.source_url,
				id: media.id,
				dimRatio: 30,
				[ setting ]: true,
			},
			innerBlocks: [
				{ name: 'core/paragraph', attributes: { content: words } },
			],
		} );

		await openInSiteEditor( { admin, page }, 'wp_template', index );
		await editor.insertBlock( cover( 'hasParallax', 'Fixed words' ) );
		await editor.insertBlock( cover( 'isRepeated', 'Repeated words' ) );
		await saveInSiteEditor( page );
		await expect(
			snackbar( page, 'Saved to theme · templates/index.html' )
		).toBeVisible();

		const text = await themeText( site );
		const made = Object.keys( text ).filter( ( file ) =>
			file.startsWith( 'patterns/template-media-index-cover' )
		);
		expect( made ).toHaveLength( 2 );
		for ( const file of made ) {
			expect( text[ file ], file ).toContain(
				'wp-block-cover__image-background'
			);
			expect( text[ file ], file ).not.toContain( 'wp-image-' );
			expect( text[ file ], file ).not.toContain( '"id":' );
		}

		await page.reload();
		await openInSiteEditor( { admin, page }, 'wp_template', index );
		await expect(
			editor.canvas.getByText( 'Repeated words' )
		).toBeVisible();
		const invalid = await page.evaluate( () => {
			const blocks = window.wp.data.select( 'core/block-editor' );

			return blocks
				.getClientIdsWithDescendants()
				.map( ( id ) => blocks.getBlock( id ) )
				.filter( ( block ) => block && block.isValid === false )
				.map( ( block ) => block.name );
		} );
		expect( invalid ).toEqual( [] );
		expect( await site.debugLog() ).toBe( '' );
	} );
} );

test.describe( 'A picture a save wrote into the template’s own pattern', () => {
	const index = 'simple-theme//index';
	const made = async ( site ) =>
		( await site.themeFiles() ).filter( ( file ) =>
			file.startsWith( 'patterns/template-media-' )
		);
	const pictures = ( page ) =>
		page.evaluate( () => {
			const blocks = window.wp.data.select( 'core/block-editor' );

			return blocks
				.getBlocksByName( 'core/image' )
				.map( ( id ) => blocks.getBlockAttributes( id ).url );
		} );
	const named = ( media ) =>
		media.source_url
			.split( '/' )
			.pop()
			.replace( /\.\w+$/, '' );
	const undo = ( page ) =>
		page.evaluate( () => window.wp.data.dispatch( 'core/editor' ).undo() );
	const saved = async ( page ) => {
		await saveInSiteEditor( page );
		await expect(
			snackbar( page, 'Saved to theme · templates/index.html' )
		).toBeVisible();
	};

	/**
	 * Every pattern file of the theme but the template's own media patterns.
	 *
	 * @param {Object} site The site.
	 * @return {Promise<Object>} Content by file.
	 */
	async function otherPatterns( site ) {
		return Object.fromEntries(
			Object.entries( await themeText( site ) ).filter(
				( [ file ] ) =>
					file.startsWith( 'patterns/' ) &&
					! file.startsWith( 'patterns/template-media-' )
			)
		);
	}

	/**
	 * Uploads two pictures, places the first in the index template and saves.
	 *
	 * @param {Object} fixtures              The test's fixtures.
	 * @param {Object} fixtures.admin        The admin helper.
	 * @param {Object} fixtures.editor       The editor helper.
	 * @param {Object} fixtures.page         The page.
	 * @param {Object} fixtures.requestUtils The REST client.
	 * @return {Promise<Object[]>} The two uploads.
	 */
	async function placeTheFirst( { admin, editor, page, requestUtils } ) {
		const upload = ( name ) =>
			requestUtils.uploadMedia( join( __dirname, '../fixtures', name ) );
		const first = await upload(
			'simple-theme/assets/images/twenty_bellows_logo.png'
		);
		const second = await upload( 'create-theme-pattern-photo.png' );

		await openInSiteEditor( { admin, page }, 'wp_template', index );
		await editor.insertBlock( {
			name: 'core/image',
			attributes: { id: first.id, url: first.source_url, alt: 'Logo' },
		} );
		await saved( page );

		return [ first, second ];
	}

	/**
	 * Undoes, makes another change so that there is something to save, and saves; then
	 * the template shows, opened again, the picture the editor showed, from the one
	 * pattern of its own, and no other pattern of the theme changed.
	 *
	 * @param {Object} fixtures        The test's fixtures.
	 * @param {Object} fixtures.admin  The admin helper.
	 * @param {Object} fixtures.editor The editor helper.
	 * @param {Object} fixtures.page   The page.
	 * @param {Object} fixtures.site   The site.
	 * @param {number} times           How many times to undo.
	 * @param {Object} others          The theme's other patterns before, by file.
	 */
	async function undoAndSave( { admin, editor, page, site }, times, others ) {
		for ( let undone = 0; undone < times; undone++ ) {
			await undo( page );
		}
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: { content: 'Something else changed' },
		} );
		const shown = await pictures( page );
		expect( shown ).toHaveLength( 1 );
		const name = shown[ 0 ]
			.split( '/' )
			.pop()
			.replace( /(-\d+)?\.\w+$/, '' );
		await saved( page );

		expect( await made( site ) ).toEqual( [
			'patterns/template-media-index-image.php',
		] );
		expect(
			await site.themeFile( 'patterns/template-media-index-image.php' )
		).toContain( `assets/images/${ name }` );
		expect( await site.themeFile( 'templates/index.html' ) ).toContain(
			'<!-- wp:pattern {"slug":"simple-theme/template-media-index-image"} /-->'
		);
		const text = await themeText( site );
		for ( const [ file, content ] of Object.entries( others ) ) {
			expect( text[ file ], file ).toBe( content );
		}

		await page.reload();
		await openInSiteEditor( { admin, page }, 'wp_template', index );
		await expect
			.poll( () => pictures( page ) )
			.toEqual( [
				expect.stringContaining( `assets/images/${ name }` ),
			] );
		expect( await site.debugLog() ).toBe( '' );
	}

	test( 'changed in it, is what the editor shows, and what it saves after an undo', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		const others = await otherPatterns( site );
		const [ , second ] = await placeTheFirst( {
			admin,
			editor,
			page,
			requestUtils,
		} );

		// Opened again, the pattern's picture is changed and saved: the pattern is
		// written over with it, and the editor shows it from the pattern.
		await page.reload();
		await openInSiteEditor( { admin, page }, 'wp_template', index );
		await page.evaluate( ( media ) => {
			const { select, dispatch } = window.wp.data;
			const [ picture ] =
				select( 'core/block-editor' ).getBlocksByName( 'core/image' );
			dispatch( 'core/block-editor' ).updateBlockAttributes( picture, {
				id: media.id,
				url: media.source_url,
			} );
		}, second );
		await saved( page );
		expect(
			await site.themeFile( 'patterns/template-media-index-image.php' )
		).toContain( named( second ) );
		await expect
			.poll( () => pictures( page ) )
			.toEqual( [ expect.stringContaining( named( second ) ) ] );

		await undoAndSave( { admin, editor, page, site }, 1, others );
	} );

	test( 'that reused one left behind, is what the editor shows, and what it saves after an undo', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		const others = await otherPatterns( site );
		const [ , second ] = await placeTheFirst( {
			admin,
			editor,
			page,
			requestUtils,
		} );

		// Opened again, the picture is taken out and saved, and another placed and
		// saved, which reuses the pattern the first left behind.
		await page.reload();
		await openInSiteEditor( { admin, page }, 'wp_template', index );
		await page.evaluate( () => {
			const { select, dispatch } = window.wp.data;
			const [ picture ] =
				select( 'core/block-editor' ).getBlocksByName( 'core/image' );
			dispatch( 'core/block-editor' ).removeBlock( picture, false );
		} );
		await saved( page );
		await editor.insertBlock( {
			name: 'core/image',
			attributes: { id: second.id, url: second.source_url, alt: 'Photo' },
		} );
		await saved( page );
		expect( await made( site ) ).toEqual( [
			'patterns/template-media-index-image.php',
		] );
		expect(
			await site.themeFile( 'patterns/template-media-index-image.php' )
		).toContain( named( second ) );
		await expect
			.poll( () => pictures( page ) )
			.toEqual( [ expect.stringContaining( named( second ) ) ] );

		await undoAndSave( { admin, editor, page, site }, 2, others );
	} );

	const MADE = 'patterns/template-media-index-image.php';
	const captioned = ( markup ) =>
		markup.replace(
			'</figure>',
			'<figcaption class="wp-element-caption">Caption from elsewhere</figcaption></figure>'
		);

	test( 'changed by hand while the template was open, is not written over by the page’s copy until the person saves anyway', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		await placeTheFirst( { admin, editor, page, requestUtils } );
		await page.reload();
		await openInSiteEditor( { admin, page }, 'wp_template', index );

		// Meanwhile the pattern's file is changed by hand, or by git.
		await site.writeThemeFile(
			MADE,
			captioned( await site.themeFile( MADE ) )
		);
		const theirs = await site.themeFile( MADE );

		// Here, something else is changed and saved.
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: { content: 'Something else changed' },
		} );
		await saveInSiteEditor( page );

		await expect(
			notice(
				page,
				/Nothing was saved, because patterns\/template-media-index-image\.php changed after this editor read it/
			)
		).toBeVisible();
		expect( await site.themeFile( MADE ) ).toBe( theirs );
		expect( await site.themeFile( 'templates/index.html' ) ).not.toContain(
			'Something else changed'
		);

		await noticeButton( page, 'Save anyway' ).click();

		await expect
			.poll( () => site.themeFile( 'templates/index.html' ) )
			.toContain( 'Something else changed' );
		expect( await site.themeFile( MADE ) ).not.toContain(
			'Caption from elsewhere'
		);
		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'changed in Pattern Builder while the template was open, keeps the change, and is the person’s', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		await placeTheFirst( { admin, editor, page, requestUtils } );
		await page.reload();
		await openInSiteEditor( { admin, page }, 'wp_template', index );

		// Meanwhile the pattern is given a caption in Pattern Builder's editor.
		const path =
			'/pattern-builder/v1/patterns/simple-theme/template-media-index-image';
		const pattern = await requestUtils.rest( {
			method: 'GET',
			path,
			params: { context: 'edit' },
		} );
		const content =
			typeof pattern.content === 'string'
				? pattern.content
				: pattern.content.raw;
		await requestUtils.rest( {
			method: 'PUT',
			path,
			data: { content: captioned( content ) },
		} );
		const theirs = await site.themeFile( MADE );
		expect( theirs ).toContain( 'Caption from elsewhere' );
		expect( theirs ).not.toContain( 'Template Media:' );

		// Here, something else is changed and saved.
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: { content: 'Something else changed' },
		} );
		await saved( page );

		expect( await site.themeFile( MADE ) ).toBe( theirs );
		const template = await site.themeFile( 'templates/index.html' );
		expect( template ).toContain( 'Something else changed' );
		expect( template ).toContain(
			'<!-- wp:pattern {"slug":"simple-theme/template-media-index-image"} /-->'
		);
		expect( await made( site ) ).toEqual( [ MADE ] );
		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'changed in Pattern Builder after the page’s own save made it, is not copied into a new pattern until the person saves anyway', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		// The page that placed the picture stays open: it is not loaded again.
		await placeTheFirst( { admin, editor, page, requestUtils } );

		// Meanwhile the pattern is given a caption in Pattern Builder's editor.
		const path =
			'/pattern-builder/v1/patterns/simple-theme/template-media-index-image';
		const pattern = await requestUtils.rest( {
			method: 'GET',
			path,
			params: { context: 'edit' },
		} );
		await requestUtils.rest( {
			method: 'PUT',
			path,
			data: {
				content: captioned(
					typeof pattern.content === 'string'
						? pattern.content
						: pattern.content.raw
				),
			},
		} );
		const theirs = await site.themeFile( MADE );
		expect( theirs ).toContain( 'Caption from elsewhere' );

		// Here, something else is changed and saved.
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: { content: 'Something else changed' },
		} );
		await saveInSiteEditor( page );

		await expect(
			notice(
				page,
				/Nothing was saved, because patterns\/template-media-index-image\.php changed after this editor read it/
			)
		).toBeVisible();
		await expect(
			notice(
				page,
				/It is no longer this template’s own pattern, so Save anyway leaves it as it is\./
			)
		).toBeVisible();
		expect( await site.themeFile( MADE ) ).toBe( theirs );
		expect( await made( site ) ).toEqual( [ MADE ] );
		expect( await site.themeFile( 'templates/index.html' ) ).not.toContain(
			'Something else changed'
		);

		// Kept anyway, the page's copy is a pattern of its own, and the person's is as
		// they left it.
		await noticeButton( page, 'Save anyway' ).click();

		await expect
			.poll( () => site.themeFile( 'templates/index.html' ) )
			.toContain( 'Something else changed' );
		expect( await site.themeFile( 'templates/index.html' ) ).toContain(
			'<!-- wp:pattern {"slug":"simple-theme/template-media-index-image-2"} /-->'
		);
		expect( await site.themeFile( MADE ) ).toBe( theirs );
		expect( await made( site ) ).toEqual( [
			'patterns/template-media-index-image-2.php',
			MADE,
		] );
		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'and another, both changed by hand while the template was open, are named in one notice and both saved anyway', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		const SECOND = 'patterns/template-media-index-image-2.php';
		const [ , second ] = await placeTheFirst( {
			admin,
			editor,
			page,
			requestUtils,
		} );
		await editor.insertBlock( {
			name: 'core/image',
			attributes: { id: second.id, url: second.source_url, alt: 'Photo' },
		} );
		await saveInSiteEditor( page );
		await expect.poll( () => made( site ) ).toEqual( [ SECOND, MADE ] );

		// Meanwhile both files are changed by hand, or by git.
		for ( const file of [ MADE, SECOND ] ) {
			await site.writeThemeFile(
				file,
				captioned( await site.themeFile( file ) )
			);
		}

		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: { content: 'Something else changed' },
		} );
		await saveInSiteEditor( page );

		await expect(
			notice(
				page,
				'Nothing was saved, because patterns/template-media-index-image.php and patterns/template-media-index-image-2.php changed after this editor read them'
			)
		).toBeVisible();
		await expect( noticeButton( page, 'Save anyway' ) ).toHaveCount( 1 );

		await noticeButton( page, 'Save anyway' ).click();

		await expect
			.poll( () => site.themeFile( 'templates/index.html' ) )
			.toContain( 'Something else changed' );
		for ( const file of [ MADE, SECOND ] ) {
			expect( await site.themeFile( file ) ).not.toContain(
				'Caption from elsewhere'
			);
		}
		expect( await made( site ) ).toEqual( [ SECOND, MADE ] );
		expect( await site.debugLog() ).toBe( '' );
	} );
} );

test.describe( 'A pattern that holds a picture, edited in a template part', () => {
	const call =
		"<?php echo esc_url( get_theme_file_uri( 'assets/images/twenty_bellows_logo.png' ) ); ?>";
	const header = ( slug, title, content ) =>
		`<?php\n/**\n * Title: ${ title }\n * Slug: simple-theme/${ slug }\n * Inserter: no\n */\n?>\n${ content }\n`;
	const picture = `<!-- wp:group -->\n<div class="wp-block-group"><!-- wp:paragraph -->\n<p>Beside the picture</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:image -->\n<figure class="wp-block-image"><img src="${ call }" alt=""/></figure>\n<!-- /wp:image --></div>\n<!-- /wp:group -->`;
	const heading =
		'<!-- wp:heading -->\n<h2 class="wp-block-heading">Welcome</h2>\n<!-- /wp:heading -->';

	/**
	 * Opens a part, changes the words of one block in it, and saves.
	 *
	 * @param {Object} fixtures        The test's fixtures.
	 * @param {Object} fixtures.admin  The admin helper.
	 * @param {Object} fixtures.editor The editor helper.
	 * @param {Object} fixtures.page   The page.
	 * @param {string} part            The part's slug.
	 * @param {string} role            The block's label, as its role names it.
	 * @param {string} from            Words the block holds.
	 * @param {string} to              The words to give it.
	 */
	async function edit( { admin, editor, page }, part, role, from, to ) {
		await openInSiteEditor(
			{ admin, page },
			'wp_template_part',
			`simple-theme//${ part }`
		);
		await editor.canvas
			.getByRole( 'document', { name: role } )
			.filter( { hasText: from } )
			.fill( to );
		await saveInSiteEditor( page );
		await expect(
			snackbar( page, `Saved to theme · parts/${ part }.html` )
		).toBeVisible();
	}

	test( 'moves whole into a pattern of the part’s own, the same on every WordPress', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		const own = header( 'with-picture', 'With Picture', picture );
		await site.writeThemeFile( 'patterns/with-picture.php', own );
		await site.writeThemeFile(
			'parts/pictured.html',
			'<!-- wp:pattern {"slug":"simple-theme/with-picture"} /-->\n'
		);
		const assets = ( await site.themeFiles() ).filter( ( file ) =>
			file.startsWith( 'assets/' )
		);

		await edit(
			{ admin, editor, page },
			'pictured',
			'Block: Paragraph',
			'Beside the picture',
			'Beside the picture, here'
		);

		// One reference to one pattern: the picture is not split from its group.
		expect( await site.themeFile( 'parts/pictured.html' ) ).toBe(
			'<!-- wp:pattern {"slug":"simple-theme/template-media-pictured-with-picture"} /-->\n'
		);
		const made = await site.themeFile(
			'patterns/template-media-pictured-with-picture.php'
		);
		expect( made ).toContain( 'Beside the picture, here' );
		expect( made ).toContain( `src="${ call }"` );
		expect( made ).toContain( 'Template Media: parts/pictured' );
		// The pattern it came from is as it was, and no file was copied.
		expect( await site.themeFile( 'patterns/with-picture.php' ) ).toBe(
			own
		);
		expect(
			( await site.themeFiles() ).filter( ( file ) =>
				file.startsWith( 'assets/' )
			)
		).toEqual( assets );
		await expect(
			notice( page, /simple-theme\/with-picture itself was not changed/ )
		).toBeVisible();
	} );

	test( 'moves the block of a several-block pattern that holds the picture, and writes the rest as blocks', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		const own = header(
			'two-with-picture',
			'Two With Picture',
			heading + '\n\n' + picture
		);
		await site.writeThemeFile( 'patterns/two-with-picture.php', own );
		await site.writeThemeFile(
			'parts/pictured-two.html',
			'<!-- wp:pattern {"slug":"simple-theme/two-with-picture"} /-->\n'
		);

		await edit(
			{ admin, editor, page },
			'pictured-two',
			'Block: Heading',
			'Welcome',
			'Welcome, changed'
		);

		expect( await site.themeFile( 'parts/pictured-two.html' ) ).toBe(
			heading.replace( 'Welcome', 'Welcome, changed' ) +
				'\n\n<!-- wp:pattern {"slug":"simple-theme/template-media-pictured-two-two-with-picture"} /-->\n'
		);
		const made = await site.themeFile(
			'patterns/template-media-pictured-two-two-with-picture.php'
		);
		expect( made ).toContain( 'Beside the picture' );
		expect( made ).toContain( `src="${ call }"` );
		expect( made ).not.toContain( 'Welcome' );
		expect( await site.themeFile( 'patterns/two-with-picture.php' ) ).toBe(
			own
		);
	} );

	test( 'with no picture in it, a several-block pattern edited here is written as blocks', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		const second =
			'<!-- wp:paragraph -->\n<p>The second block</p>\n<!-- /wp:paragraph -->';
		await site.writeThemeFile(
			'patterns/two-plain.php',
			header( 'two-plain', 'Two Plain', heading + '\n\n' + second )
		);
		await site.writeThemeFile(
			'parts/plain-two.html',
			'<!-- wp:pattern {"slug":"simple-theme/two-plain"} /-->\n'
		);

		await edit(
			{ admin, editor, page },
			'plain-two',
			'Block: Heading',
			'Welcome',
			'Welcome, changed'
		);

		expect( await site.themeFile( 'parts/plain-two.html' ) ).toBe(
			heading.replace( 'Welcome', 'Welcome, changed' ) +
				'\n\n' +
				second +
				'\n'
		);
		await expect(
			notice(
				page,
				/The file no longer references simple-theme\/two-plain/
			)
		).toBeVisible();
		expect(
			( await site.themeFiles() ).filter( ( file ) =>
				file.startsWith( 'patterns/template-media-' )
			)
		).toEqual( [] );
	} );

	test( 'taken out, with a picture placed in its group instead, leaves the group in the part', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		await site.writeThemeFile(
			'patterns/hero.php',
			header(
				'hero',
				'Hero',
				`<!-- wp:group {"layout":{"type":"constrained"}} -->\n<div class="wp-block-group"><!-- wp:image -->\n<figure class="wp-block-image"><img src="${ call }" alt=""/></figure>\n<!-- /wp:image --></div>\n<!-- /wp:group -->`
			)
		);
		await site.writeThemeFile(
			'parts/headed.html',
			'<!-- wp:group {"tagName":"header","layout":{"type":"constrained"}} -->\n<header class="wp-block-group"><!-- wp:site-title /-->\n\n<!-- wp:paragraph -->\n<p>Tagline stays here</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:pattern {"slug":"simple-theme/hero"} /--></header>\n<!-- /wp:group -->\n'
		);
		const media = await requestUtils.uploadMedia(
			join(
				__dirname,
				'../fixtures/simple-theme/assets/images/twenty_bellows_logo.png'
			)
		);

		await openInSiteEditor(
			{ admin, page },
			'wp_template_part',
			'simple-theme//headed'
		);
		// The pattern's copy goes, and a picture is placed in the header group.
		await page.evaluate(
			( { id, url } ) => {
				const { select, dispatch } = window.wp.data;
				const blocks = select( 'core/block-editor' );
				const [ headerGroup ] = blocks.getBlocks();
				const inside = blocks.getBlocks( headerGroup.clientId );

				dispatch( 'core/block-editor' ).removeBlock(
					inside[ inside.length - 1 ].clientId,
					false
				);
				dispatch( 'core/block-editor' ).insertBlock(
					window.wp.blocks.createBlock( 'core/image', {
						id,
						url,
						alt: 'Logo',
					} ),
					blocks.getBlocks( headerGroup.clientId ).length,
					headerGroup.clientId,
					false
				);
			},
			{ id: media.id, url: media.source_url }
		);
		await saveInSiteEditor( page );
		await expect(
			snackbar( page, 'Saved to theme · parts/headed.html' )
		).toBeVisible();

		const file = await site.themeFile( 'parts/headed.html' );
		expect( file ).toContain( '<p>Tagline stays here</p>' );
		expect( file ).toContain( '<!-- wp:site-title /-->' );
		expect( file ).toContain(
			'<!-- wp:pattern {"slug":"simple-theme/template-media-headed-image"} /-->'
		);
		expect( file ).not.toContain( 'simple-theme/hero' );
		const made = ( await site.themeFiles() ).filter( ( path ) =>
			path.startsWith( 'patterns/template-media-' )
		);
		expect( made ).toEqual( [
			'patterns/template-media-headed-image.php',
		] );
		expect(
			await site.themeFile( 'patterns/template-media-headed-image.php' )
		).not.toContain( 'Tagline' );
		await expect(
			notice( page, /The file no longer references simple-theme\/hero/ )
		).toBeVisible();
		await expect( notice( page, /placed from the pattern/ ) ).toHaveCount(
			0
		);
	} );
} );
