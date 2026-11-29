/**
 * The plugin's own screens, as a person reaches them.
 */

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
	 * filters and the grid of patterns.
	 *
	 * @return {import('@playwright/test').Locator} The region.
	 */
	get siteEditorPatterns() {
		return this.page.getByRole( 'region', { name: 'All patterns' } );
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
	 * A pattern's tile in the grid.
	 *
	 * @param {string} title The pattern's title.
	 * @return {import('@playwright/test').Locator} The tile.
	 */
	tile( title ) {
		return this.page
			.getByRole( 'main' )
			.getByRole( 'button', { name: title } );
	}

	/**
	 * Opens a theme pattern in the editor the way a person does: its tile on
	 * the browse screen, then Edit in the details sidebar.
	 *
	 * @param {string} title The pattern's title.
	 */
	async editFromBrowser( title ) {
		await this.visit();
		await this.tile( title ).click();
		await this.page
			.getByRole( 'complementary' )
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
		await this.siteEditorPatterns.getByRole( 'grid' ).waitFor();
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
	 * Saves the pattern in the editor and waits for the save to land.
	 */
	async save() {
		const save = this.page
			.getByRole( 'region', { name: 'Editor top bar' } )
			.getByRole( 'button', { name: 'Save', exact: true } );

		await save.click();
		// A save that failed leaves the button as it was; one that worked says so.
		await this.page
			.getByRole( 'button', { name: 'Dismiss this notice' } )
			.filter( { hasText: /saved|updated/i } )
			.first()
			.waitFor();
	}
}

module.exports = { PatternBuilder };
