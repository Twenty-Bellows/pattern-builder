const { test, expect } = require( '../support' );

const HEADER = 'simple-theme//header';

const DARK = `{
	"version": 3,
	"title": "Dark",
	"settings": {
		"color": {
			"palette": [
				{ "slug": "night", "color": "#101418", "name": "Night" },
				{ "slug": "paper", "color": "#f4f1ea", "name": "Paper" }
			]
		}
	},
	"styles": {
		"color": { "background": "#101418", "text": "#f4f1ea" },
		"typography": { "lineHeight": "1.7" }
	}
}
`;

/**
 * Opens a template or a template part in the Site Editor's canvas, with the
 * site's styles loaded.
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
		await resolveSelect(
			'core'
		).__experimentalGetCurrentThemeGlobalStylesVariations();

		return id;
	} );
}

/**
 * Changes the site's styles the way the Styles panel does: an edit to the
 * Global Styles record the editor holds, which makes Save light up.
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
 * What the editor holds for the site's styles once a save is over.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {number}                          id   The id of the Global Styles.
 * @return {Promise<Object>} Whether anything is left to save, the site's own
 *                           styles, and the theme's as the editor has them.
 */
function editorStyles( page, id ) {
	return page.evaluate( ( recordId ) => {
		const core = window.wp.data.select( 'core' );
		const record = core.getEditedEntityRecord(
			'root',
			'globalStyles',
			recordId
		);

		return {
			dirty: core.hasEditsForEntityRecord(
				'root',
				'globalStyles',
				recordId
			),
			settings: record.settings,
			styles: record.styles,
			theme: core.__experimentalGetCurrentThemeBaseGlobalStyles(),
		};
	}, id );
}

/**
 * The lines of a text that another text does not have, in order.
 *
 * @param {string} from A text.
 * @param {string} to   The text it became.
 * @return {string[]} The lines of `from` that are gone from `to`.
 */
function linesGone( from, to ) {
	const kept = new Set( to.split( '\n' ) );

	return from.split( '\n' ).filter( ( line ) => ! kept.has( line ) );
}

test.describe( 'Saving styles in the Site Editor', () => {
	test( 'folds them into theme.json and leaves nothing on the site', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		const before = await site.themeFile( 'theme.json' );
		const id = await openSiteEditor( { admin, page } );

		await editStyles( page, id, {
			settings: {
				color: {
					palette: {
						custom: [
							{
								slug: 'custom-brand',
								color: '#c0ffee',
								name: 'Brand',
							},
						],
					},
				},
				typography: {
					fontSizes: {
						custom: [
							{
								slug: 'custom-huge',
								size: '4rem',
								name: 'Huge',
							},
						],
					},
				},
			},
			styles: {
				color: {
					background: 'var(--wp--preset--color--custom-brand)',
				},
				css: 'body { letter-spacing: 3px; }',
			},
		} );

		await saveInSiteEditor( page );

		await expect(
			snackbar( page, 'Saved to theme · theme.json' )
		).toBeVisible();

		// The file has them, and reads like a hand edit: no line it had is gone
		// but the ones a comma was put after.
		const file = await site.themeFile( 'theme.json' );
		const data = JSON.parse( file );
		expect( data.settings.color.palette ).toEqual( [
			{ slug: 'custom-brand', color: '#c0ffee', name: 'Brand' },
		] );
		expect( data.settings.typography.fontSizes ).toEqual( [
			{ slug: 'custom-huge', size: '4rem', name: 'Huge' },
		] );
		expect( data.styles.color.background ).toBe(
			'var(--wp--preset--color--custom-brand)'
		);
		expect( data.styles.css ).toBe( 'body { letter-spacing: 3px; }' );
		expect( data.version ).toBe( JSON.parse( before ).version );
		expect(
			linesGone( before, file ).map( ( line ) => line.trim() )
		).toEqual( [ '"useRootPaddingAwareAlignments": true', ']' ] );
		expect( file ).not.toContain( new URL( page.url() ).host );

		// The site keeps no customization.
		const stored = await requestUtils.rest( {
			path: `/wp/v2/global-styles/${ id }`,
			params: { context: 'edit' },
		} );
		expect( stored.settings ).toEqual( {} );
		expect( stored.styles ).toEqual( {} );

		// The editor has nothing left to save, and shows the theme as it now is.
		const held = await editorStyles( page, id );
		expect( held.dirty ).toBe( false );
		expect( held.settings ).toEqual( {} );
		expect( held.styles ).toEqual( {} );
		expect( held.theme.styles.color.background ).toBe(
			'var(--wp--preset--color--custom-brand)'
		);
		await expect( editor.canvas.locator( 'body' ) ).toHaveCSS(
			'background-color',
			'rgb(192, 255, 238)'
		);
		await expect(
			page
				.getByRole( 'region', { name: 'Editor top bar' } )
				.getByRole( 'button', { name: /^Saved?$/ } )
		).toBeDisabled();

		// And so does the front end.
		await page.goto( '/' );
		await expect( page.locator( 'body' ) ).toHaveCSS(
			'background-color',
			'rgb(192, 255, 238)'
		);
		await expect( page.locator( 'body' ) ).toHaveCSS(
			'letter-spacing',
			'3px'
		);

		// A reload of the editor finds the same: the theme's styles, none of the site's.
		const again = await openSiteEditor( { admin, page } );
		expect( again ).toBe( id );
		const reloaded = await editorStyles( page, id );
		expect( reloaded.dirty ).toBe( false );
		expect( reloaded.styles ).toEqual( {} );
		await expect( editor.canvas.locator( 'body' ) ).toHaveCSS(
			'background-color',
			'rgb(192, 255, 238)'
		);

		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'writes CSS typed into the Styles screen’s Additional CSS', async ( {
		admin,
		page,
		site,
	} ) => {
		// The Styles screen is another screen before 7.2; what a save does is held above on both.
		test.skip( ! site.isWordPress( '>= 7.2' ), 'Needs WordPress >= 7.2.' );

		await admin.visitSiteEditor();
		await page
			.getByRole( 'region', { name: 'Navigation' } )
			.getByRole( 'button', { name: 'Styles', exact: true } )
			.click();
		const styles = page.getByRole( 'region', { name: 'Styles' } );
		await styles.getByRole( 'button', { name: 'More' } ).click();
		await page.getByRole( 'menuitem', { name: 'Additional CSS' } ).click();
		await styles
			.getByRole( 'textbox' )
			.first()
			.fill( '.wp-site-blocks { word-spacing: 5px; }' );

		await page
			.getByRole( 'region', { name: 'Navigation' } )
			.getByRole( 'button', { name: /^(Save|Review)/ } )
			.click();
		// WordPress lists what changed, with a tick beside each, and saves what is ticked.
		await page
			.getByRole( 'dialog', { name: 'Review changes' } )
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();

		const saved = snackbar( page, 'Saved to theme · theme.json' );
		await expect( saved ).toBeVisible();
		expect(
			JSON.parse( await site.themeFile( 'theme.json' ) ).styles.css
		).toBe( '.wp-site-blocks { word-spacing: 5px; }' );

		// The screen shows it as the theme's now, with nothing of the site's to reset or save.
		await expect( styles.getByRole( 'textbox' ).first() ).toHaveValue(
			'.wp-site-blocks { word-spacing: 5px; }'
		);
		await expect(
			page
				.getByRole( 'region', { name: 'Navigation' } )
				.getByRole( 'button', { name: 'Saved' } )
		).toBeDisabled();
		await styles.getByRole( 'button', { name: 'More' } ).click();
		await expect(
			page.getByRole( 'menuitem', { name: 'Reset styles' } )
		).toBeDisabled();

		await page.goto( '/' );
		await expect( page.locator( '.wp-site-blocks' ) ).toHaveCSS(
			'word-spacing',
			'5px'
		);
	} );

	test( 'writes a change made with a style variation in use into the variation’s file', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		await site.writeThemeFile( 'styles/dark.json', DARK );
		const themeJson = await site.themeFile( 'theme.json' );
		const id = await openSiteEditor( { admin, page } );

		// Choosing the variation, as its tile in Browse styles does, then changing a color.
		const dark = await page.evaluate( () => {
			const variation = window.wp.data
				.select( 'core' )
				.__experimentalGetCurrentThemeGlobalStylesVariations()
				.find( ( { title } ) => title === 'Dark' );

			return { settings: variation.settings, styles: variation.styles };
		} );
		await editStyles( page, id, dark );
		await editStyles( page, id, {
			styles: {
				...dark.styles,
				color: { ...dark.styles.color, background: '#1a2b3c' },
				css: '.wp-site-blocks { letter-spacing: 2px; }',
			},
		} );

		await saveInSiteEditor( page );

		await expect(
			snackbar( page, 'Saved to theme · styles/dark.json' )
		).toBeVisible();

		const file = await site.themeFile( 'styles/dark.json' );
		expect( file ).toBe(
			DARK.replace(
				'"color": { "background": "#101418", "text": "#f4f1ea" },',
				'"color": { "background": "#1a2b3c", "text": "#f4f1ea" },'
			).replace(
				'"typography": { "lineHeight": "1.7" }',
				'"typography": { "lineHeight": "1.7" },\n\t\t"css": ".wp-site-blocks { letter-spacing: 2px; }"'
			)
		);
		expect( await site.themeFile( 'theme.json' ) ).toBe( themeJson );

		// The site still uses the variation, which is all its styles now hold.
		const stored = await requestUtils.rest( {
			path: `/wp/v2/global-styles/${ id }`,
			params: { context: 'edit' },
		} );
		expect( stored.styles.color.background ).toBe( '#1a2b3c' );

		const chosen = await page.evaluate( ( recordId ) => {
			const core = window.wp.data.select( 'core' );
			const user = core.getEditedEntityRecord(
				'root',
				'globalStyles',
				recordId
			);
			const variation = core
				.__experimentalGetCurrentThemeGlobalStylesVariations()
				.find( ( { title } ) => title === 'Dark' );

			return {
				dirty: core.hasEditsForEntityRecord(
					'root',
					'globalStyles',
					recordId
				),
				same:
					JSON.stringify( user.styles ) ===
						JSON.stringify( variation.styles ) &&
					JSON.stringify( user.settings ) ===
						JSON.stringify( variation.settings ),
			};
		}, id );
		expect( chosen ).toEqual( { dirty: false, same: true } );

		await expect( editor.canvas.locator( 'body' ) ).toHaveCSS(
			'background-color',
			'rgb(26, 43, 60)'
		);
		await page.goto( '/' );
		await expect( page.locator( 'body' ) ).toHaveCSS(
			'background-color',
			'rgb(26, 43, 60)'
		);
		await expect( page.locator( '.wp-site-blocks' ) ).toHaveCSS(
			'letter-spacing',
			'2px'
		);
	} );

	test( 'names the template and the styles of one Save in one message', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		const id = await openSiteEditor( { admin, page } );

		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.filter( { hasText: 'Header tagline' } )
			.fill( 'Saved with the styles' );
		await editStyles( page, id, {
			styles: { typography: { lineHeight: '1.9' } },
		} );

		await saveInSiteEditor( page );

		const saved = snackbar( page, 'Saved to theme' );
		await expect( saved ).toHaveCount( 1 );
		await expect( saved ).toContainText( 'parts/header.html' );
		await expect( saved ).toContainText( 'theme.json' );
		await expect( saved ).toHaveText( /^Saved to theme · / );

		expect( await site.themeFile( 'parts/header.html' ) ).toContain(
			'Saved with the styles'
		);
		expect(
			JSON.parse( await site.themeFile( 'theme.json' ) ).styles.typography
				.lineHeight
		).toBe( '1.9' );
		expect( await site.posts( 'wp_template_part' ) ).toEqual( [] );
	} );

	test( 'refuses a save made over theme files another tab has changed since', async ( {
		admin,
		page,
		site,
	} ) => {
		const first = page;
		const id = await openSiteEditor( { admin, page: first } );

		// A second tab loads the same styles.
		const second = await first.context().newPage();
		await second.goto( first.url() );
		await second
			.frameLocator( 'iframe[name="editor-canvas"]' )
			.locator( '.is-root-container' )
			.waitFor();
		await second.evaluate( async ( recordId ) => {
			const { resolveSelect } = window.wp.data;
			await resolveSelect( 'core' ).getEditedEntityRecord(
				'root',
				'globalStyles',
				recordId
			);
			await resolveSelect(
				'core'
			).__experimentalGetCurrentThemeBaseGlobalStyles();
		}, id );

		// The first adds a color and uses it, and saves.
		await editStyles( first, id, {
			settings: {
				color: {
					palette: {
						custom: [
							{
								slug: 'custom-brand',
								color: '#c0ffee',
								name: 'Brand',
							},
						],
					},
				},
			},
			styles: {
				color: {
					background: 'var(--wp--preset--color--custom-brand)',
				},
			},
		} );
		await saveInSiteEditor( first );
		await expect(
			snackbar( first, 'Saved to theme · theme.json' )
		).toBeVisible();
		const afterFirst = await site.themeFile( 'theme.json' );

		// The second knows nothing of that, and its save would take the color back out.
		await editStyles( second, id, {
			settings: {
				color: {
					palette: {
						theme: [
							{ slug: 'ink', color: '#111111', name: 'Ink' },
						],
					},
				},
			},
		} );
		await saveInSiteEditor( second );

		await expect(
			second
				.getByRole( 'region', { name: 'Editor content' } )
				.getByText(
					/The theme’s files changed since this was loaded, so nothing was saved/
				)
		).toBeVisible();
		expect( await site.themeFile( 'theme.json' ) ).toBe( afterFirst );
		// Said once: the notice stands for WordPress's own, and no snackbar repeats it.
		await expect(
			snackbar(
				second,
				/The theme’s files changed since this was loaded/
			)
		).toHaveCount( 0 );
		await expect( second.getByText( 'Saving failed.' ) ).toHaveCount( 0 );

		// Reloaded, with the notice's own button, it has the theme as it is, and its save adds to it.
		await second
			.getByRole( 'region', { name: 'Editor content' } )
			.getByRole( 'button', { name: 'Reload', exact: true } )
			.click();
		await second.waitForLoadState( 'domcontentloaded' );
		await second
			.frameLocator( 'iframe[name="editor-canvas"]' )
			.locator( '.is-root-container' )
			.waitFor();
		await second.evaluate( async ( recordId ) => {
			await window.wp.data
				.resolveSelect( 'core' )
				.getEditedEntityRecord( 'root', 'globalStyles', recordId );
		}, id );
		await editStyles( second, id, {
			styles: { typography: { lineHeight: '1.9' } },
		} );
		await saveInSiteEditor( second );
		await expect(
			snackbar( second, 'Saved to theme · theme.json' )
		).toBeVisible();

		const file = JSON.parse( await site.themeFile( 'theme.json' ) );
		expect( file.settings.color.palette ).toEqual( [
			{ slug: 'custom-brand', color: '#c0ffee', name: 'Brand' },
		] );
		expect( file.styles.color.background ).toBe(
			'var(--wp--preset--color--custom-brand)'
		);
		expect( file.styles.typography.lineHeight ).toBe( '1.9' );
		await second.close();
	} );

	test( 'offers Save to theme and Reset on styles the site held before, and writes only a new change until asked', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		const themeJson = await site.themeFile( 'theme.json' );

		// Saved while saves of styles stayed on the site.
		await site.setSaveToTheme( false );
		const id = await openSiteEditor( { admin, page } );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/global-styles/${ id }`,
			data: {
				settings: {},
				styles: { color: { background: '#c0ffee' } },
			},
		} );
		await site.setSaveToTheme( true );

		await openSiteEditor( { admin, page } );
		const customized = page
			.getByRole( 'region', { name: 'Editor content' } )
			.getByText(
				'These styles have customizations that aren’t in the theme.'
			);
		await expect( customized ).toBeVisible();
		await expect( customized ).toContainText(
			'Save to theme writes them to theme.json.'
		);
		// Once, where this screen shows it.
		await expect(
			snackbar( page, 'These styles have customizations' )
		).toHaveCount( 0 );

		// A new change is written, and what was there before it stays where it was.
		await editStyles( page, id, {
			styles: {
				color: { background: '#c0ffee' },
				typography: { lineHeight: '1.9' },
			},
		} );
		await saveInSiteEditor( page );
		await expect(
			snackbar( page, 'Saved to theme · theme.json' )
		).toBeVisible();
		let file = JSON.parse( await site.themeFile( 'theme.json' ) );
		expect( file.styles ).toEqual( { typography: { lineHeight: '1.9' } } );
		const fileAfterFirst = await site.themeFile( 'theme.json' );
		let stored = await requestUtils.rest( {
			path: `/wp/v2/global-styles/${ id }`,
			params: { context: 'edit' },
		} );
		expect( stored.styles ).toEqual( { color: { background: '#c0ffee' } } );
		await expect( customized ).toBeVisible();

		// Save to theme writes the rest.
		await page
			.getByRole( 'region', { name: 'Editor content' } )
			.getByRole( 'button', { name: 'Save to theme', exact: true } )
			.click();
		// The snackbar of the save before may still be up: the file says when this one is done.
		await expect
			.poll( () => site.themeFile( 'theme.json' ) )
			.not.toBe( fileAfterFirst );
		await expect( customized ).toHaveCount( 0 );
		file = JSON.parse( await site.themeFile( 'theme.json' ) );
		expect( file.styles.color.background ).toBe( '#c0ffee' );
		stored = await requestUtils.rest( {
			path: `/wp/v2/global-styles/${ id }`,
			params: { context: 'edit' },
		} );
		expect( stored.styles ).toEqual( {} );
		await expect( customized ).toHaveCount( 0 );
		await expect( editor.canvas.locator( 'body' ) ).toHaveCSS(
			'background-color',
			'rgb(192, 255, 238)'
		);
		expect( file.settings ).toEqual( JSON.parse( themeJson ).settings );
	} );

	test( 'resets styles the site held before as WordPress’s own Reset styles does', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		const themeJson = await site.themeFile( 'theme.json' );

		await site.setSaveToTheme( false );
		const id = await openSiteEditor( { admin, page } );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/global-styles/${ id }`,
			data: {
				settings: {},
				styles: { color: { background: '#c0ffee' } },
			},
		} );
		await site.setSaveToTheme( true );

		await openSiteEditor( { admin, page } );
		await page
			.getByRole( 'region', { name: 'Editor content' } )
			.getByRole( 'button', { name: 'Reset', exact: true } )
			.click();

		// As WordPress's own does: the styles are emptied in the editor, and Save removes them.
		await saveInSiteEditor( page );
		await expect( page.getByTestId( 'snackbar' ).first() ).toBeVisible();
		await expect
			.poll( async () => {
				const stored = await requestUtils.rest( {
					path: `/wp/v2/global-styles/${ id }`,
					params: { context: 'edit' },
				} );

				return stored.styles;
			} )
			.toEqual( {} );
		expect( await site.themeFile( 'theme.json' ) ).toBe( themeJson );
		await expect(
			page.getByText(
				'These styles have customizations that aren’t in the theme.'
			)
		).toHaveCount( 0 );
	} );

	test( 'says nothing of a font from the library, which no file can take', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		const themeJson = await site.themeFile( 'theme.json' );
		const id = await openSiteEditor( { admin, page } );
		const uploads = new URL( '/wp-content/uploads', page.url() ).href;

		// Installed from the Font Library, on the theme's own styles.
		await editStyles( page, id, {
			settings: {
				typography: {
					fontFamilies: {
						custom: [
							{
								slug: 'uploaded',
								name: 'Uploaded',
								fontFamily: 'Uploaded, serif',
								fontFace: [
									{
										fontFamily: 'Uploaded',
										src: `${ uploads }/fonts/uploaded.woff2`,
									},
								],
							},
						],
					},
				},
			},
		} );
		await saveInSiteEditor( page );

		// The save says where it stayed, once.
		const content = page.getByRole( 'region', { name: 'Editor content' } );
		await expect(
			content.getByText( /“Uploaded” is in this site’s uploads/ )
		).toBeVisible();
		await expect(
			snackbar( page, /“Uploaded” is in this site’s uploads/ )
		).toHaveCount( 0 );
		expect( await site.themeFile( 'theme.json' ) ).toBe( themeJson );

		// And the next session is offered nothing for it: Save to theme would write nothing.
		await openSiteEditor( { admin, page } );
		const stored = await requestUtils.rest( {
			path: `/wp/v2/global-styles/${ id }`,
			params: { context: 'edit' },
		} );
		expect( stored.settings.typography.fontFamilies.custom[ 0 ].slug ).toBe(
			'uploaded'
		);
		expect( stored.pattern_builder_styles ).toEqual( { unsaved: null } );
		await expect(
			page.getByText( /These styles (have customizations|build on)/ )
		).toHaveCount( 0 );
		await expect(
			page.getByRole( 'button', { name: 'Save to theme' } )
		).toHaveCount( 0 );
	} );

	test( 'says which variation styles from before build on, and Save to theme writes theme.json as it says', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		await site.writeThemeFile( 'styles/dark.json', DARK );
		const id = await openSiteEditor( { admin, page } );
		const dark = await page.evaluate( () => {
			const variation = window.wp.data
				.select( 'core' )
				.__experimentalGetCurrentThemeGlobalStylesVariations()
				.find( ( { title } ) => title === 'Dark' );

			return { settings: variation.settings, styles: variation.styles };
		} );

		// The variation and a change to it, saved while saves of styles stayed on the site.
		await site.setSaveToTheme( false );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/global-styles/${ id }`,
			data: {
				settings: dark.settings,
				styles: {
					...dark.styles,
					typography: { lineHeight: '1.9' },
				},
			},
		} );
		await site.setSaveToTheme( true );

		await openSiteEditor( { admin, page } );
		const content = page.getByRole( 'region', { name: 'Editor content' } );
		await expect(
			content.getByText(
				'These styles build on “Dark”. Save them as the theme’s default styles (theme.json), or choose “Dark” again to save changes to that variation.'
			)
		).toBeVisible();

		const before = await site.themeFile( 'theme.json' );
		await content
			.getByRole( 'button', { name: 'Save to theme', exact: true } )
			.click();
		await expect
			.poll( () => site.themeFile( 'theme.json' ) )
			.not.toBe( before );
		expect( await site.themeFile( 'styles/dark.json' ) ).toBe( DARK );
		expect(
			JSON.parse( await site.themeFile( 'theme.json' ) ).styles.typography
				.lineHeight
		).toBe( '1.9' );
		await expect(
			content.getByText( /These styles build on/ )
		).toHaveCount( 0 );
	} );

	test( 'says each save is of the variation the styles equalled after the last save or pick', async ( {
		admin,
		page,
		site,
	} ) => {
		await site.writeThemeFile( 'styles/dark.json', DARK );
		const id = await openSiteEditor( { admin, page } );

		// What each save of styles said it was of: null for nothing said.
		const said = [];
		page.on( 'request', ( request ) => {
			if (
				request.method() !== 'GET' &&
				/global-styles(\/|%2F)\d+/.test( request.url() )
			) {
				const claim =
					request.headers()[ 'x-pattern-builder-style-variation' ];
				said.push( claim === undefined ? null : claim );
			}
		} );
		const saveAndWait = async ( path ) => {
			const count = said.length;
			await saveInSiteEditor( page );
			await expect.poll( () => said.length ).toBe( count + 1 );
			await expect(
				snackbar( page, `Saved to theme · ${ path }` )
			).toBeVisible();
			await expect
				.poll( async () => ( await editorStyles( page, id ) ).dirty )
				.toBe( false );
		};

		// On the theme's own styles: the first save has nothing to go by, the second has the first.
		await editStyles( page, id, {
			styles: { typography: { lineHeight: '1.9' } },
		} );
		await saveAndWait( 'theme.json' );
		await editStyles( page, id, {
			styles: { typography: { letterSpacing: '1px' } },
		} );
		await saveAndWait( 'theme.json' );
		expect( said ).toEqual( [ null, '' ] );

		// A variation is picked and changed: that save is of it, and so is the one after.
		const dark = await page.evaluate( () => {
			const variation = window.wp.data
				.select( 'core' )
				.__experimentalGetCurrentThemeGlobalStylesVariations()
				.find( ( { title } ) => title === 'Dark' );

			return { settings: variation.settings, styles: variation.styles };
		} );
		await editStyles( page, id, dark );
		await editStyles( page, id, {
			styles: {
				...dark.styles,
				color: { ...dark.styles.color, background: '#1a2b3c' },
			},
		} );
		await saveAndWait( 'styles/dark.json' );
		const now = await page.evaluate(
			( recordId ) =>
				window.wp.data
					.select( 'core' )
					.getEntityRecord( 'root', 'globalStyles', recordId ).styles,
			id
		);
		await editStyles( page, id, {
			styles: { ...now, color: { ...now.color, text: '#fafafa' } },
		} );
		await saveAndWait( 'styles/dark.json' );
		expect( said.slice( 2 ) ).toEqual( [ 'Dark', 'Dark' ] );

		const file = JSON.parse( await site.themeFile( 'styles/dark.json' ) );
		expect( file.styles.color ).toEqual( {
			background: '#1a2b3c',
			text: '#fafafa',
		} );
		// The theme's own styles took the first two saves and nothing of the variation's.
		expect(
			JSON.parse( await site.themeFile( 'theme.json' ) ).styles.color
		).toBeUndefined();
	} );

	test( 'is WordPress’s own save with the switch off', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		await site.setSaveToTheme( false );
		const before = await site.themeFile( 'theme.json' );
		const id = await openSiteEditor( { admin, page } );

		await editStyles( page, id, {
			styles: { typography: { lineHeight: '1.9' } },
		} );
		await saveInSiteEditor( page );

		await expect( page.getByTestId( 'snackbar' ).first() ).toBeVisible();
		await expect( snackbar( page, 'Saved to theme' ) ).toHaveCount( 0 );

		expect( await site.themeFile( 'theme.json' ) ).toBe( before );
		const stored = await requestUtils.rest( {
			path: `/wp/v2/global-styles/${ id }`,
			params: { context: 'edit' },
		} );
		expect( stored.styles ).toEqual( {
			typography: { lineHeight: '1.9' },
		} );
	} );
} );

const UI_THEME =
	JSON.stringify(
		{
			$schema: 'https://schemas.wp.org/wp/6.8/theme.json',
			version: 3,
			settings: {
				appearanceTools: true,
				color: {
					palette: [
						{ slug: 'base', color: '#ffffff', name: 'Base' },
						{
							slug: 'contrast',
							color: '#111111',
							name: 'Contrast',
						},
					],
				},
				typography: {
					fontSizes: [
						{ slug: 'small', size: '0.9rem', name: 'Small' },
						{ slug: 'big', size: '2rem', name: 'Big' },
					],
				},
			},
			styles: {
				color: {
					background: 'var(--wp--preset--color--base)',
					text: 'var(--wp--preset--color--contrast)',
				},
			},
			templateParts: [
				{ name: 'header', title: 'Header', area: 'header' },
				{ name: 'footer', title: 'Footer', area: 'footer' },
			],
		},
		null,
		'\t'
	) + '\n';

const UI_DARK =
	JSON.stringify(
		{
			version: 3,
			title: 'Dark',
			settings: {
				color: {
					palette: [
						{ slug: 'base', color: '#000000', name: 'Base' },
						{
							slug: 'contrast',
							color: '#eeeeee',
							name: 'Contrast',
						},
					],
				},
			},
			styles: {
				color: { background: '#000000', text: '#eeeeee' },
				typography: { lineHeight: '1.7' },
				elements: { link: { color: { text: '#88aaff' } } },
			},
		},
		null,
		'\t'
	) + '\n';

const UI_CSS =
	'.wp-site-blocks { word-spacing: 5px; }\n.x::before { content: "\\201C q \\\\ /"; }';

/**
 * A session in the Styles screen with its own controls: optionally a style variation is
 * chosen, then a color of the palette is changed in the color picker, a font size preset is
 * resized, CSS is typed into Additional CSS, and WordPress's own Save is pressed.
 *
 * @param {Object}  fixtures              The test's fixtures.
 * @param {Object}  fixtures.admin        The admin helper.
 * @param {Object}  fixtures.page         The page.
 * @param {Object}  fixtures.site         The site.
 * @param {Object}  fixtures.requestUtils The REST client.
 * @param {boolean} variation             Whether the Dark variation is chosen first.
 * @return {Promise<Object>} What the save left: the snackbars, the files, the site's
 *                           styles, and the CSS and computed styles of the front end.
 */
async function stylesSession( { admin, page, site, requestUtils }, variation ) {
	await site.writeThemeFile( 'theme.json', UI_THEME );
	await site.writeThemeFile( 'styles/dark.json', UI_DARK );
	await admin.visitSiteEditor();

	const navigation = page.getByRole( 'region', { name: 'Navigation' } );
	await navigation
		.getByRole( 'button', { name: 'Styles', exact: true } )
		.click();
	const styles = page.getByRole( 'region', { name: 'Styles' } );
	const back = () => styles.getByRole( 'button', { name: 'Back' } ).click();

	if ( variation ) {
		await styles.getByRole( 'button', { name: 'Browse styles' } ).click();
		await styles.getByRole( 'button', { name: /Dark/ } ).first().click();
		await back();
	}

	await styles.getByRole( 'button', { name: 'Colors' } ).click();
	await styles.getByRole( 'button', { name: 'Edit palette' } ).click();
	await styles.getByRole( 'button', { name: 'Base', exact: true } ).click();
	const hex = page.getByRole( 'textbox', { name: 'Hex color' } );
	await hex.click();
	await hex.press( 'ControlOrMeta+A' );
	await page.keyboard.type( '0A2B3C', { delay: 30 } );
	await hex.press( 'Enter' );
	await expect
		.poll( () =>
			page.evaluate( () => {
				const core = window.wp.data.select( 'core' );
				const record = core.getEditedEntityRecord(
					'root',
					'globalStyles',
					core.__experimentalGetCurrentGlobalStylesId()
				);

				return JSON.stringify(
					record?.settings?.color?.palette?.theme ?? []
				);
			} )
		)
		.toContain( '0a2b3c' );
	await page.keyboard.press( 'Escape' );
	await back();
	await back();

	await styles.getByRole( 'button', { name: 'Typography' } ).click();
	await styles.getByRole( 'button', { name: 'Font size presets' } ).click();
	await styles.getByRole( 'button', { name: 'Big', exact: true } ).click();
	await styles.getByRole( 'spinbutton', { name: 'Size' } ).fill( '3' );
	await styles.getByRole( 'spinbutton', { name: 'Size' } ).press( 'Tab' );
	await back();
	await back();
	await back();

	await styles.getByRole( 'button', { name: 'More' } ).click();
	await page.getByRole( 'menuitem', { name: 'Additional CSS' } ).click();
	await styles.getByRole( 'textbox' ).first().fill( UI_CSS );

	await navigation.getByRole( 'button', { name: /^(Save|Review)/ } ).click();
	await page
		.getByRole( 'dialog', { name: 'Review changes' } )
		.getByRole( 'button', { name: 'Save', exact: true } )
		.click();
	await expect( page.getByTestId( 'snackbar' ).first() ).toBeVisible();
	const snackbars = await page.getByTestId( 'snackbar' ).allTextContents();
	await expect(
		navigation.getByRole( 'button', { name: 'Saved' } )
	).toBeDisabled();

	const id = await page.evaluate( () =>
		window.wp.data.select( 'core' ).__experimentalGetCurrentGlobalStylesId()
	);
	const held = await editorStyles( page, id );
	const stored = await requestUtils.rest( {
		path: `/wp/v2/global-styles/${ id }`,
		params: { context: 'edit' },
	} );
	const result = {
		snackbars,
		dirty: held.dirty,
		stored,
		themeJson: await site.themeFile( 'theme.json' ),
		dark: await site.themeFile( 'styles/dark.json' ),
	};

	await page.goto( '/' );
	result.css = await page.evaluate( () =>
		[ ...document.querySelectorAll( 'style' ) ]
			.filter( ( style ) =>
				/global-styles|custom-css|core-block-supports/.test( style.id )
			)
			.map( ( style ) => `/*${ style.id }*/${ style.textContent }` )
			.join( '\n' )
	);
	result.computed = await page.evaluate( () => {
		const body = window.getComputedStyle( document.body );

		return {
			background: body.backgroundColor,
			big: body.getPropertyValue( '--wp--preset--font-size--big' ),
			wordSpacing: window.getComputedStyle(
				document.querySelector( '.wp-site-blocks' )
			).wordSpacing,
		};
	} );

	return result;
}

test.describe( 'A session in the Styles screen, with its own controls', () => {
	// The Styles screen is another screen before 7.2; what a save does is held above on both.
	test.beforeEach( ( { site } ) => {
		test.skip( ! site.isWordPress( '>= 7.2' ), 'Needs WordPress >= 7.2.' );
	} );

	test( 'leaves the front end as WordPress’s own save would, in theme.json', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		const fixtures = { admin, page, requestUtils, site };

		await site.setSaveToTheme( false );
		const core = await stylesSession( fixtures, false );
		await site.reset();
		const saved = await stylesSession( fixtures, false );

		expect( saved.snackbars.join( ' ' ) ).toContain(
			'Saved to theme · theme.json'
		);
		expect( saved.css ).toBe( core.css );
		expect( saved.computed ).toEqual( {
			background: 'rgb(10, 43, 60)',
			big: '3rem',
			wordSpacing: '5px',
		} );

		const file = JSON.parse( saved.themeJson );
		expect( file.settings.color.palette[ 0 ] ).toEqual( {
			slug: 'base',
			color: '#0a2b3c',
			name: 'Base',
		} );
		// The editor is never handed `small`, which WordPress has a font size of its own
		// for, and so sends the list back without it. It is the theme's all the same.
		expect( file.settings.typography.fontSizes ).toEqual( [
			{ slug: 'small', size: '0.9rem', name: 'Small' },
			{ slug: 'big', size: '3rem', name: 'Big' },
		] );
		expect( file.styles.css ).toBe( UI_CSS );
		// Two values changed where they stood, and one line was put in.
		expect(
			linesGone( UI_THEME, saved.themeJson ).map( ( line ) =>
				line.trim()
			)
		).toEqual( [ '"color": "#ffffff",', '"size": "2rem",' ] );
		expect(
			saved.themeJson.split( '\n' ).length - UI_THEME.split( '\n' ).length
		).toBe( 1 );

		expect( saved.dark ).toBe( UI_DARK );
		expect( saved.dirty ).toBe( false );
		expect( saved.stored.settings ).toEqual( {} );
		expect( saved.stored.styles ).toEqual( {} );
	} );

	test( 'writes into the variation that was chosen and then changed, and nowhere else', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		const fixtures = { admin, page, requestUtils, site };

		await site.setSaveToTheme( false );
		const core = await stylesSession( fixtures, true );
		await site.reset();
		const saved = await stylesSession( fixtures, true );

		expect( saved.snackbars.join( ' ' ) ).toContain(
			'Saved to theme · styles/dark.json'
		);
		expect( saved.css ).toBe( core.css );
		expect( saved.themeJson ).toBe( UI_THEME );

		const file = JSON.parse( saved.dark );
		expect( file.settings.color.palette[ 0 ].color ).toBe( '#0a2b3c' );
		expect( file.styles.css.trim() ).toBe( UI_CSS );
		expect( file.styles.elements.link.color.text ).toBe( '#88aaff' );
		expect( file.title ).toBe( 'Dark' );
		expect( saved.dirty ).toBe( false );
		// The site goes on using the variation.
		expect( saved.stored.styles.color.background ).toBe( '#000000' );
	} );
} );

const UI_COLORS =
	JSON.stringify(
		{
			version: 3,
			title: 'Dawn',
			settings: {
				color: {
					palette: [
						{ slug: 'base', color: '#fff3e0', name: 'Base' },
						{
							slug: 'contrast',
							color: '#3e2723',
							name: 'Contrast',
						},
					],
				},
			},
		},
		null,
		'\t'
	) + '\n';

const UI_TYPOGRAPHY =
	JSON.stringify(
		{
			version: 3,
			title: 'Grotesk',
			settings: {
				typography: {
					fontFamilies: [
						{
							slug: 'grotesk',
							name: 'Grotesk',
							fontFamily: 'Helvetica, Arial, sans-serif',
						},
					],
				},
			},
			styles: {
				typography: {
					fontFamily: 'var(--wp--preset--font-family--grotesk)',
					letterSpacing: '-0.01em',
				},
			},
		},
		null,
		'\t'
	) + '\n';

test.describe( 'A preset of colors or of typography, chosen in the Styles screen', () => {
	test.beforeEach( ( { site } ) => {
		test.skip( ! site.isWordPress( '>= 7.2' ), 'Needs WordPress >= 7.2.' );
	} );

	/**
	 * Opens Design → Styles on a theme that has one preset of colors and one of typography.
	 *
	 * @param {Object} fixtures       The test's fixtures.
	 * @param {Object} fixtures.admin The admin helper.
	 * @param {Object} fixtures.page  The page.
	 * @param {Object} fixtures.site  The site.
	 * @return {Promise<Object>} The Navigation and Styles regions.
	 */
	async function openStyles( { admin, page, site } ) {
		await site.writeThemeFile( 'theme.json', UI_THEME );
		await site.writeThemeFile( 'styles/colors/dawn.json', UI_COLORS );
		await site.writeThemeFile(
			'styles/typography/grotesk.json',
			UI_TYPOGRAPHY
		);
		await admin.visitSiteEditor();

		const navigation = page.getByRole( 'region', { name: 'Navigation' } );
		await navigation
			.getByRole( 'button', { name: 'Styles', exact: true } )
			.click();

		return {
			navigation,
			styles: page.getByRole( 'region', { name: 'Styles' } ),
		};
	}

	/**
	 * Presses WordPress's own Save in Design → Styles, and the Save of the list it shows.
	 *
	 * @param {import('@playwright/test').Page}    page       The page.
	 * @param {import('@playwright/test').Locator} navigation The Navigation region.
	 */
	async function saveStyles( page, navigation ) {
		await navigation
			.getByRole( 'button', { name: /^(Save|Review)/ } )
			.click();
		await page
			.getByRole( 'dialog', { name: 'Review changes' } )
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();
	}

	test( 'of colors is written into theme.json whole', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		const { navigation, styles } = await openStyles( {
			admin,
			page,
			site,
		} );

		await styles.getByRole( 'button', { name: 'Browse styles' } ).click();
		await styles.getByRole( 'button', { name: /Dawn/ } ).first().click();
		await saveStyles( page, navigation );

		await expect(
			snackbar( page, 'Saved to theme · theme.json' )
		).toBeVisible();
		const file = await site.themeFile( 'theme.json' );
		expect( JSON.parse( file ).settings.color.palette ).toEqual( [
			{ slug: 'base', color: '#fff3e0', name: 'Base' },
			{ slug: 'contrast', color: '#3e2723', name: 'Contrast' },
		] );
		// Two colors changed where they stood, and nothing else in the file did.
		expect( linesGone( UI_THEME, file ) ).toHaveLength( 2 );
		expect( file.split( '\n' ) ).toHaveLength(
			UI_THEME.split( '\n' ).length
		);
		expect( await site.themeFile( 'styles/colors/dawn.json' ) ).toBe(
			UI_COLORS
		);

		const [ theme ] = await requestUtils.rest( {
			path: '/wp/v2/themes',
			params: { status: 'active' },
		} );
		const stored = await requestUtils.rest( {
			path: theme._links[ 'wp:user-global-styles' ][ 0 ].href.replace(
				/^.*\/wp-json/,
				''
			),
			params: { context: 'edit' },
		} );
		expect( stored.settings ).toEqual( {} );
		await expect(
			page.getByText( /left in the site’s styles/ )
		).toHaveCount( 0 );

		await page.goto( '/' );
		await expect( page.locator( 'body' ) ).toHaveCSS(
			'background-color',
			'rgb(255, 243, 224)'
		);
	} );

	test( 'of typography is written but for the list it would put in place of the theme’s, and Design → Styles says so', async ( {
		admin,
		page,
		site,
	} ) => {
		// A theme with two font families of its own, which the preset's one would replace.
		const withFonts = JSON.parse( UI_THEME );
		withFonts.settings.typography.fontFamilies = [
			{ slug: 'body', name: 'Body', fontFamily: 'Georgia, serif' },
			{ slug: 'mono', name: 'Mono', fontFamily: 'monospace' },
		];
		const { navigation, styles } = await openStyles( {
			admin,
			page,
			site,
		} );
		await site.writeThemeFile(
			'theme.json',
			JSON.stringify( withFonts, null, '\t' ) + '\n'
		);
		await page.reload();
		await navigation
			.getByRole( 'button', { name: 'Styles', exact: true } )
			.click();

		await styles.getByRole( 'button', { name: 'Typography' } ).click();
		await styles
			.getByRole( 'button', { name: /Grotesk/ } )
			.first()
			.click();
		await saveStyles( page, navigation );

		// Said where this screen shows it: a snackbar that names the preset that was chosen.
		const kept = page
			.getByTestId( 'snackbar' )
			.filter( { hasText: /“Grotesk” brings its own list/ } );
		await expect( kept ).toBeVisible();
		await expect( kept ).toContainText( 'body, mono' );
		await expect(
			snackbar( page, 'Saved to theme · theme.json' )
		).toBeVisible();

		const file = JSON.parse( await site.themeFile( 'theme.json' ) );
		expect( file.styles.typography.letterSpacing ).toBe( '-0.01em' );
		expect(
			file.settings.typography.fontFamilies.map( ( { slug } ) => slug )
		).toEqual( [ 'body', 'mono', 'grotesk' ] );

		// The front end is what was chosen.
		await page.goto( '/' );
		await expect( page.locator( 'body' ) ).toHaveCSS(
			'font-family',
			/Helvetica/
		);

		// A change to something else, in the next session, is written like any other.
		await admin.visitSiteEditor();
		await navigation
			.getByRole( 'button', { name: 'Styles', exact: true } )
			.click();
		// The list left on the site is one no file can take, so Save to theme is not offered
		// for it: the save that left it said so, once.
		await page.evaluate( async () => {
			const { resolveSelect } = window.wp.data;
			const id =
				await resolveSelect(
					'core'
				).__experimentalGetCurrentGlobalStylesId();
			await resolveSelect( 'core' ).getEntityRecord(
				'root',
				'globalStyles',
				id
			);
		} );
		await expect( styles ).toBeVisible();
		await expect(
			page.getByText( /These styles (have customizations|build on)/ )
		).toHaveCount( 0 );

		await styles.getByRole( 'button', { name: 'More' } ).click();
		await page.getByRole( 'menuitem', { name: 'Additional CSS' } ).click();
		await styles
			.getByRole( 'textbox' )
			.first()
			.fill( '.wp-site-blocks { word-spacing: 4px; }' );
		await saveStyles( page, navigation );
		await expect(
			snackbar( page, 'Saved to theme · theme.json' )
		).toBeVisible();
		await expect( kept ).toHaveCount( 0 );
		expect(
			JSON.parse( await site.themeFile( 'theme.json' ) ).styles.css
		).toBe( '.wp-site-blocks { word-spacing: 4px; }' );
	} );
} );
