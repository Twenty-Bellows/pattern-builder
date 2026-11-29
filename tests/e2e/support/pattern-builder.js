/**
 * The plugin's own screens, as a person reaches them.
 */

const { expect } = require( '@wordpress/e2e-test-utils-playwright' );

const PAGE = 'themes.php';
const QUERY = 'page=pattern-builder';

class PatternBuilder {
	/**
	 * @param {Object}                                               fixtures
	 * @param {import('@playwright/test').Page}                      fixtures.page
	 * @param {import('@wordpress/e2e-test-utils-playwright').Admin} fixtures.admin
	 */
	constructor( { page, admin } ) {
		this.page = page;
		this.admin = admin;
	}

	/**
	 * The editor's canvas, which is an iframe.
	 *
	 * @return {import('@playwright/test').FrameLocator} The canvas.
	 */
	get canvas() {
		return this.page.frameLocator( 'iframe[name="editor-canvas"]' );
	}

	/**
	 * The Site Editor's Patterns list: the region holding its heading, its
	 * filters and the patterns. WordPress 7.2 names the region after the
	 * category and lays the patterns out as a grid; 6.8 does neither, so what
	 * is found inside it by role may differ between the two.
	 *
	 * @return {import('@playwright/test').Locator} The region.
	 */
	get siteEditorPatterns() {
		return this.page.getByRole( 'region' ).filter( {
			has: this.page.getByRole( 'heading', {
				name: 'All patterns',
				level: 2,
			} ),
		} );
	}

	/**
	 * The Actions button of each pattern in the Site Editor's Patterns list:
	 * one per pattern, on every WordPress.
	 *
	 * @return {import('@playwright/test').Locator} The buttons.
	 */
	get siteEditorPatternActions() {
		return this.siteEditorPatterns.getByRole( 'button', {
			name: 'Actions',
			exact: true,
		} );
	}

	/**
	 * One pattern in the Site Editor's Patterns list on WordPress 7.2, by its
	 * whole title: the cell of the grid that holds it.
	 *
	 * @param {string} title The pattern's title.
	 * @return {import('@playwright/test').Locator} The cell.
	 */
	siteEditorPattern( title ) {
		return this.siteEditorPatterns.getByRole( 'gridcell' ).filter( {
			has: this.page.getByText( title, { exact: true } ),
		} );
	}

	/**
	 * One pattern in the Site Editor's Patterns list on WordPress 7.2 when it
	 * is laid out as a table: its row.
	 *
	 * @param {string} title The pattern's title.
	 * @return {import('@playwright/test').Locator} The row.
	 */
	siteEditorPatternRow( title ) {
		return this.siteEditorPatterns.getByRole( 'row' ).filter( {
			has: this.page.getByText( title, { exact: true } ),
		} );
	}

	/**
	 * Lays the Site Editor's Patterns list on WordPress 7.2 out as a table or
	 * as a grid, and waits for it. The choice lasts until the site is reset.
	 *
	 * @param {'Table'|'Grid'} layout The layout's name.
	 */
	async setSiteEditorPatternsLayout( layout ) {
		await this.siteEditorPatterns
			.getByRole( 'button', { name: 'Layout', exact: true } )
			.click();
		await this.page
			.getByRole( 'menuitemradio', { name: layout, exact: true } )
			.click();
		await this.page.keyboard.press( 'Escape' );
		await this.siteEditorPatterns
			.getByRole( layout === 'Table' ? 'table' : 'grid' )
			.waitFor();
	}

	/**
	 * Opens the Actions menu of a pattern in the Site Editor's Patterns list
	 * on WordPress 7.2.
	 *
	 * @param {string} title The pattern's title.
	 * @return {Promise<import('@playwright/test').Locator>} The open menu.
	 */
	async openSiteEditorPatternActions( title ) {
		const menu = this.page.getByRole( 'menu', { name: 'Actions' } );

		await this.siteEditorPattern( title )
			.getByRole( 'button', { name: 'Actions', exact: true } )
			.click();
		await menu.waitFor();

		return menu;
	}

	/**
	 * Chooses one of a pattern's actions in the Site Editor's Patterns list
	 * on WordPress 7.2.
	 *
	 * @param {string} title The pattern's title.
	 * @param {string} name  The action's label.
	 */
	async siteEditorPatternAction( title, name ) {
		const menu = await this.openSiteEditorPatternActions( title );

		await menu.getByRole( 'menuitem', { name, exact: true } ).click();
	}

	/**
	 * Opens Appearance → Pattern Builder and waits for the grid.
	 */
	async visit() {
		await this.admin.visitAdminPage( PAGE, QUERY );
		await this.page
			.getByRole( 'tablist', { name: 'Pattern Builder sections' } )
			.waitFor();
	}

	/**
	 * A pattern's tile in the grid, by its whole title: `Hero` is not also
	 * `Hero with image`.
	 *
	 * @param {string} title The pattern's title.
	 * @return {import('@playwright/test').Locator} The tile.
	 */
	tile( title ) {
		return this.page
			.getByRole( 'main' )
			.getByRole( 'button' )
			.filter( { has: this.page.getByText( title, { exact: true } ) } );
	}

	/**
	 * The details sidebar of the browse screen: the selected pattern's name,
	 * Edit, and the Pattern Source and Pattern Actions panels.
	 *
	 * @return {import('@playwright/test').Locator} The sidebar.
	 */
	get details() {
		return this.page.locator( '.pattern-builder-browser__details' );
	}

	/**
	 * Selects a pattern on the browse screen, which fills the details sidebar.
	 *
	 * @param {string} title The pattern's title.
	 */
	async select( title ) {
		await this.tile( title ).click();
		await this.details
			.getByRole( 'heading', { name: title, exact: true } )
			.waitFor();
	}

	/**
	 * Presses one of the selected pattern's actions: Duplicate, Delete and so
	 * on, in the Pattern Actions panel, which starts closed.
	 *
	 * @param {string} name The action's label.
	 */
	async action( name ) {
		const action = this.details.getByRole( 'button', {
			name,
			exact: true,
		} );

		if ( ! ( await action.isVisible() ) ) {
			await this.details
				.getByRole( 'button', { name: 'Pattern Actions', exact: true } )
				.click();
		}

		await action.click();
	}

	/**
	 * Opens a theme pattern in the editor the way a person does: its tile on
	 * the browse screen, then Edit in the details sidebar.
	 *
	 * @param {string} title The pattern's title.
	 */
	async editFromBrowser( title ) {
		await this.visit();
		await this.select( title );
		await this.details
			.getByRole( 'button', { name: 'Edit', exact: true } )
			.click();
		await this.waitForEditor();
	}

	/**
	 * Opens a pattern in the editor directly.
	 *
	 * @param {string}  id                   A theme pattern's slug, such as
	 *                                       `simple-theme/hero`, or a user
	 *                                       pattern's post ID.
	 * @param {Object}  [options]
	 * @param {boolean} [options.user=false] Whether it is a user pattern.
	 */
	async edit( id, { user = false } = {} ) {
		const query = new URLSearchParams( { pattern: String( id ) } );

		if ( user ) {
			query.set( 'type', 'user' );
		}

		await this.admin.visitAdminPage( PAGE, `${ QUERY }&${ query }` );
		await this.waitForEditor();
	}

	/**
	 * Opens the Site Editor's Patterns list and waits for it to fill.
	 */
	async visitSiteEditorPatterns() {
		await this.admin.visitAdminPage( 'site-editor.php', 'p=%2Fpattern' );
		await this.siteEditorPatternActions.first().waitFor();
	}

	/**
	 * A snackbar notice, by what it says: the one a person sees, not the copy
	 * read out to screen readers.
	 *
	 * @param {string} text The notice's text.
	 * @return {import('@playwright/test').Locator} The notice.
	 */
	snackbar( text ) {
		return this.page
			.getByTestId( 'snackbar' )
			.filter( { hasText: text } )
			.or(
				this.page.locator( '.components-snackbar' ).filter( {
					hasText: text,
				} )
			)
			.first();
	}

	/**
	 * Waits until the editor has put the pattern's blocks in the canvas.
	 */
	async waitForEditor() {
		await this.page
			.getByRole( 'region', { name: 'Editor top bar' } )
			.waitFor();
		await this.canvas.locator( '.is-root-container' ).waitFor();
	}

	/**
	 * The editor's settings sidebar: the document's tab and the block's.
	 *
	 * @return {import('@playwright/test').Locator} The sidebar.
	 */
	get settings() {
		return this.page.getByRole( 'region', { name: 'Editor settings' } );
	}

	/**
	 * The panels of the settings sidebar: the button that opens each.
	 *
	 * @return {import('@playwright/test').Locator} The buttons.
	 */
	get settingsPanels() {
		return this.settings.locator( '.components-panel__body-toggle' );
	}

	/**
	 * Shows the pattern's own tab of the settings sidebar and opens one of
	 * its panels, which may start closed.
	 *
	 * @param {string} title The panel's title, such as `Theme Pattern`.
	 * @return {Promise<import('@playwright/test').Locator>} The panel.
	 */
	async openSettingsPanel( title ) {
		await this.settings.getByRole( 'tab' ).first().click();

		const toggle = this.settings.getByRole( 'button', {
			name: title,
			exact: true,
		} );

		// The plugin opens its own panel the first time it is met, so a click
		// made as it does would close it again: ask until it stays open.
		await expect( async () => {
			if ( ( await toggle.getAttribute( 'aria-expanded' ) ) !== 'true' ) {
				await toggle.click();
			}

			await expect( toggle ).toHaveAttribute( 'aria-expanded', 'true', {
				timeout: 1000,
			} );
		} ).toPass();

		return this.settings.locator( '.components-panel__body' ).filter( {
			has: this.page.getByRole( 'button', { name: title, exact: true } ),
		} );
	}

	/**
	 * Selects a block in the canvas and shows its tab of the settings
	 * sidebar.
	 *
	 * @param {string} name The block's accessible name, such as
	 *                      `Block: Heading`.
	 * @return {Promise<import('@playwright/test').Locator>} The block.
	 */
	async selectBlock( name ) {
		const block = this.canvas.getByRole( 'document', { name } ).first();

		await block.click();
		await this.settings.getByRole( 'tab', { name: 'Block' } ).click();

		return block;
	}

	/**
	 * Presses Save in the editor without waiting for what comes of it.
	 */
	async pressSave() {
		await this.page
			.getByRole( 'region', { name: 'Editor top bar' } )
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();
	}

	/**
	 * Saves the pattern in the editor and waits for the save to land.
	 */
	async save() {
		await this.pressSave();
		await this.waitForSaved();
	}

	/**
	 * Waits for a save to land. A save that failed leaves the button as it
	 * was; one that worked says so.
	 *
	 * Wait for this before reading the theme: a request made while the file is
	 * being written finds half a file, and WordPress logs that it could not
	 * register it.
	 */
	async waitForSaved() {
		await this.page
			.getByRole( 'button', { name: 'Dismiss this notice' } )
			.filter( { hasText: /saved|updated/i } )
			.first()
			.waitFor();
	}
}

module.exports = { PatternBuilder };
