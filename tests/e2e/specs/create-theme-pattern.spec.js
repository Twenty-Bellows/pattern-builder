const path = require( 'path' );
const { test, expect } = require( '../support' );

const fixture = ( name ) =>
	path.resolve( __dirname, '../fixtures/create-theme-pattern-' + name );
const PHOTO = fixture( 'photo.png' );
const CLIP = fixture( 'clip.mp4' );
const GUIDE = fixture( 'guide.pdf' );

/**
 * A page holding one group to make a pattern of: a heading, a paragraph that links to
 * another page of the site, and an image, a video and a download from the media library.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils Authenticated REST client.
 * @return {Promise<Object>} The page, the page it links to, and the image.
 */
async function aPageWithASection( requestUtils ) {
	const media = await requestUtils.uploadMedia( PHOTO );
	const clip = await requestUtils.uploadMedia( CLIP );
	const guide = await requestUtils.uploadMedia( GUIDE );
	const about = await requestUtils.createPage( {
		title: 'About',
		status: 'publish',
		content:
			'<!-- wp:paragraph -->\n<p>About us.</p>\n<!-- /wp:paragraph -->',
	} );
	const landing = await requestUtils.createPage( {
		title: 'Landing',
		status: 'publish',
		content: `<!-- wp:paragraph -->
<p>Before the section.</p>
<!-- /wp:paragraph -->

<!-- wp:group {"layout":{"type":"constrained"}} -->
<div class="wp-block-group"><!-- wp:heading -->
<h2 class="wp-block-heading">A section built on a page</h2>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>Read <a href="${ about.link }" data-type="page" data-id="${ about.id }">about us</a> first.</p>
<!-- /wp:paragraph -->

<!-- wp:image {"id":${ media.id },"sizeSlug":"full","linkDestination":"none"} -->
<figure class="wp-block-image size-full"><img src="${ media.source_url }" alt="A gradient" class="wp-image-${ media.id }"/></figure>
<!-- /wp:image -->

<!-- wp:video {"id":${ clip.id }} -->
<figure class="wp-block-video"><video controls src="${ clip.source_url }"></video></figure>
<!-- /wp:video -->

<!-- wp:file {"id":${ guide.id },"href":"${ guide.source_url }"} -->
<div class="wp-block-file"><a id="wp-block-file--media-guide" href="${ guide.source_url }">The guide</a><a href="${ guide.source_url }" class="wp-block-file__button wp-element-button" download aria-describedby="wp-block-file--media-guide">Download</a></div>
<!-- /wp:file --></div>
<!-- /wp:group -->`,
	} );

	return { landing, about, media };
}

/**
 * What a visitor reads on a page: the words of its content, where its links go, and how
 * many images it shows, whatever the markup around them.
 *
 * @param {import('@playwright/test').Page} page The browser page.
 * @param {string}                          url  The page's address.
 * @return {Promise<Object>} `text`, `links` and `images`.
 */
async function whatAVisitorReads( page, url ) {
	await page.goto( url );

	return page.locator( '.wp-block-post-content' ).evaluate( ( content ) => ( {
		text: content.innerText.replace( /\s+/g, ' ' ).trim(),
		links: Array.from( content.querySelectorAll( 'a' ) ).map(
			( link ) => link.href
		),
		images: content.querySelectorAll( 'img' ).length,
		media: Array.from(
			content.querySelectorAll( 'img, video, audio, a[download]' )
		).map( ( element ) => element.src || element.href ),
		broken: Array.from( content.querySelectorAll( 'img' ) ).filter(
			( image ) => ! image.complete || image.naturalWidth === 0
		).length,
	} ) );
}

/**
 * The blocks in the editor that it would mark as invalid, and what the canvas shows in
 * place of one.
 *
 * @param {import('@playwright/test').Page} page The browser page.
 * @return {Promise<string[]>} Their names.
 */
function invalidBlocks( page ) {
	return page.evaluate( () => {
		const walk = ( blocks ) =>
			blocks.flatMap( ( block ) => [
				...( block.isValid ? [] : [ block.name ] ),
				...walk( block.innerBlocks ),
			] );

		return walk( window.wp.data.select( 'core/block-editor' ).getBlocks() );
	} );
}

/**
 * Opens the Options menu of the group on the page and chooses an item.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').Editor} editor The editor.
 * @param {string}                                                item   The item's label.
 */
async function chooseForTheGroup( editor, item ) {
	await editor.selectBlocks(
		editor.canvas.getByRole( 'document', { name: 'Block: Group' } )
	);
	await editor.clickBlockOptionsMenuItem( item );
}

test.describe( 'Create theme pattern', () => {
	test( 'turns blocks on a page into a synced theme pattern, and the page reads the same', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		const { landing, about } = await aPageWithASection( requestUtils );
		const before = await whatAVisitorReads( page, landing.link );

		expect( before.images ).toBe( 1 );
		expect( before.text ).toContain( 'A section built on a page' );

		await admin.editPost( landing.id );
		await chooseForTheGroup( editor, 'Create theme pattern' );

		const dialog = page.getByRole( 'dialog', {
			name: 'Create theme pattern',
		} );
		const add = dialog.getByRole( 'button', { name: 'Add', exact: true } );

		// Exactly two fields, and nothing to add until there is a name.
		await expect( dialog.getByRole( 'textbox' ) ).toHaveCount( 1 );
		await expect( dialog.getByRole( 'checkbox' ) ).toHaveCount( 1 );
		await expect(
			dialog.getByRole( 'checkbox', { name: 'Synced' } )
		).toBeChecked();
		await expect( add ).toBeDisabled();
		await expect(
			dialog.getByRole( 'button', { name: 'Cancel' } )
		).toBeVisible();

		await dialog
			.getByRole( 'textbox', { name: 'Name' } )
			.fill( 'Landing Section' );
		await add.click();

		await expect(
			page.getByTestId( 'snackbar' ).filter( {
				hasText: 'Synced theme pattern created: Landing Section',
			} )
		).toBeVisible();
		await expect( dialog ).toBeHidden();

		// The file: named from the title, synced, and holding nothing of this site's.
		const file = await site.themeFile( 'patterns/landing-section.php' );

		expect( file ).toContain( ' * Title: Landing Section' );
		expect( file ).toContain( ' * Slug: simple-theme/landing-section' );
		expect( file ).toContain( ' * Synced: yes' );
		expect( file ).toContain( 'A section built on a page' );
		expect( file ).not.toContain( new URL( landing.link ).host );
		expect( file ).not.toMatch( /wp-image-\d|data-id=|"id":/ );
		expect( file ).toContain(
			"<?php echo esc_url( home_url( '/about/' ) ); ?>"
		);
		expect( file ).toContain(
			"<?php echo esc_url( get_theme_file_uri( 'assets/images/create-theme-pattern-photo.png' ) ); ?>"
		);
		expect( file ).toContain(
			'<video controls src="<?php echo esc_url( get_theme_file_uri( \'assets/media/create-theme-pattern-clip.mp4\' ) ); ?>">'
		);
		expect( file ).toContain(
			'{"href":"<?php echo esc_url( get_theme_file_uri( \'assets/media/create-theme-pattern-guide.pdf\' ) ); ?>"}'
		);
		expect( await site.themeFiles() ).toEqual(
			expect.arrayContaining( [
				'assets/images/create-theme-pattern-photo.png',
				'assets/media/create-theme-pattern-clip.mp4',
				'assets/media/create-theme-pattern-guide.pdf',
			] )
		);

		// The page: an instance where the blocks were, and nothing the editor calls invalid.
		await expect
			.poll( () => editor.getEditedPostContent() )
			.toContain(
				'<!-- wp:pattern {"slug":"simple-theme/landing-section"} /-->'
			);
		expect( await editor.getEditedPostContent() ).not.toContain(
			'wp:group'
		);
		await expect(
			editor.canvas.getByText( 'A section built on a page' )
		).toBeVisible();
		expect( await invalidBlocks( page ) ).toEqual( [] );
		await expect(
			editor.canvas.locator( '.block-editor-warning' )
		).toHaveCount( 0 );

		// Usable straight away: the inserter reads its patterns from this list.
		expect(
			await page.evaluate( () =>
				window.wp.data
					.select( 'core' )
					.getBlockPatterns()
					.map( ( pattern ) => pattern.name )
			)
		).toContain( 'simple-theme/landing-section' );

		await page
			.getByRole( 'region', { name: 'Editor top bar' } )
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();
		await expect(
			page.getByTestId( 'snackbar' ).filter( { hasText: 'Page updated' } )
		).toBeVisible();

		const after = await whatAVisitorReads( page, landing.link );

		expect( after.text ).toBe( before.text );
		expect( after.images ).toBe( before.images );
		expect( after.broken ).toBe( 0 );
		expect( after.links ).toHaveLength( before.links.length );
		expect( after.links ).toContain( about.link );
		// The same files, from the theme now: nothing is left in the media library's care.
		expect( after.media ).toHaveLength( before.media.length );
		for ( const address of after.media ) {
			expect( address ).toContain( '/themes/simple-theme/assets/' );
		}

		// Opened again, the editor reads the file and the page as they were written.
		await admin.editPost( landing.id );
		await expect(
			editor.canvas.getByText( 'A section built on a page' )
		).toBeVisible();
		expect( await editor.getEditedPostContent() ).toContain(
			'<!-- wp:pattern {"slug":"simple-theme/landing-section"} /-->'
		);
		expect( await invalidBlocks( page ) ).toEqual( [] );
		await expect(
			editor.canvas.locator( '.block-editor-warning' )
		).toHaveCount( 0 );
		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'opens clean in its own editor, and Undo on the page brings the blocks back', async ( {
		admin,
		editor,
		page,
		pageUtils,
		patternBuilder,
		requestUtils,
		site,
	} ) => {
		const { landing } = await aPageWithASection( requestUtils );

		await admin.editPost( landing.id );
		await chooseForTheGroup( editor, 'Create theme pattern' );

		const dialog = page.getByRole( 'dialog', {
			name: 'Create theme pattern',
		} );
		await dialog.getByRole( 'textbox', { name: 'Name' } ).fill( 'Undone' );
		// Enter in the field is Add.
		await page.keyboard.press( 'Enter' );
		await expect
			.poll( () => editor.getEditedPostContent() )
			.toContain( '<!-- wp:pattern {"slug":"simple-theme/undone"} /-->' );

		await pageUtils.pressKeys( 'primary+z' );

		await expect
			.poll( () => editor.getEditedPostContent() )
			.toContain( '<!-- wp:group {"layout":{"type":"constrained"}} -->' );
		expect( await editor.getEditedPostContent() ).not.toContain(
			'wp:pattern'
		);
		// The file is the theme's now, and stays.
		expect( await site.themeFile( 'patterns/undone.php' ) ).toContain(
			'Title: Undone'
		);

		// The pattern itself, read back from its file by its own editor.
		await patternBuilder.edit( 'simple-theme/undone' );
		await expect(
			patternBuilder.canvas.getByRole( 'img', { name: 'A gradient' } )
		).toBeVisible();
		expect( await invalidBlocks( page ) ).toEqual( [] );
		await expect(
			patternBuilder.canvas.locator( '.block-editor-warning' )
		).toHaveCount( 0 );
	} );

	test( 'with Synced off, writes the pattern and leaves the blocks on the page', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		const { landing } = await aPageWithASection( requestUtils );

		await admin.editPost( landing.id );
		await chooseForTheGroup( editor, 'Create theme pattern' );

		const dialog = page.getByRole( 'dialog', {
			name: 'Create theme pattern',
		} );
		await dialog
			.getByRole( 'textbox', { name: 'Name' } )
			.fill( 'Starting Point' );
		await dialog.getByRole( 'checkbox', { name: 'Synced' } ).uncheck();
		await dialog
			.getByRole( 'button', { name: 'Add', exact: true } )
			.click();

		await expect(
			page.getByTestId( 'snackbar' ).filter( {
				hasText: 'Unsynced theme pattern created: Starting Point',
			} )
		).toBeVisible();

		const file = await site.themeFile( 'patterns/starting-point.php' );

		expect( file ).toContain( ' * Title: Starting Point' );
		expect( file ).not.toContain( 'Synced:' );
		expect( file ).not.toMatch( /wp-image-\d|data-id=|"id":/ );

		// The page keeps its own blocks, image and all.
		const content = await editor.getEditedPostContent();

		expect( content ).not.toContain( 'wp:pattern' );
		expect( content ).toContain( 'A section built on a page' );
		expect( content ).toMatch( /<!-- wp:image \{"id":\d+,/ );
		expect( await invalidBlocks( page ) ).toEqual( [] );

		// As WordPress does for its own unsynced pattern: nothing before 7.2, and since
		// then the block says which pattern it was made into.
		if ( site.isWordPress( '>= 7.2' ) ) {
			expect( content ).toContain(
				'"metadata":{"patternName":"simple-theme/starting-point","name":"Starting Point"}'
			);
		} else {
			expect( content ).toContain(
				'<!-- wp:group {"layout":{"type":"constrained"}} -->'
			);
		}

		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'says in the dialog why blocks that place a site pattern were not saved', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		const sitePattern = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/blocks',
			data: {
				title: 'Kept on the site',
				status: 'publish',
				content:
					'<!-- wp:paragraph -->\n<p>From the database.</p>\n<!-- /wp:paragraph -->',
			},
		} );
		const landing = await requestUtils.createPage( {
			title: 'Landing',
			status: 'publish',
			content: `<!-- wp:group {"layout":{"type":"constrained"}} -->
<div class="wp-block-group"><!-- wp:block {"ref":${ sitePattern.id }} /--></div>
<!-- /wp:group -->`,
		} );

		await admin.editPost( landing.id );
		await chooseForTheGroup( editor, 'Create theme pattern' );

		const dialog = page.getByRole( 'dialog', {
			name: 'Create theme pattern',
		} );
		await dialog.getByRole( 'textbox', { name: 'Name' } ).fill( 'Refused' );
		await dialog
			.getByRole( 'button', { name: 'Add', exact: true } )
			.click();

		await expect( dialog ).toContainText(
			'These blocks include “Kept on the site”, a pattern kept in this site’s database.'
		);
		// Still open, with the name still there to try again with.
		await expect(
			dialog.getByRole( 'textbox', { name: 'Name' } )
		).toHaveValue( 'Refused' );
		expect( await site.themeFile( 'patterns/refused.php' ) ).toBeNull();
		expect( await editor.getEditedPostContent() ).toContain( 'wp:group' );
	} );

	test( 'says what was removed when the pattern can show something else', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		const menu = await requestUtils.createNavigationMenu( {
			title: 'Main menu',
			content:
				'<!-- wp:navigation-link {"label":"Elsewhere","url":"https://wordpress.org","kind":"custom"} /-->',
		} );
		const landing = await requestUtils.createPage( {
			title: 'Landing',
			status: 'publish',
			content: `<!-- wp:group {"layout":{"type":"constrained"}} -->
<div class="wp-block-group"><!-- wp:navigation {"ref":${ menu.id }} /--></div>
<!-- /wp:group -->`,
		} );

		await admin.editPost( landing.id );
		await chooseForTheGroup( editor, 'Create theme pattern' );

		const dialog = page.getByRole( 'dialog', {
			name: 'Create theme pattern',
		} );
		await dialog.getByRole( 'textbox', { name: 'Name' } ).fill( 'Header' );
		await dialog
			.getByRole( 'button', { name: 'Add', exact: true } )
			.click();

		// A notice, since it is more than a snackbar holds; its markup differs by version.
		await expect(
			page
				.getByText( 'Undo puts the blocks back.' )
				.filter( { visible: true } )
				.first()
		).toContainText(
			'A Navigation block named one of this site’s menus by its database ID.'
		);
		expect( await site.themeFile( 'patterns/header.php' ) ).toContain(
			'<!-- wp:navigation /-->'
		);
	} );

	test( 'sits beside WordPress’s own Create pattern, which still makes a site pattern', async ( {
		admin,
		editor,
		page,
		requestUtils,
		site,
	} ) => {
		const { landing } = await aPageWithASection( requestUtils );
		const themeFiles = await site.themeFiles();

		await admin.editPost( landing.id );
		await editor.selectBlocks(
			editor.canvas.getByRole( 'document', { name: 'Block: Group' } )
		);
		await editor.clickBlockToolbarButton( 'Options' );

		const menu = page.getByRole( 'menu', { name: 'Options' } );

		await expect(
			menu.getByRole( 'menuitem', {
				name: 'Create theme pattern',
				exact: true,
			} )
		).toBeVisible();
		await menu
			.getByRole( 'menuitem', { name: 'Create pattern', exact: true } )
			.click();

		// WordPress's own dialog, which asks for categories as well.
		const dialog = page.getByRole( 'dialog' ).filter( {
			has: page.getByRole( 'combobox', { name: 'Categories' } ),
		} );
		await dialog
			.getByRole( 'textbox', { name: 'Name' } )
			.fill( 'A site pattern' );
		await dialog
			.getByRole( 'button', { name: 'Add', exact: true } )
			.click();

		await expect(
			page.getByTestId( 'snackbar' ).filter( {
				hasText: 'Synced pattern created: A site pattern',
			} )
		).toBeVisible();

		const sitePatterns = await requestUtils.rest( {
			path: '/wp/v2/blocks',
		} );

		expect( sitePatterns.map( ( pattern ) => pattern.title.raw ) ).toEqual(
			[ 'A site pattern' ]
		);
		expect( await editor.getEditedPostContent() ).toContain(
			`<!-- wp:block {"ref":${ sitePatterns[ 0 ].id }} /-->`
		);
		// Nothing was written to the theme.
		expect( await site.themeFiles() ).toEqual( themeFiles );
	} );

	test( 'is offered for several blocks at once, and not for what is already a pattern', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const landing = await requestUtils.createPage( {
			title: 'Landing',
			status: 'publish',
			content: `<!-- wp:paragraph -->
<p>One.</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p>Two.</p>
<!-- /wp:paragraph -->

<!-- wp:pattern {"slug":"simple-theme/theme-synced-pattern"} /-->`,
		} );

		await admin.editPost( landing.id );

		const paragraphs = editor.canvas.getByRole( 'document', {
			name: 'Block: Paragraph',
		} );
		const menu = page.getByRole( 'menu', { name: 'Options' } );
		const item = menu.getByRole( 'menuitem', {
			name: 'Create theme pattern',
			exact: true,
		} );

		await editor.selectBlocks( paragraphs.nth( 0 ), paragraphs.nth( 1 ) );
		await editor.clickBlockToolbarButton( 'Options' );
		await expect( item ).toBeVisible();
		await item.click();

		const dialog = page.getByRole( 'dialog', {
			name: 'Create theme pattern',
		} );
		await dialog.getByRole( 'textbox', { name: 'Name' } ).fill( 'A pair' );
		await dialog
			.getByRole( 'button', { name: 'Add', exact: true } )
			.click();

		await expect
			.poll( () => editor.getEditedPostContent() )
			.toContain( '<!-- wp:pattern {"slug":"simple-theme/a-pair"} /-->' );
		expect( await editor.getEditedPostContent() ).not.toContain( 'One.' );

		// An instance of a theme pattern is a pattern already.
		await page.evaluate( () => {
			const { getBlocks } = window.wp.data.select( 'core/block-editor' );
			const instance = getBlocks().find(
				( block ) =>
					block.attributes.slug ===
					'simple-theme/theme-synced-pattern'
			);

			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( instance.clientId );
		} );
		await editor.clickBlockToolbarButton( 'Options' );
		await expect( menu ).toBeVisible();
		await expect( item ).toHaveCount( 0 );
	} );

	test( 'is in the pattern editor’s Options menu too', async ( {
		editor,
		page,
		patternBuilder,
	} ) => {
		await patternBuilder.edit( 'simple-theme/theme-unsynced-pattern' );
		await editor.selectBlocks(
			patternBuilder.canvas
				.getByRole( 'document', { name: 'Block: Heading' } )
				.first()
		);
		await editor.clickBlockToolbarButton( 'Options' );

		await expect(
			page
				.getByRole( 'menu', { name: 'Options' } )
				.getByRole( 'menuitem', {
					name: 'Create theme pattern',
					exact: true,
				} )
		).toBeVisible();
	} );

	test( 'makes a pattern of a template’s blocks in the Site Editor', async ( {
		admin,
		editor,
		page,
		site,
	} ) => {
		await admin.visitSiteEditor( {
			postId: 'simple-theme//index',
			postType: 'wp_template',
			canvas: 'edit',
		} );
		await chooseForTheGroup( editor, 'Create theme pattern' );

		const dialog = page.getByRole( 'dialog', {
			name: 'Create theme pattern',
		} );
		await dialog
			.getByRole( 'textbox', { name: 'Name' } )
			.fill( 'Page Layout' );
		await dialog
			.getByRole( 'button', { name: 'Add', exact: true } )
			.click();

		await expect(
			page.getByTestId( 'snackbar' ).filter( {
				hasText: 'Synced theme pattern created: Page Layout',
			} )
		).toBeVisible();
		await expect
			.poll( () => editor.getEditedPostContent() )
			.toBe( '<!-- wp:pattern {"slug":"simple-theme/page-layout"} /-->' );
		expect( await invalidBlocks( page ) ).toEqual( [] );

		const file = await site.themeFile( 'patterns/page-layout.php' );

		expect( file ).toContain( ' * Synced: yes' );
		expect( file ).toContain( '<!-- wp:post-title /-->' );
		expect( file ).toContain( '<!-- wp:post-content /-->' );
		expect( await site.debugLog() ).toBe( '' );
	} );
} );

test.describe( 'Saving a theme pattern', () => {
	test( 'says what the save removed when the pattern can show something else', async ( {
		page,
		patternBuilder,
		requestUtils,
		site,
	} ) => {
		const menu = await requestUtils.createNavigationMenu( {
			title: 'Main menu',
			content:
				'<!-- wp:navigation-link {"label":"Elsewhere","url":"https://wordpress.org","kind":"custom"} /-->',
		} );

		await patternBuilder.edit( 'simple-theme/theme-unsynced-pattern' );
		await page.evaluate( ( ref ) => {
			window.wp.data
				.dispatch( 'core/block-editor' )
				.insertBlocks(
					window.wp.blocks.createBlock( 'core/navigation', { ref } )
				);
		}, menu.id );
		await patternBuilder.save();

		await expect(
			page
				.getByText( 'The pattern is in the theme without' )
				.filter( { visible: true } )
				.first()
		).toContainText(
			'A Navigation block named one of this site’s menus by its database ID.'
		);
		expect(
			await site.themeFile( 'patterns/theme_unsynced_pattern.php' )
		).toContain( '<!-- wp:navigation /-->' );
	} );
} );

test.describe( 'Add Theme Pattern', () => {
	test( 'asks for a name and whether it is synced, then opens the editor on the new pattern', async ( {
		page,
		patternBuilder,
		site,
	} ) => {
		await patternBuilder.visit();
		await page
			.getByRole( 'button', { name: 'Add Theme Pattern', exact: true } )
			.click();

		const dialog = page.getByRole( 'dialog', {
			name: 'Create theme pattern',
		} );
		const add = dialog.getByRole( 'button', { name: 'Add', exact: true } );

		await expect( dialog.getByRole( 'textbox' ) ).toHaveCount( 1 );
		await expect(
			dialog.getByRole( 'checkbox', { name: 'Synced' } )
		).toBeChecked();
		await expect( add ).toBeDisabled();

		await dialog
			.getByRole( 'textbox', { name: 'Name' } )
			.fill( 'Made From Nothing' );
		await add.click();

		await patternBuilder.waitForEditor();
		expect( new URL( page.url() ).searchParams.get( 'pattern' ) ).toBe(
			'simple-theme/made-from-nothing'
		);

		const file = await site.themeFile( 'patterns/made-from-nothing.php' );

		expect( file ).toContain( ' * Title: Made From Nothing' );
		expect( file ).toContain( ' * Synced: yes' );
		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'numbers a name the theme already has', async ( {
		page,
		patternBuilder,
		site,
	} ) => {
		await patternBuilder.visit();
		await page
			.getByRole( 'button', { name: 'Add Theme Pattern', exact: true } )
			.click();

		const dialog = page.getByRole( 'dialog', {
			name: 'Create theme pattern',
		} );

		// The fixture theme has a pattern of this name.
		await dialog
			.getByRole( 'textbox', { name: 'Name' } )
			.fill( 'Binding Sample' );
		await dialog.getByRole( 'checkbox', { name: 'Synced' } ).uncheck();
		await dialog
			.getByRole( 'button', { name: 'Add', exact: true } )
			.click();

		await patternBuilder.waitForEditor();
		expect( new URL( page.url() ).searchParams.get( 'pattern' ) ).toBe(
			'simple-theme/binding-sample-2'
		);

		const file = await site.themeFile( 'patterns/binding-sample-2.php' );

		expect( file ).toContain( ' * Title: Binding Sample' );
		expect( file ).not.toContain( 'Synced:' );
	} );
} );
