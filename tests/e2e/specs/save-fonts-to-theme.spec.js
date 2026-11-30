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
 * What the site keeps as its styles.
 *
 * @param {Object} requestUtils The REST client.
 * @param {number} id           The id of the Global Styles.
 * @return {Promise<Object>} The record, as it is stored.
 */
function storedStyles( requestUtils, id ) {
	return requestUtils.rest( {
		path: `/wp/v2/global-styles/${ id }`,
		params: { context: 'edit' },
	} );
}

const USES_IT = {
	typography: { fontFamily: 'var(--wp--preset--font-family--pb-test)' },
};

test.describe( 'A font from the Font Library', () => {
	test( 'is the site’s while it is only installed, and moves into the theme once the styles use it', async ( {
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

		// The library saves the site's styles itself once the font is installed. Nothing
		// uses the font yet, so that save writes nothing to the theme.
		await library.getByRole( 'tab', { name: 'Upload' } ).click();
		await library
			.locator( 'input[type="file"]' )
			.setInputFiles( path.join( FONTS, 'pb-test-regular.woff2' ) );
		await expect(
			library.getByText( 'Fonts were installed successfully.' )
		).toBeVisible();
		await library.getByRole( 'tab', { name: 'Library' } ).click();
		const listed = library.getByRole( 'button', { name: /PB Test/ } );
		await expect( listed ).toHaveCount( 1 );
		await expect( listed ).toContainText(
			/1( of |\/)1 (variants )?active/
		);

		expect( await site.themeFile( 'theme.json' ) ).toBe( before );
		expect( await site.themeFiles() ).not.toContain( THEME_FONT );
		await expect(
			page
				.getByTestId( 'snackbar' )
				.filter( { hasText: 'Saved to theme' } )
		).toHaveCount( 0 );
		const installed = await storedStyles( requestUtils, id );
		expect(
			installed.settings.typography.fontFamilies.custom.map(
				( family ) => family.slug
			)
		).toEqual( [ 'pb-test' ] );

		// Chosen for the site's text, and saved with WordPress's own Save.
		await openSiteEditor( { admin, page } );
		await editStyles( page, id, { styles: USES_IT } );
		await saveInSiteEditor( page );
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
		expect( file ).not.toContain( new URL( page.url() ).host );

		// The site's styles hold nothing; the library keeps its entry and its file.
		const stored = await storedStyles( requestUtils, id );
		expect( stored.settings ).toEqual( {} );
		expect( stored.styles ).toEqual( {} );
		expect( await site.posts( 'wp_font_family' ) ).toHaveLength( 1 );
		expect( await site.posts( 'wp_font_face' ) ).toHaveLength( 1 );

		// The library lists it as the theme's, active, and its own copy as not.
		const again = await openFontLibrary( { admin, page, site } );
		const both = again.getByRole( 'button', { name: /PB Test/ } );
		await expect( both ).toHaveCount( 2 );
		await expect( both.nth( 0 ) ).toContainText(
			/1( of |\/)1 (variants )?active/
		);
		await expect( both.nth( 1 ) ).toContainText(
			/0( of |\/)1 (variants )?active/
		);

		// Turning the theme's font off there is the site's choice: the file keeps the font.
		const moved = await site.themeFile( 'theme.json' );
		await both.nth( 0 ).click();
		await again.getByRole( 'checkbox' ).first().uncheck();
		await again.getByRole( 'button', { name: 'Update' } ).click();
		await expect(
			again.getByText( 'Font family updated successfully.' )
		).toBeVisible();
		expect( await site.themeFile( 'theme.json' ) ).toBe( moved );
		expect( await site.themeFiles() ).toContain( THEME_FONT );
		const off = await storedStyles( requestUtils, id );
		expect(
			off.settings.typography.fontFamilies.theme.map(
				( family ) => family.slug
			)
		).not.toContain( 'pb-test' );

		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'that the theme’s styles already use moves as it is uploaded, and the editor says so once the library is closed', async ( {
		admin,
		page,
		site,
	} ) => {
		const theme = JSON.parse( await site.themeFile( 'theme.json' ) );
		theme.styles = {
			...theme.styles,
			elements: { h1: { typography: USES_IT.typography } },
		};
		await site.writeThemeFile(
			'theme.json',
			JSON.stringify( theme, null, '\t' ) + '\n'
		);

		const library = await openFontLibrary( { admin, page, site } );
		await library.getByRole( 'tab', { name: 'Upload' } ).click();
		await library
			.locator( 'input[type="file"]' )
			.setInputFiles( path.join( FONTS, 'pb-test-regular.woff2' ) );
		await expect(
			library.getByText( 'Fonts were installed successfully.' )
		).toBeVisible();

		// The save the library made went to the theme. Nothing is said under its window.
		await expect.poll( () => site.themeFiles() ).toContain( THEME_FONT );
		const saved = page.getByTestId( 'snackbar' ).filter( {
			hasText: `Saved to theme · theme.json, ${ THEME_FONT }`,
		} );
		await expect( saved ).toHaveCount( 0 );

		await library.getByRole( 'tab', { name: 'Library' } ).click();
		const listed = library.getByRole( 'button', { name: /PB Test/ } );
		await expect( listed ).toHaveCount( 2 );
		await expect( listed.nth( 0 ) ).toContainText(
			/1( of |\/)1 (variants )?active/
		);

		await page.keyboard.press( 'Escape' );
		await expect( library ).toBeHidden();
		await expect( saved ).toBeVisible();

		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'of the theme’s, turned off while a style variation is the site’s styles, is off in the site’s list and nowhere else', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		const face = ( family, weight ) => ( {
			fontFamily: family,
			fontWeight: weight,
			fontStyle: 'normal',
			src: [
				`file:./assets/fonts/${ family.toLowerCase() }-${ weight }-normal.woff2`,
			],
		} );
		const alpha = {
			name: 'Alpha',
			slug: 'alpha',
			fontFamily: 'Alpha, sans-serif',
			fontFace: [ face( 'Alpha', '400' ), face( 'Alpha', '700' ) ],
		};
		const beta = {
			name: 'Beta',
			slug: 'beta',
			fontFamily: 'Beta, serif',
			fontFace: [ face( 'Beta', '400' ) ],
		};
		const night = {
			$schema: 'https://schemas.wp.org/trunk/theme.json',
			version: 3,
			title: 'Night',
			settings: {
				color: {
					palette: [
						{ slug: 'base', color: '#000000', name: 'Base' },
					],
				},
				typography: { fontFamilies: [ alpha, beta ] },
			},
			styles: {
				color: { background: 'var(--wp--preset--color--base)' },
				typography: {
					fontFamily: 'var(--wp--preset--font-family--beta)',
				},
			},
		};
		const nightText = JSON.stringify( night, null, '\t' ) + '\n';
		await site.writeThemeFile( 'styles/night.json', nightText );
		const themeJson = await site.themeFile( 'theme.json' );

		// Night is the site's styles, stored as WordPress stores a variation that was
		// picked, from before the switch came on.
		await admin.visitSiteEditor();
		const id = await page.evaluate( () =>
			window.wp.data
				.resolveSelect( 'core' )
				.__experimentalGetCurrentGlobalStylesId()
		);
		await site.setSaveToTheme( false );
		await requestUtils.rest( {
			method: 'PUT',
			path: `/wp/v2/global-styles/${ id }`,
			data: {
				settings: {
					color: { palette: { theme: night.settings.color.palette } },
					typography: { fontFamilies: { theme: [ alpha, beta ] } },
				},
				styles: night.styles,
			},
		} );
		await site.setSaveToTheme( true );

		// Alpha is turned off in the Font Library, which saves the site's styles itself.
		const library = await openFontLibrary( { admin, page, site } );
		await library.getByRole( 'button', { name: /^Alpha/ } ).click();
		await library.getByRole( 'checkbox' ).first().uncheck();
		await library.getByRole( 'button', { name: 'Update' } ).click();
		await expect(
			library.getByText( 'Font family updated successfully.' )
		).toBeVisible();

		// Neither file lost the font, and the site's list is Beta as Beta is.
		expect( await site.themeFile( 'styles/night.json' ) ).toBe( nightText );
		expect( await site.themeFile( 'theme.json' ) ).toBe( themeJson );
		const stored = await storedStyles( requestUtils, id );
		expect(
			stored.settings.typography.fontFamilies.theme.map( ( family ) => [
				family.slug,
				family.fontFace.map(
					( { fontFamily, fontWeight } ) =>
						`${ fontFamily } ${ fontWeight }`
				),
			] )
		).toEqual( [ [ 'beta', [ 'Beta 400' ] ] ] );

		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'added while a style variation with no fonts of its own is the site’s styles joins the fonts the variation shows', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		// The theme has two fonts and gives a third, not yet installed, to its headings.
		const theme = JSON.parse( await site.themeFile( 'theme.json' ) );
		theme.settings.typography.fontFamilies = [
			{ name: 'Alpha', slug: 'alpha', fontFamily: 'Alpha, sans-serif' },
			{ name: 'Beta', slug: 'beta', fontFamily: 'Beta, serif' },
		];
		theme.styles = {
			typography: { fontFamily: 'var(--wp--preset--font-family--alpha)' },
			elements: { h1: { typography: USES_IT.typography } },
		};
		const themeText = JSON.stringify( theme, null, '\t' ) + '\n';
		await site.writeThemeFile( 'theme.json', themeText );
		const night = {
			version: 3,
			title: 'Night',
			settings: {
				color: {
					palette: [
						{ slug: 'base', color: '#000000', name: 'Base' },
					],
				},
			},
			styles: {
				color: { background: 'var(--wp--preset--color--base)' },
				typography: { lineHeight: '1.7' },
			},
		};
		await site.writeThemeFile(
			'styles/night.json',
			JSON.stringify( night, null, '\t' ) + '\n'
		);

		// Night is the site's styles, from before the switch came on.
		await admin.visitSiteEditor();
		const id = await page.evaluate( () =>
			window.wp.data
				.resolveSelect( 'core' )
				.__experimentalGetCurrentGlobalStylesId()
		);
		await site.setSaveToTheme( false );
		await requestUtils.rest( {
			method: 'PUT',
			path: `/wp/v2/global-styles/${ id }`,
			data: {
				settings: {
					color: { palette: { theme: night.settings.color.palette } },
				},
				styles: night.styles,
			},
		} );
		await site.setSaveToTheme( true );

		const library = await openFontLibrary( { admin, page, site } );
		await library.getByRole( 'tab', { name: 'Upload' } ).click();
		await library
			.locator( 'input[type="file"]' )
			.setInputFiles( path.join( FONTS, 'pb-test-regular.woff2' ) );
		await expect(
			library.getByText( 'Fonts were installed successfully.' )
		).toBeVisible();
		await expect.poll( () => site.themeFiles() ).toContain( THEME_FONT );

		// The variation's new list starts from theme.json's, which it stands in place of.
		const written = JSON.parse(
			await site.themeFile( 'styles/night.json' )
		).settings.typography.fontFamilies;
		expect( written.map( ( family ) => family.slug ) ).toEqual( [
			'alpha',
			'beta',
			'pb-test',
		] );
		expect( await site.themeFile( 'theme.json' ) ).toBe( themeText );

		const front = await ( await page.request.get( '/' ) ).text();
		expect( front ).toContain( '--wp--preset--font-family--alpha:' );
		expect( front ).toContain( '--wp--preset--font-family--pb-test:' );
		expect( front ).toContain( themeUrl( THEME_FONT ) );

		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'that the styles use moves with WordPress’s own Save, one that they do not stays, and the front end loads the theme’s file', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		// Installed as the Font Library installs them, with nothing in the site's styles yet.
		const install = async ( name, slug, files ) => {
			const family = await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/font-families',
				multipart: {
					font_family_settings: JSON.stringify( {
						name,
						slug,
						fontFamily: `"${ name }", sans-serif`,
					} ),
				},
			} );
			const faces = [];
			for ( const [ weight, fixture ] of files ) {
				const face = await requestUtils.rest( {
					method: 'POST',
					path: `/wp/v2/font-families/${ family.id }/font-faces`,
					multipart: {
						font_face_settings: JSON.stringify( {
							fontFamily: name,
							fontWeight: weight,
							fontStyle: 'normal',
							src: 'font',
						} ),
						font: {
							name: `${ slug }-${ fixture }`,
							mimeType: 'font/woff2',
							buffer: fs.readFileSync(
								path.join( FONTS, fixture )
							),
						},
					},
				} );
				faces.push( face.font_face_settings );
			}

			return { ...family.font_family_settings, fontFace: faces };
		};
		const used = await install( 'PB Test', 'pb-test', [
			[ '400', 'pb-test-regular.woff2' ],
			[ '700', 'pb-test-bold.woff2' ],
		] );
		const tried = await install( 'PB Other', 'pb-other', [
			[ '400', 'pb-test-bold.woff2' ],
		] );
		expect( used.fontFace[ 0 ].src ).toContain( '/uploads/fonts/' );

		// Both activated, and one made the site's font, as the Font Library and Typography do.
		const before = await site.themeFile( 'theme.json' );
		const id = await openSiteEditor( { admin, page } );
		await editStyles( page, id, {
			settings: {
				typography: { fontFamilies: { custom: [ used, tried ] } },
			},
			styles: USES_IT,
		} );

		await saveInSiteEditor( page );
		await expect(
			page.getByTestId( 'snackbar' ).filter( {
				hasText: `Saved to theme · theme.json, ${ THEME_FONT }, assets/fonts/pb-test-700-normal.woff2`,
			} )
		).toBeVisible();

		const file = await site.themeFile( 'theme.json' );
		const data = JSON.parse( file );
		expect(
			data.settings.typography.fontFamilies.map( ( { slug } ) => slug )
		).toEqual( [ 'system-font', 'pb-test' ] );
		expect(
			data.settings.typography.fontFamilies[ 1 ].fontFace.map(
				( face ) => face.src
			)
		).toEqual( [
			`file:./${ THEME_FONT }`,
			'file:./assets/fonts/pb-test-700-normal.woff2',
		] );
		expect( data.styles.typography.fontFamily ).toBe(
			USES_IT.typography.fontFamily
		);
		// Nothing the file had is gone but lines a comma was put after.
		expect(
			linesGone( before, file ).filter(
				( line ) => ! [ ']', '}' ].includes( line )
			)
		).toEqual( [] );
		expect(
			( await site.themeFiles() ).filter( ( name ) =>
				name.startsWith( 'assets/fonts/' )
			)
		).toEqual( [ THEME_FONT, 'assets/fonts/pb-test-700-normal.woff2' ] );

		// The font nothing uses is still the site's, and nothing else is.
		const stored = await storedStyles( requestUtils, id );
		expect( stored.styles ).toEqual( {} );
		expect( Object.keys( stored.settings ) ).toEqual( [ 'typography' ] );
		expect( stored.settings.typography ).toEqual( {
			fontFamilies: {
				custom: [
					expect.objectContaining( {
						slug: 'pb-other',
						fontFace: tried.fontFace,
					} ),
				],
			},
		} );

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

test.describe( 'A color added while a style variation is the site’s styles', () => {
	test( 'joins the palette the variation shows, where the variation has none of its own', async ( {
		admin,
		page,
		requestUtils,
		site,
	} ) => {
		// The theme's own styles use its palette; the variation says nothing of colors' presets.
		const theme = JSON.parse( await site.themeFile( 'theme.json' ) );
		theme.settings.color = {
			palette: [
				{ slug: 'base', color: '#ffffff', name: 'Base' },
				{ slug: 'contrast', color: '#111111', name: 'Contrast' },
			],
		};
		theme.styles = {
			color: { text: 'var(--wp--preset--color--contrast)' },
		};
		const themeText = JSON.stringify( theme, null, '\t' ) + '\n';
		await site.writeThemeFile( 'theme.json', themeText );
		const plain = {
			version: 3,
			title: 'Plain',
			styles: {
				color: { background: '#fafafa' },
				typography: { lineHeight: '1.5' },
			},
		};
		await site.writeThemeFile(
			'styles/plain.json',
			JSON.stringify( plain, null, '\t' ) + '\n'
		);

		// Plain is the site's styles, from before the switch came on.
		await admin.visitSiteEditor();
		const stylesId = await page.evaluate( () =>
			window.wp.data
				.resolveSelect( 'core' )
				.__experimentalGetCurrentGlobalStylesId()
		);
		await site.setSaveToTheme( false );
		await requestUtils.rest( {
			method: 'PUT',
			path: `/wp/v2/global-styles/${ stylesId }`,
			data: { settings: {}, styles: plain.styles },
		} );
		await site.setSaveToTheme( true );

		// A color of the person's own, added as the Styles panel adds one, and saved.
		const id = await openSiteEditor( { admin, page } );
		expect( id ).toBe( stylesId );
		await editStyles( page, id, {
			settings: {
				color: {
					palette: {
						custom: [
							{ slug: 'mine', color: '#abcdef', name: 'Mine' },
						],
					},
				},
			},
		} );
		await saveInSiteEditor( page );
		await expect(
			page.getByTestId( 'snackbar' ).filter( {
				hasText: 'Saved to theme · styles/plain.json',
			} )
		).toBeVisible();

		// The variation's new palette holds theme.json's colors and then the new one.
		const written = JSON.parse(
			await site.themeFile( 'styles/plain.json' )
		).settings.color.palette;
		expect( written ).toEqual( [
			...theme.settings.color.palette,
			{ slug: 'mine', color: '#abcdef', name: 'Mine' },
		] );
		expect( await site.themeFile( 'theme.json' ) ).toBe( themeText );

		// So the text is still the color theme.json's styles give it.
		await page.goto( '/' );
		await expect( page.locator( 'body' ) ).toHaveCSS(
			'color',
			'rgb(17, 17, 17)'
		);

		expect( await site.debugLog() ).toBe( '' );
	} );
} );
