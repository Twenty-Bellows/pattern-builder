const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( '../support' );

const HEADER = 'simple-theme//header';
const FONTS = path.join( __dirname, '../fixtures/fonts' );
const THEME_FONT = 'assets/fonts/pb-test-400-normal.woff2';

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
 * Opens the Font Library the way a person does: from Styles in the Site
 * Editor's navigation on WordPress 7.2, and from the editor's Styles sidebar
 * before it.
 *
 * @param {Object} fixtures       The test's fixtures.
 * @param {Object} fixtures.admin The admin helper.
 * @param {Object} fixtures.page  The page.
 * @param {Object} fixtures.site  The site.
 * @return {Promise<import('@playwright/test').Locator>} The Font Library's window.
 */
async function openFontLibrary( { admin, page, site } ) {
	if ( site.isWordPress( '>= 7.2' ) ) {
		await admin.visitSiteEditor();
		await page
			.getByRole( 'region', { name: 'Navigation' } )
			.getByRole( 'button', { name: 'Styles', exact: true } )
			.click();
	} else {
		await openSiteEditor( { admin, page } );
		await page
			.getByRole( 'region', { name: 'Editor top bar' } )
			.getByRole( 'button', { name: 'Styles', exact: true } )
			.click();
	}

	await page
		.getByRole( 'button', { name: 'Typography', exact: true } )
		.click();
	await page.getByRole( 'button', { name: /^(Manage|Add) fonts$/ } ).click();

	const library = page.getByRole( 'dialog', { name: 'Fonts' } );
	await expect( library ).toBeVisible();

	return library;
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
		.filter( { hasText: /Saved to theme|updated|saved/i } )
		.or(
			page.getByText( /Nothing was saved|Saving failed|Updating failed/ )
		);

	await expect( panelSave.or( outcome ).first() ).toBeVisible();
	if ( await panelSave.isVisible() ) {
		await panelSave.click();
	}
}

/**
 * The lines of a text that another text does not have, in order.
 *
 * @param {string} from A text.
 * @param {string} to   The text it became.
 * @return {string[]} The lines of `from` that are gone from `to`, trimmed.
 */
function linesGone( from, to ) {
	const kept = new Set( to.split( '\n' ) );

	return from
		.split( '\n' )
		.filter( ( line ) => ! kept.has( line ) )
		.map( ( line ) => line.trim() );
}

/**
 * The address of a file in the site's copy of the theme.
 *
 * @param {string} file Path inside the theme.
 * @return {string} A path from the site's root.
 */
function themeUrl( file ) {
	return `/wp-content/themes/simple-theme/${ file }`;
}

/**
 * Loads the front page and reports how the font reached it.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @return {Promise<Object>} The font files asked for, the body's font, whether
 *                           the font loaded, and the `@font-face` rules naming it.
 */
async function frontEnd( page ) {
	const requested = [];
	const listen = ( request ) => {
		if ( /\.(woff2?|ttf|otf)(\?|$)/.test( request.url() ) ) {
			requested.push( new URL( request.url() ).pathname );
		}
	};

	page.on( 'request', listen );
	await page.goto( '/' );
	const seen = await page.evaluate( async () => {
		// Asked for by name: the page asks only once it has text to draw in the font.
		const faces = await document.fonts.load( '16px "PB Test"' );

		return {
			family: window.getComputedStyle( document.body ).fontFamily,
			loaded: faces.length === 1 && faces[ 0 ].status === 'loaded',
			rules: Array.from( document.styleSheets )
				.flatMap( ( sheet ) => {
					try {
						return Array.from( sheet.cssRules );
					} catch {
						return [];
					}
				} )
				.filter(
					( rule ) =>
						rule.constructor.name === 'CSSFontFaceRule' &&
						rule.style.fontFamily.includes( 'PB Test' )
				)
				.map( ( rule ) => rule.style.getPropertyValue( 'src' ) ),
		};
	} );
	page.off( 'request', listen );

	return { requested, ...seen };
}

test.describe( 'A font from the Font Library', () => {
	test( 'moves into the theme as it is uploaded, and the library shows it as the theme’s', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		const before = await site.themeFile( 'theme.json' );
		const library = await openFontLibrary( { admin, page, site } );
		const id = await page.evaluate( () =>
			window.wp.data
				.resolveSelect( 'core' )
				.__experimentalGetCurrentGlobalStylesId()
		);

		// The library saves the site's styles itself once the font is installed.
		await library.getByRole( 'tab', { name: 'Upload' } ).click();
		await library
			.locator( 'input[type="file"]' )
			.setInputFiles( path.join( FONTS, 'pb-test-regular.woff2' ) );
		await expect(
			library.getByText( 'Fonts were installed successfully.' )
		).toBeVisible();
		await expect(
			page.getByTestId( 'snackbar' ).filter( {
				hasText: `Saved to theme · theme.json, ${ THEME_FONT }`,
			} )
		).toBeVisible();

		// The file is in the theme, byte for byte, and theme.json declares it from there.
		expect( await site.themeFiles() ).toContain( THEME_FONT );
		const copied = await page.request.get( themeUrl( THEME_FONT ) );
		expect(
			( await copied.body() ).equals(
				fs.readFileSync( path.join( FONTS, 'pb-test-regular.woff2' ) )
			)
		).toBe( true );

		const file = await site.themeFile( 'theme.json' );
		const families = JSON.parse( file ).settings.typography.fontFamilies;
		expect( families.map( ( family ) => family.slug ) ).toEqual( [
			'system-font',
			'pb-test',
		] );
		expect( families[ 1 ].name ).toBe( 'PB Test' );
		expect( families[ 1 ].fontFace ).toEqual( [
			expect.objectContaining( {
				fontWeight: '400',
				fontStyle: 'normal',
				src: `file:./${ THEME_FONT }`,
			} ),
		] );
		expect( families[ 1 ] ).not.toHaveProperty( 'preview' );
		// Every line the file had is still there: the family was put in, and nothing else touched.
		expect( linesGone( before, file ) ).toEqual( [] );
		expect( file ).not.toContain( new URL( page.url() ).host );

		// The site's styles hold nothing; the library keeps its entry and its file.
		const stored = await requestUtils.rest( {
			path: `/wp/v2/global-styles/${ id }`,
			params: { context: 'edit' },
		} );
		expect( stored.settings ).toEqual( {} );
		expect( await site.posts( 'wp_font_family' ) ).toHaveLength( 1 );
		expect( await site.posts( 'wp_font_face' ) ).toHaveLength( 1 );

		// The library lists it as the theme's, active, and its own copy as not.
		await library.getByRole( 'tab', { name: 'Library' } ).click();
		const listed = library.getByRole( 'button', { name: /PB Test/ } );
		await expect( listed ).toHaveCount( 2 );
		await expect( listed.nth( 0 ) ).toContainText(
			/1( of |\/)1 (variants )?active/
		);
		await expect( listed.nth( 1 ) ).toContainText(
			/0( of |\/)1 (variants )?active/
		);

		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'activated on the site moves into the theme with WordPress’s own Save, and the front end loads the theme’s file', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		// Installed as the Font Library installs it, with nothing in the site's styles yet.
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
		const faces = [];
		for ( const [ weight, fixture ] of [
			[ '400', 'pb-test-regular.woff2' ],
			[ '700', 'pb-test-bold.woff2' ],
		] ) {
			const face = await requestUtils.rest( {
				method: 'POST',
				path: `/wp/v2/font-families/${ family.id }/font-faces`,
				multipart: {
					font_face_settings: JSON.stringify( {
						fontFamily: 'PB Test',
						fontWeight: weight,
						fontStyle: 'normal',
						src: 'font',
					} ),
					font: {
						name: fixture,
						mimeType: 'font/woff2',
						buffer: fs.readFileSync( path.join( FONTS, fixture ) ),
					},
				},
			} );
			faces.push( face.font_face_settings );
		}
		expect( faces[ 0 ].src ).toContain( '/uploads/fonts/' );
		expect( await site.themeFile( 'theme.json' ) ).not.toContain(
			'pb-test'
		);

		// Activated and made the site's font, as the Font Library and Typography do.
		const before = await site.themeFile( 'theme.json' );
		const id = await openSiteEditor( { admin, page } );
		await page.evaluate(
			( [ recordId, changes ] ) =>
				window.wp.data
					.dispatch( 'core' )
					.editEntityRecord(
						'root',
						'globalStyles',
						recordId,
						changes
					),
			[
				id,
				{
					settings: {
						typography: {
							fontFamilies: {
								custom: [
									{
										...family.font_family_settings,
										fontFace: faces,
									},
								],
							},
						},
					},
					styles: {
						typography: {
							fontFamily:
								'var(--wp--preset--font-family--pb-test)',
						},
					},
				},
			]
		);

		await saveInSiteEditor( page );
		await expect(
			page.getByTestId( 'snackbar' ).filter( {
				hasText: `Saved to theme · theme.json, ${ THEME_FONT }, assets/fonts/pb-test-700-normal.woff2`,
			} )
		).toBeVisible();

		const file = await site.themeFile( 'theme.json' );
		const data = JSON.parse( file );
		const declared = data.settings.typography.fontFamilies.find(
			( { slug } ) => slug === 'pb-test'
		);
		expect( declared.fontFace.map( ( face ) => face.src ) ).toEqual( [
			`file:./${ THEME_FONT }`,
			'file:./assets/fonts/pb-test-700-normal.woff2',
		] );
		expect( data.styles.typography.fontFamily ).toBe(
			'var(--wp--preset--font-family--pb-test)'
		);
		// The one line gone is the bracket a comma was put after, for the styles that follow it.
		expect( linesGone( before, file ) ).toEqual( [ ']' ] );

		const stored = await requestUtils.rest( {
			path: `/wp/v2/global-styles/${ id }`,
			params: { context: 'edit' },
		} );
		expect( stored.settings ).toEqual( {} );
		expect( stored.styles ).toEqual( {} );

		// The editor has nothing left to save and shows the font as the theme's.
		const held = await page.evaluate( ( recordId ) => {
			const core = window.wp.data.select( 'core' );

			return {
				dirty: core.hasEditsForEntityRecord(
					'root',
					'globalStyles',
					recordId
				),
				theme: core
					.__experimentalGetCurrentThemeBaseGlobalStyles()
					.settings.typography.fontFamilies.theme.map(
						( { slug } ) => slug
					),
			};
		}, id );
		expect( held.dirty ).toBe( false );
		expect( held.theme ).toContain( 'pb-test' );
		await expect( editor.canvas.locator( 'body' ) ).toHaveCSS(
			'font-family',
			/PB Test/
		);

		// The front end asks the theme for the font and the uploads folder for nothing, and
		// declares each face once.
		const front = await frontEnd( page );
		expect( front.family ).toContain( 'PB Test' );
		expect( front.loaded ).toBe( true );
		expect( front.requested ).toContain( themeUrl( THEME_FONT ) );
		for ( const requested of front.requested ) {
			expect( requested ).toContain( themeUrl( 'assets/fonts/' ) );
		}
		expect( front.rules ).toHaveLength( 2 );
		for ( const src of front.rules ) {
			expect( src ).toContain( themeUrl( 'assets/fonts/' ) );
		}

		// After a reload the Font Library has it under the theme, still active.
		const library = await openFontLibrary( { admin, page, site } );
		const listed = library.getByRole( 'button', { name: /PB Test/ } );
		await expect( listed ).toHaveCount( 2 );
		await expect( listed.nth( 0 ) ).toContainText(
			/2( of |\/)2 (variants )?active/
		);
		await expect( listed.nth( 1 ) ).toContainText(
			/0( of |\/)2 (variants )?active/
		);

		expect( await site.debugLog() ).toBe( '' );
	} );
} );
