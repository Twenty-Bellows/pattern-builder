const { test, expect, skipUnlessWordPress } = require( '../support' );

const SYNCED = 'simple-theme/theme-synced-pattern';
const SYNCED_FILE = 'patterns/theme_synced_pattern.php';
const UNSYNCED = 'simple-theme/theme-unsynced-pattern';
const UNSYNCED_FILE = 'patterns/theme_unsynced_pattern.php';

/**
 * The titles of the panels this plugin used to add to a pattern's editor.
 */
const OLD_PANELS = [
	'Pattern Metadata',
	'Pattern Synced Status',
	'Pattern Source',
	'Pattern Associations',
	'Pattern Bindings',
	'Pattern Actions',
];

/**
 * A block type no site registers under that name: a template part of one area.
 */
const FOOTER_PART = 'core/template-part/footer';

/**
 * Waits for the pattern file to have lost what the settings tests put in its header.
 *
 * @param {Object} site The site under test.
 */
async function expectEmptied( site ) {
	await expect
		.poll( () => site.themeFile( SYNCED_FILE ) )
		.not.toContain( 'Described in a browser test.' );

	const file = await site.themeFile( SYNCED_FILE );
	expect( file ).not.toContain( 'Viewport Width' );
	expect( file ).not.toContain( 'browser' );
	expect( file ).not.toContain( FOOTER_PART );
	expect( file ).not.toContain( 'archive-product' );
	expect( file ).toContain( ' * Title: Theme Synced Pattern' );
}

/**
 * Shows a pattern's settings: the plugin's panel, or on a WordPress that lists a theme
 * pattern's settings itself, the pattern's tab of the settings sidebar.
 *
 * @param {Object} patternBuilder The plugin's screens.
 * @param {Object} site           The site under test.
 * @param {string} title          The panel's title.
 * @return {Promise<import('@playwright/test').Locator>} Where the settings are.
 */
async function showSettings( patternBuilder, site, title = 'Theme Pattern' ) {
	if ( title === 'Theme Pattern' && site.isWordPress( '>= 7.2' ) ) {
		await patternBuilder.settings.getByRole( 'tab' ).first().click();

		return patternBuilder.settings;
	}

	return patternBuilder.openSettingsPanel( title );
}

test.describe( 'A theme pattern’s settings, before WordPress 7.2', () => {
	skipUnlessWordPress( '< 7.2' );

	test( 'are in one panel, and save into the pattern file’s header', async ( {
		page,
		patternBuilder,
		browserErrors,
		site,
	} ) => {
		await patternBuilder.edit( SYNCED );

		const panel = await patternBuilder.openSettingsPanel( 'Theme Pattern' );

		// One panel, where there were six.
		await expect( patternBuilder.settingsPanels ).toHaveText( [
			'Theme Pattern',
		] );
		for ( const title of OLD_PANELS ) {
			await expect(
				patternBuilder.settings.getByRole( 'button', {
					name: title,
					exact: true,
				} )
			).toHaveCount( 0 );
		}

		// The main settings, in order, with the rest folded away.
		await expect(
			panel.locator(
				'.components-base-control__label, .components-toggle-control__label, .components-form-token-field__label'
			)
		).toHaveText( [
			'Name',
			'Description',
			'Categories',
			'Synced',
			'Show in inserter',
			'Starter pattern for',
		] );
		await expect( panel.getByLabel( 'Name', { exact: true } ) ).toHaveValue(
			'Theme Synced Pattern'
		);
		await expect( panel.getByLabel( 'Keywords' ) ).toHaveCount( 0 );

		await panel
			.getByLabel( 'Description' )
			.fill( 'Described in a browser test.' );
		await panel.getByLabel( 'Show in inserter' ).uncheck();

		const starter = panel.getByLabel( 'Starter pattern for' );
		await expect( starter ).toHaveAttribute( 'placeholder', 'Nothing' );
		await starter.fill( 'Page' );
		await starter.press( 'Enter' );
		await starter.blur();

		await panel.getByRole( 'button', { name: 'Advanced' } ).click();
		for ( const label of [
			'Keywords',
			'Viewport Width',
			'Block Types',
			'Template Types',
			'Slug',
		] ) {
			await expect( panel.getByLabel( label ) ).toBeVisible();
		}
		await panel.getByLabel( 'Keywords' ).fill( 'browser' );
		await panel.getByLabel( 'Keywords' ).press( 'Enter' );
		await panel.getByLabel( 'Viewport Width' ).fill( '1200' );
		// Neither is on the list this site offers: a file may name what a site lacks.
		await panel.getByLabel( 'Block Types' ).fill( FOOTER_PART );
		await panel.getByLabel( 'Block Types' ).press( 'Enter' );
		await panel.getByLabel( 'Template Types' ).fill( 'archive-product' );
		await panel.getByLabel( 'Template Types' ).press( 'Enter' );

		await patternBuilder.save();

		await expect
			.poll( () => site.themeFile( SYNCED_FILE ) )
			.toContain( ' * Description: Described in a browser test.' );
		const file = await site.themeFile( SYNCED_FILE );
		expect( file ).toContain( ' * Title: Theme Synced Pattern' );
		expect( file ).toContain( ' * Inserter: no' );
		expect( file ).toContain( ' * Post Types: page' );
		expect( file ).toContain( ' * Keywords: browser' );
		expect( file ).toContain( ' * Viewport Width: 1200' );
		expect( file ).toContain( ` * Block Types: ${ FOOTER_PART }` );
		expect( file ).toContain( ' * Template Types: archive-product' );
		expect( file ).toContain( ' * Categories: text' );
		expect( file ).toContain( ' * Synced: yes' );

		// The file is what the editor reads back.
		await page.reload();
		await patternBuilder.waitForEditor();
		const reloaded =
			await patternBuilder.openSettingsPanel( 'Theme Pattern' );
		await expect( reloaded.getByLabel( 'Description' ) ).toHaveValue(
			'Described in a browser test.'
		);
		await expect(
			reloaded.getByLabel( 'Show in inserter' )
		).not.toBeChecked();
		await expect( reloaded.getByLabel( 'Synced' ) ).toBeChecked();
		await expect(
			reloaded.locator( '.components-form-token-field__token-text' )
		).toContainText( [ 'Text', 'Page' ] );
		await reloaded.getByRole( 'button', { name: 'Advanced' } ).click();
		await expect( reloaded.getByLabel( 'Viewport Width' ) ).toHaveValue(
			'1200'
		);

		// And every one of them can be emptied again.
		await reloaded.getByLabel( 'Description' ).fill( '' );
		await reloaded.getByLabel( 'Viewport Width' ).fill( '' );
		for ( const label of [ 'Keywords', 'Block Types', 'Template Types' ] ) {
			await reloaded.getByLabel( label ).press( 'Backspace' );
		}

		await patternBuilder.save();
		await expectEmptied( site );

		expect( await site.debugLog() ).toBe( '' );
		expect( browserErrors ).toEqual( [] );
	} );
} );

test.describe( 'A theme pattern’s settings, on WordPress 7.2', () => {
	skipUnlessWordPress( '>= 7.2' );

	test( 'are fields of the editor’s own settings sidebar, and save into the pattern file’s header', async ( {
		page,
		patternBuilder,
		browserErrors,
		site,
	} ) => {
		await patternBuilder.edit( SYNCED );

		const settings = await showSettings( patternBuilder, site );
		const summary = settings.locator( '.editor-post-summary' );

		// No panel of the plugin's: the six are gone, and nothing took their place.
		await expect(
			summary.getByRole( 'button', { name: 'Edit Name' } )
		).toBeVisible();
		await expect( patternBuilder.settingsPanels ).toHaveCount( 0 );
		for ( const title of [ ...OLD_PANELS, 'Theme Pattern' ] ) {
			await expect(
				settings.getByRole( 'button', { name: title, exact: true } )
			).toHaveCount( 0 );
		}

		// The main settings, in order, with the rest folded away.
		await expect
			.poll( () =>
				summary
					.locator(
						'button[aria-label^="Edit "], input[type="checkbox"]'
					)
					.evaluateAll( ( controls ) =>
						controls.map(
							( control ) =>
								control.getAttribute( 'aria-label' ) ||
								control.labels[ 0 ].textContent
						)
					)
			)
			.toEqual( [
				'Edit Name',
				'Edit Description',
				'Edit Categories',
				'Synced',
				'Show in inserter',
				'Edit Starter pattern for',
			] );
		await expect(
			summary.getByText( 'Nothing', { exact: true } )
		).toBeVisible();
		await expect( summary.getByLabel( 'Keywords' ) ).toBeHidden();

		// WordPress's own offers for a post that a file has no use for.
		await expect(
			summary.getByRole( 'button', {
				name: /Delete permanently|Move to trash/,
			} )
		).toBeHidden();
		await expect(
			summary.getByRole( 'button', { name: 'Actions', exact: true } )
		).toHaveCount( 1 );

		await summary
			.getByRole( 'button', { name: 'Edit Description' } )
			.click();
		await page
			.getByRole( 'textbox', { name: 'Description' } )
			.fill( 'Described in a browser test.' );
		await page.keyboard.press( 'Escape' );

		await summary.getByLabel( 'Show in inserter' ).uncheck();

		await summary
			.getByRole( 'button', { name: 'Edit Starter pattern for' } )
			.click();
		// The post types a person writes in are offered, and any other can be typed.
		await expect(
			page.getByRole( 'option', { name: 'Media', exact: true } )
		).toHaveCount( 0 );
		await page.getByRole( 'option', { name: 'Page', exact: true } ).click();
		const starter = page.getByRole( 'combobox', {
			name: 'Starter pattern for',
		} );
		await starter.fill( 'product' );
		await starter.press( 'Enter' );
		await page.keyboard.press( 'Escape' );
		await page.keyboard.press( 'Escape' );

		await summary.getByText( 'Advanced', { exact: true } ).click();
		for ( const label of [
			'Keywords',
			'Viewport Width',
			'Block Types',
			'Template Types',
			'Slug',
		] ) {
			await expect( summary.getByLabel( label ) ).toBeVisible();
		}
		await summary.getByLabel( 'Keywords' ).fill( 'browser' );
		await summary.getByLabel( 'Keywords' ).press( 'Enter' );
		await summary.getByLabel( 'Viewport Width' ).fill( '1200' );
		// Neither is on the list this site offers: a file may name what a site lacks.
		await summary.getByLabel( 'Block Types' ).fill( FOOTER_PART );
		await summary.getByLabel( 'Block Types' ).press( 'Enter' );
		await summary.getByLabel( 'Template Types' ).fill( 'archive-product' );
		await summary.getByLabel( 'Template Types' ).press( 'Enter' );

		await patternBuilder.save();

		await expect
			.poll( () => site.themeFile( SYNCED_FILE ) )
			.toContain( ' * Description: Described in a browser test.' );
		const file = await site.themeFile( SYNCED_FILE );
		expect( file ).toContain( ' * Title: Theme Synced Pattern' );
		expect( file ).toContain( ' * Inserter: no' );
		expect( file ).toContain( ' * Post Types: page, product' );
		expect( file ).toContain( ' * Keywords: browser' );
		expect( file ).toContain( ' * Viewport Width: 1200' );
		expect( file ).toContain( ` * Block Types: ${ FOOTER_PART }` );
		expect( file ).toContain( ' * Template Types: archive-product' );
		expect( file ).toContain( ' * Categories: text' );
		expect( file ).toContain( ' * Synced: yes' );

		// The file is what the editor reads back.
		await page.reload();
		await patternBuilder.waitForEditor();
		await showSettings( patternBuilder, site );
		await expect(
			summary.getByText( 'Described in a browser test.' )
		).toBeVisible();
		await expect(
			summary.getByLabel( 'Show in inserter' )
		).not.toBeChecked();
		await expect( summary.getByLabel( 'Synced' ) ).toBeChecked();
		await expect(
			summary.getByText( 'Page, product', { exact: true } )
		).toBeVisible();

		// And every one of them can be emptied again.
		await summary
			.getByRole( 'button', { name: 'Edit Description' } )
			.click();
		await page.getByRole( 'textbox', { name: 'Description' } ).fill( '' );
		await page.keyboard.press( 'Escape' );
		await summary.getByText( 'Advanced', { exact: true } ).click();
		await summary.getByLabel( 'Viewport Width' ).fill( '' );
		for ( const label of [ 'Keywords', 'Block Types', 'Template Types' ] ) {
			await summary.getByLabel( label ).press( 'Backspace' );
		}

		await patternBuilder.save();
		await expectEmptied( site );

		expect( await site.debugLog() ).toBe( '' );
		expect( browserErrors ).toEqual( [] );
	} );
} );

test.describe( 'A theme pattern', () => {
	test( 'comes with one menu of what can be done with it', async ( {
		page,
		patternBuilder,
		requestUtils,
		site,
	} ) => {
		await requestUtils.createPage( {
			title: 'Uses the pattern',
			status: 'publish',
			content: `<!-- wp:pattern {"slug":"${ SYNCED }"} /-->`,
		} );
		await patternBuilder.edit( SYNCED );

		const settings = await showSettings( patternBuilder, site );

		// One menu: the editor's own where it has one, the panel's otherwise.
		const actions = settings.getByRole( 'button', {
			name: 'Actions',
			exact: true,
		} );
		await expect( actions ).toHaveCount( 1 );
		await actions.click();

		const menu = page.getByRole( 'menu', { name: 'Actions' } );
		await expect( menu.getByRole( 'menuitem' ) ).toHaveText(
			site.isWordPress( '>= 7.2' )
				? [
						'Duplicate…',
						'Export JSON',
						'Export markup',
						'Move to site',
						'Delete',
				  ]
				: [
						'Duplicate',
						'Export JSON',
						'Export markup',
						'Convert to User Pattern',
						'Delete',
				  ]
		);

		// A pattern in use is still asked about before it is deleted.
		await menu.getByRole( 'menuitem', { name: 'Delete' } ).click();
		const dialog = page.getByRole( 'dialog', {
			name: 'Delete this pattern?',
		} );
		await expect( dialog ).toContainText( 'Uses the pattern' );
		await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( dialog ).toBeHidden();
		expect( await site.themeFiles() ).toContain( SYNCED_FILE );
	} );
} );

test.describe( 'A block in a theme pattern', () => {
	test( 'allows overrides under a name suggested for it, and instances can change that block only', async ( {
		admin,
		editor,
		page,
		pageUtils,
		patternBuilder,
		requestUtils,
		browserErrors,
		site,
	} ) => {
		await patternBuilder.edit( SYNCED );
		await editor.insertBlock( {
			name: 'core/paragraph',
			attributes: { content: 'Words that stay as they are.' },
		} );

		await patternBuilder.selectBlock( 'Block: Heading' );

		const settings = patternBuilder.settings;
		const allow = settings.getByLabel( 'Allow overrides' );
		await expect( allow ).not.toBeChecked();
		await expect(
			settings.getByLabel( 'Name', { exact: true } )
		).toHaveCount( 0 );

		// One panel, titled with the block: WordPress's own two controls for
		// the same job are not shown beside it.
		await expect(
			settings.getByRole( 'button', { name: 'Heading', exact: true } )
		).toBeVisible();

		await allow.check();

		const name = settings.getByLabel( 'Name', { exact: true } );
		await expect( name ).toHaveValue( 'This is a Theme SYNCED Pattern' );
		await expect(
			settings.getByRole( 'button', {
				name: 'content: Pattern Overrides',
			} )
		).toBeVisible();
		await expect(
			settings.getByText( 'Attributes', { exact: true } ).filter( {
				visible: true,
			} )
		).toHaveCount( 1 );

		// The name cannot be left empty while overrides are on.
		await name.fill( '' );
		await expect(
			settings.getByText( 'A block that allows overrides needs a name.' )
		).toBeVisible();
		await name.fill( 'Title' );

		await patternBuilder.save();

		await expect
			.poll( () => site.themeFile( SYNCED_FILE ) )
			.toContain( '"name":"Title"' );
		expect( await site.themeFile( SYNCED_FILE ) ).toContain(
			'"bindings":{"__default":{"source":"core/pattern-overrides"}}'
		);

		// A page that places the pattern can change the heading and nothing else.
		const created = await requestUtils.createPage( {
			title: 'Fills the title',
			status: 'publish',
			content: `<!-- wp:pattern {"slug":"${ SYNCED }"} /-->`,
		} );
		await admin.editPost( created.id );

		const heading = editor.canvas.getByRole( 'document', {
			name: 'Block: Heading',
		} );
		const paragraph = editor.canvas
			.locator( '[data-type="core/paragraph"]' )
			.filter( { hasText: 'Words that stay as they are.' } );

		await expect( heading ).toHaveAttribute( 'contenteditable', 'true' );
		await expect( heading ).not.toHaveClass( /is-editing-disabled/ );
		await expect( paragraph ).toHaveClass( /is-editing-disabled/ );
		await expect( paragraph ).toHaveAttribute( 'inert', 'true' );

		// The first click selects the instance; the second goes into it.
		await editor.canvas.locator( '[data-type="core/pattern"]' ).click();
		await heading.click();
		await pageUtils.pressKeys( 'primary+a' );
		await page.keyboard.type( 'The page’s own title' );
		await page
			.getByRole( 'region', { name: 'Editor top bar' } )
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();
		await expect
			.poll( async () => {
				const saved = await requestUtils.rest( {
					path: `/wp/v2/pages/${ created.id }`,
					params: { context: 'edit' },
				} );

				return saved.content.raw;
			} )
			.toContain( '"Title":{"content":"The page’s own title"}' );

		// Renaming the block now would strand what the page holds, so Save asks.
		await patternBuilder.edit( SYNCED );
		// An earlier save's notice is still up, as it is in any session that has saved:
		// it has the id of the notice a failed save raises, and is not that notice.
		await page.evaluate( () =>
			window.wp.data
				.dispatch( 'core/notices' )
				.createSuccessNotice( 'Pattern updated.', {
					id: 'editor-save',
				} )
		);

		await patternBuilder.selectBlock( 'Block: Heading' );
		await settings.getByLabel( 'Name', { exact: true } ).fill( 'Headline' );
		await patternBuilder.pressSave();

		const dialog = page.getByRole( 'dialog', {
			name: 'Save this pattern?',
		} );
		await expect( dialog ).toContainText( 'Title' );
		await expect( dialog.getByRole( 'listitem' ) ).toHaveText( [
			/Fills the title \(page\)/,
		] );

		// Cancel saves nothing, and is not reported as a failure.
		await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( dialog ).toBeHidden();
		expect(
			await page.evaluate( () =>
				window.wp.data
					.select( 'core/notices' )
					.getNotices()
					.map( ( notice ) => notice.status )
			)
		).not.toContain( 'error' );
		await expect( page.getByText( /Updating failed/ ) ).toHaveCount( 0 );
		expect( await site.themeFile( SYNCED_FILE ) ).toContain(
			'"name":"Title"'
		);

		await patternBuilder.pressSave();
		await dialog.getByRole( 'button', { name: 'Save' } ).click();
		await expect( dialog ).toBeHidden();
		await expect
			.poll( () =>
				page.evaluate( () =>
					window.wp.data.select( 'core/editor' ).isEditedPostDirty()
				)
			)
			.toBe( false );
		await expect
			.poll( () => site.themeFile( SYNCED_FILE ) )
			.toContain( '"name":"Headline"' );

		expect( await site.debugLog() ).toBe( '' );
		expect( browserErrors ).toEqual( [] );
	} );

	test( 'connects an attribute to a custom field of a post type', async ( {
		page,
		patternBuilder,
		browserErrors,
		site,
	} ) => {
		await patternBuilder.edit( UNSYNCED );
		await patternBuilder.selectBlock( 'Block: Heading' );

		const settings = patternBuilder.settings;

		// Overrides belong to a synced pattern; this one is not.
		await expect( settings.getByLabel( 'Allow overrides' ) ).toHaveCount(
			0
		);

		await settings
			.getByRole( 'button', { name: 'content: Not connected' } )
			.click();
		await page.getByLabel( 'Post type' ).selectOption( { label: 'Post' } );
		await page.getByRole( 'menuitemradio', { name: 'Subtitle' } ).click();

		await expect(
			settings.getByRole( 'button', { name: 'content: Subtitle' } )
		).toBeVisible();

		await patternBuilder.save();

		await expect
			.poll( () => site.themeFile( UNSYNCED_FILE ) )
			.toContain(
				'"bindings":{"content":{"source":"core/post-meta","args":{"key":"pattern_builder_e2e_subtitle"}}}'
			);

		expect( await site.debugLog() ).toBe( '' );
		expect( browserErrors ).toEqual( [] );
	} );
} );

test.describe( 'A site pattern’s settings', () => {
	test( 'are the same panel, with what a post can hold', async ( {
		page,
		patternBuilder,
		requestUtils,
		browserErrors,
		site,
	} ) => {
		const block = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/blocks',
			data: {
				title: 'Site pattern',
				status: 'publish',
				content:
					'<!-- wp:heading -->\n<h2 class="wp-block-heading">A site pattern</h2>\n<!-- /wp:heading -->',
			},
		} );
		await patternBuilder.edit( block.id, { user: true } );

		const panel = await showSettings( patternBuilder, site, 'Pattern' );
		const coreShowsThem = site.isWordPress( '>= 7.2' );

		for ( const title of OLD_PANELS ) {
			await expect(
				patternBuilder.settings.getByRole( 'button', {
					name: title,
					exact: true,
				} )
			).toHaveCount( 0 );
		}
		await expect( panel.getByLabel( 'Synced' ) ).toBeChecked();
		await expect( panel.getByLabel( 'Show in inserter' ) ).toHaveCount( 0 );
		await expect( panel.getByLabel( 'Starter pattern for' ) ).toHaveCount(
			0
		);

		if ( coreShowsThem ) {
			// WordPress 7.2 has a menu of its own for a site pattern, so the panel adds
			// only what that menu cannot do.
			await expect(
				patternBuilder.settings.getByRole( 'button', {
					name: 'Actions',
					exact: true,
				} )
			).toHaveCount( 1 );
			await expect(
				panel.getByRole( 'button', {
					name: 'Convert to Theme Pattern',
				} )
			).toBeVisible();

			// WordPress 7.2 shows a site pattern's name and description itself.
			await expect(
				panel.getByLabel( 'Name', { exact: true } )
			).toHaveCount( 0 );
			await expect( panel.getByLabel( 'Description' ) ).toHaveCount( 0 );
			await patternBuilder.settings
				.getByRole( 'button', { name: 'Edit Description' } )
				.click();
			await page
				.getByRole( 'textbox', { name: 'Description' } )
				.fill( 'Described in a browser test.' );
			await page.keyboard.press( 'Escape' );
		} else {
			await expect(
				panel.getByLabel( 'Name', { exact: true } )
			).toHaveValue( 'Site pattern' );
			await panel
				.getByLabel( 'Description' )
				.fill( 'Described in a browser test.' );
		}

		await patternBuilder.save();

		await expect
			.poll( async () => {
				const saved = await requestUtils.rest( {
					path: `/wp/v2/blocks/${ block.id }`,
					params: { context: 'edit' },
				} );

				return saved.excerpt.raw;
			} )
			.toBe( 'Described in a browser test.' );

		// A block gets the plugin's one panel, and not WordPress's control too.
		await patternBuilder.selectBlock( 'Block: Heading' );
		await expect(
			patternBuilder.settings.getByLabel( 'Allow overrides' )
		).toBeVisible();
		// From 7.2 the block's panel is on the Content tab, and Advanced on the next.
		const otherTab = patternBuilder.settings.getByRole( 'tab', {
			name: 'Settings',
		} );
		if ( await otherTab.count() ) {
			await otherTab.click();
		}
		await patternBuilder.settings
			.getByRole( 'button', { name: 'Advanced', exact: true } )
			.click();
		await expect(
			patternBuilder.settings.getByRole( 'button', {
				name: 'Enable overrides',
			} )
		).toBeHidden();

		expect( browserErrors ).toEqual( [] );
	} );
} );

test.describe( 'A save that would strand what a page holds', () => {
	const SAMPLE = 'simple-theme/binding-sample';
	const SAMPLE_FILE = 'patterns/binding_sample.php';

	test( 'is asked about when it is made with other changes at once, and nothing is written first', async ( {
		page,
		patternBuilder,
		requestUtils,
		site,
	} ) => {
		await requestUtils.createPage( {
			title: 'Fills the header',
			status: 'publish',
			content: `<!-- wp:pattern {"slug":"${ SAMPLE }","content":{"Header":{"content":"Mine"}}} /-->`,
		} );
		const { title } = await requestUtils.rest( {
			path: '/wp/v2/settings',
		} );

		await patternBuilder.edit( SAMPLE );
		await patternBuilder.selectBlock( 'Block: Heading' );
		await patternBuilder.settings
			.getByLabel( 'Name', { exact: true } )
			.fill( 'Headline' );

		// Something else to save, which has the editor list what it is about to save and
		// save each on its own, without asking anything first.
		await page.evaluate( () =>
			window.wp.data
				.dispatch( 'core' )
				.editEntityRecord( 'root', 'site', undefined, {
					title: 'Changed in a browser test',
				} )
		);

		try {
			await page
				.getByRole( 'region', { name: 'Editor top bar' } )
				.getByRole( 'button', { name: /^Save/ } )
				.click();
			await page
				.getByRole( 'region', { name: /publish|save/i } )
				.getByRole( 'button', { name: 'Save', exact: true } )
				.first()
				.click();

			// The file was not written, and the editor asks what the server refused.
			const dialog = page.getByRole( 'dialog', {
				name: 'Save this pattern?',
			} );
			await expect( dialog.getByRole( 'listitem' ) ).toHaveText( [
				/Fills the header \(page\)/,
			] );
			expect( await site.themeFile( SAMPLE_FILE ) ).toContain(
				'"name":"Header"'
			);

			await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
			await expect( dialog ).toBeHidden();
			expect( await site.themeFile( SAMPLE_FILE ) ).not.toContain(
				'Headline'
			);

			// With nothing else left to save, saved again, it asks again, and a yes is
			// sent with the save.
			await page.evaluate( async () => {
				const { dispatch, resolveSelect } = window.wp.data;
				const saved = await resolveSelect( 'core' ).getEntityRecord(
					'root',
					'site'
				);

				dispatch( 'core' ).editEntityRecord(
					'root',
					'site',
					undefined,
					{
						title: saved.title,
					}
				);
			} );
			await patternBuilder.pressSave();
			await dialog.getByRole( 'button', { name: 'Save' } ).click();
			await expect( dialog ).toBeHidden();
			await expect
				.poll( () =>
					page.evaluate( () =>
						window.wp.data
							.select( 'core/editor' )
							.isEditedPostDirty()
					)
				)
				.toBe( false );
			await expect
				.poll( () => site.themeFile( SAMPLE_FILE ) )
				.toContain( '"name":"Headline"' );
		} finally {
			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: { title },
			} );
		}
	} );
} );

test.describe( 'A block’s name', () => {
	test( 'cannot be another block’s, and is not asked for where nothing is left to override', async ( {
		editor,
		patternBuilder,
	} ) => {
		await patternBuilder.edit( 'simple-theme/binding-sample' );
		await editor.insertBlock( {
			name: 'core/heading',
			attributes: {
				content: 'Connected already',
				metadata: {
					bindings: {
						content: {
							source: 'core/post-meta',
							args: { key: 'pattern_builder_e2e_subtitle' },
						},
					},
				},
			},
		} );

		const settings = patternBuilder.settings;

		// Its one attribute is connected to a field: there is nothing to allow.
		await expect( settings.getByLabel( 'Allow overrides' ) ).toHaveCount(
			0
		);
		await expect(
			settings.getByText( 'Attributes', { exact: true } ).filter( {
				visible: true,
			} )
		).toHaveCount( 1 );

		await patternBuilder.selectBlock( 'Block: Paragraph' );
		const name = settings.getByLabel( 'Name', { exact: true } );
		await expect( name ).toHaveValue( 'Body' );

		await name.fill( ' Header ' );
		await expect(
			settings.getByText(
				'Another block of this pattern has this name. Two blocks can’t share one.'
			)
		).toBeVisible();

		// The block kept the name it had, and takes one that is free, without the spaces.
		await name.blur();
		await expect( name ).toHaveValue( 'Body' );
		await name.fill( ' Summary ' );
		await name.blur();
		await expect( name ).toHaveValue( 'Summary' );
	} );
} );

test.describe( 'What WordPress offers for any post', () => {
	test( 'does not strand someone on a list of theme patterns that does not exist', async ( {
		page,
		patternBuilder,
	} ) => {
		await page.goto( '/wp-admin/edit.php?post_type=pb_pattern' );

		await expect( page ).toHaveURL( /themes\.php\?page=pattern-builder$/ );

		// The editing screen says a theme pattern is being edited before any script runs.
		const response = await page.request.get(
			'/wp-admin/themes.php?page=pattern-builder&pattern=simple-theme%2Ftheme-synced-pattern'
		);
		expect( await response.text() ).toMatch(
			/<body class="[^"]*pattern-builder-is-editing-theme-pattern/
		);

		await patternBuilder.edit( 'simple-theme/theme-synced-pattern' );
		await patternBuilder.settings.getByRole( 'tab' ).first().click();
		await expect(
			patternBuilder.settings.getByRole( 'button', {
				name: /Move to trash|Delete permanently/,
			} )
		).toBeHidden();
	} );
} );

test.describe( 'A theme pattern opened from a page, before WordPress 7.2', () => {
	skipUnlessWordPress( '< 7.2' );

	test( 'shows the plugin’s panel and none of WordPress’s summary of a post', async ( {
		admin,
		editor,
		page,
		patternBuilder,
		requestUtils,
	} ) => {
		const created = await requestUtils.createPage( {
			title: 'Uses the pattern',
			status: 'publish',
			content: `<!-- wp:pattern {"slug":"${ SYNCED }"} /-->`,
		} );
		await admin.editPost( created.id );

		await editor.canvas.locator( '[data-type="core/pattern"]' ).click();
		await page
			.getByRole( 'toolbar', { name: 'Block tools' } )
			.getByRole( 'button', { name: /Edit/ } )
			.first()
			.click();
		await expect
			.poll( () =>
				page.evaluate( () =>
					window.wp.data.select( 'core/editor' ).getCurrentPostType()
				)
			)
			.toBe( 'pb_pattern' );

		await editor.openDocumentSettingsSidebar();
		const panel = await patternBuilder.openSettingsPanel( 'Theme Pattern' );
		await expect( panel.getByLabel( 'Name', { exact: true } ) ).toHaveValue(
			'Theme Synced Pattern'
		);

		// One Actions menu, the plugin's, and no Trash that would delete the file.
		await expect(
			patternBuilder.settings
				.getByRole( 'button', { name: 'Actions', exact: true } )
				.filter( { visible: true } )
		).toHaveCount( 1 );
		for ( const name of [ /Move to trash/, /Status/, /Publish/ ] ) {
			await expect(
				patternBuilder.settings
					.getByRole( 'button', { name } )
					.filter( { visible: true } )
			).toHaveCount( 0 );
		}
	} );
} );
