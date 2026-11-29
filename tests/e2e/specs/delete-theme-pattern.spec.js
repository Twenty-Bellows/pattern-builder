const { test, expect } = require( '../support' );

const TITLE = 'Binding Sample';
const SLUG = 'simple-theme/binding-sample';
const FILE = 'patterns/binding_sample.php';

test.describe( 'Deleting a theme pattern', () => {
	test( 'asks first when a page uses it, and names the page', async ( {
		page,
		patternBuilder,
		requestUtils,
		site,
	} ) => {
		await requestUtils.createPage( {
			title: 'Where the pattern is placed',
			status: 'publish',
			content: `<!-- wp:pattern {"slug":"${ SLUG }"} /-->`,
		} );

		await patternBuilder.visit();
		await patternBuilder.select( TITLE );
		await patternBuilder.action( 'Delete' );

		const dialog = page.getByRole( 'dialog', {
			name: 'Delete this pattern?',
		} );
		await expect( dialog.getByRole( 'listitem' ) ).toHaveText( [
			'Where the pattern is placed (page)',
		] );
		// Asking is not deleting.
		expect( await site.themeFile( FILE ) ).not.toBeNull();

		await dialog.getByRole( 'button', { name: 'Delete' } ).click();

		await expect( dialog ).toBeHidden();
		await expect( patternBuilder.tile( TITLE ) ).toHaveCount( 0 );
		expect( await site.themeFile( FILE ) ).toBeNull();
		expect( await site.debugLog() ).toBe( '' );
	} );

	test( 'asks nothing when nothing uses it', async ( {
		page,
		patternBuilder,
		site,
	} ) => {
		await patternBuilder.visit();
		await patternBuilder.select( TITLE );
		await patternBuilder.action( 'Delete' );

		await expect( patternBuilder.tile( TITLE ) ).toHaveCount( 0 );
		await expect(
			page.getByRole( 'dialog', { name: 'Delete this pattern?' } )
		).toHaveCount( 0 );
		expect( await site.themeFile( FILE ) ).toBeNull();
		expect( await site.debugLog() ).toBe( '' );
	} );
} );
