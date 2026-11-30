const { test, expect, skipUnlessWordPress } = require( '../support' );

const FILE = 'patterns/copyright-line.php';
const SLUG = 'simple-theme/copyright-line';
const TITLE = 'Copyright Line';
const PROGRAM = `<?php
/**
 * Title: ${ TITLE }
 * Slug: ${ SLUG }
 * Categories: text
 */
$year = gmdate( 'Y' );
?>
<!-- wp:paragraph -->
<p>© <?php echo esc_html( $year ); ?> The Studio</p>
<!-- /wp:paragraph -->
`;
const NOTICE = 'This pattern’s file contains PHP';
const YEAR = String( new Date().getUTCFullYear() );

test.describe( 'A theme pattern whose file is a program', () => {
	test.beforeEach( async ( { site } ) => {
		await site.writeThemeFile( FILE, PROGRAM );
	} );

	test( 'opens with what it renders, says why it is not saved, and takes Save away', async ( {
		page,
		patternBuilder,
		site,
	} ) => {
		await patternBuilder.visit();
		await patternBuilder.select( TITLE );
		await expect( patternBuilder.details ).toContainText( NOTICE );

		await patternBuilder.editFromBrowser( TITLE );
		await expect(
			patternBuilder.canvas.getByText( `© ${ YEAR } The Studio` )
		).toBeVisible();
		await expect( page.getByText( NOTICE ).first() ).toBeVisible();

		await patternBuilder.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.first()
			.click();
		await page.keyboard.type( ' Changed.' );
		await expect(
			page
				.getByRole( 'region', { name: 'Editor top bar' } )
				.getByRole( 'button', { name: 'Save', exact: true } )
		).toBeDisabled();

		expect( await site.themeFile( FILE ) ).toBe( PROGRAM );
		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'is not duplicated, and the reason is given', async ( {
		patternBuilder,
		site,
	} ) => {
		const files = await site.themeFiles();

		await patternBuilder.visit();
		await patternBuilder.select( TITLE );
		await patternBuilder.action( 'Duplicate' );

		await expect(
			patternBuilder.snackbar( 'will not duplicate it' )
		).toBeVisible();
		expect( await site.themeFiles() ).toEqual( files );
		expect( await site.themeFile( FILE ) ).toBe( PROGRAM );
	} );

	test( 'is placed in a template part that is saved, and stays a reference to the file', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		const part = `<!-- wp:paragraph -->
<p>Header tagline</p>
<!-- /wp:paragraph -->

<!-- wp:pattern {"slug":"${ SLUG }"} /-->
`;
		await site.writeThemeFile( 'parts/header.html', part );
		await site.setSaveToTheme( true );

		await admin.visitSiteEditor( {
			postId: 'simple-theme//header',
			postType: 'wp_template_part',
			canvas: 'edit',
		} );
		await expect(
			editor.canvas.getByText( `© ${ YEAR } The Studio` )
		).toBeVisible();
		await editor.canvas
			.getByRole( 'document', { name: 'Block: Paragraph' } )
			.filter( { hasText: 'Header tagline' } )
			.fill( 'A new tagline' );

		await page
			.getByRole( 'region', { name: 'Editor top bar' } )
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();
		const panelSave = page
			.getByRole( 'region', { name: /(Editor publish|Save panel)/ } )
			.getByRole( 'button', { name: 'Save', exact: true } );
		const saved = page
			.getByTestId( 'snackbar' )
			.filter( { hasText: 'Saved to theme' } );
		await expect( panelSave.or( saved ).first() ).toBeVisible();
		if ( await panelSave.isVisible() ) {
			await panelSave.click();
		}
		await expect( saved ).toBeVisible();

		expect( await site.themeFile( 'parts/header.html' ) ).toBe(
			part.replace( 'Header tagline', 'A new tagline' )
		);
		expect( await site.themeFile( FILE ) ).toBe( PROGRAM );
		expect( await site.posts( 'wp_template_part' ) ).toEqual( [] );
		expect( await site.debugLog() ).toBe( '' );
	} );

	test.describe( 'on WordPress 7.2', () => {
		skipUnlessWordPress( '>= 7.2' );

		test( 'is renamed with its Title line alone, the code left as it was', async ( {
			page,
			patternBuilder,
			site,
		} ) => {
			await patternBuilder.visitSiteEditorPatterns();
			await patternBuilder.siteEditorPatternAction( TITLE, 'Rename…' );
			const rename = page.getByRole( 'dialog', { name: 'Rename' } );
			await rename.getByLabel( 'Name' ).fill( 'Small Print' );
			await rename
				.getByRole( 'button', { name: 'Save', exact: true } )
				.click();

			await expect(
				patternBuilder.snackbar( 'Name updated' )
			).toBeVisible();
			expect( await site.themeFile( FILE ) ).toBe(
				PROGRAM.replace( `Title: ${ TITLE }`, 'Title: Small Print' )
			);
		} );
	} );
} );
