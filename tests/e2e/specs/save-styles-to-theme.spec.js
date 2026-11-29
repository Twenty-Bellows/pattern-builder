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

		// Choosing the variation, as its tile in Browse styles does, and changing a colour.
		const edits = await page.evaluate( () => {
			const dark = window.wp.data
				.select( 'core' )
				.__experimentalGetCurrentThemeGlobalStylesVariations()
				.find( ( variation ) => variation.title === 'Dark' );

			return {
				settings: dark.settings,
				styles: {
					...dark.styles,
					color: { ...dark.styles.color, background: '#1a2b3c' },
					css: '.wp-site-blocks { letter-spacing: 2px; }',
				},
			};
		} );
		await editStyles( page, id, edits );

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
			const dark = core
				.__experimentalGetCurrentThemeGlobalStylesVariations()
				.find( ( variation ) => variation.title === 'Dark' );

			return {
				dirty: core.hasEditsForEntityRecord(
					'root',
					'globalStyles',
					recordId
				),
				same:
					JSON.stringify( user.styles ) ===
						JSON.stringify( dark.styles ) &&
					JSON.stringify( user.settings ) ===
						JSON.stringify( dark.settings ),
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
