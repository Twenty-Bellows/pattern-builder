const { test, expect, skipUnlessWordPress } = require( '../support' );

const MODULE_NAMESPACE = '@pattern-builder/';

test.describe( 'Pattern actions in the Site Editor’s Patterns list', () => {
	test.describe( 'on WordPress 7.2', () => {
		skipUnlessWordPress( '>= 7.2' );

		for ( const [ kind, title, slug ] of [
			[
				'an unsynced',
				'Theme Unsynced Pattern',
				'simple-theme/theme-unsynced-pattern',
			],
			// Listed under the name of the entry that inserts a reference to it.
			[
				'a synced',
				'Theme Synced Pattern',
				'simple-theme/theme-synced-pattern',
			],
		] ) {
			test( `Edit opens ${ kind } theme pattern in the editor`, async ( {
				page,
				patternBuilder,
				site,
			} ) => {
				await patternBuilder.visitSiteEditorPatterns();

				const menu =
					await patternBuilder.openSiteEditorPatternActions( title );
				await expect( menu.getByRole( 'menuitem' ) ).toHaveText( [
					'Edit',
					'Duplicate…',
				] );

				await menu
					.getByRole( 'menuitem', { name: 'Edit', exact: true } )
					.click();
				await patternBuilder.waitForEditor();

				const url = new URL( page.url() );
				expect( url.pathname ).toMatch( /\/wp-admin\/themes\.php$/ );
				expect( url.searchParams.get( 'pattern' ) ).toBe( slug );
				expect( url.searchParams.get( 'back' ) ).toContain(
					'site-editor.php'
				);
				expect(
					await page.evaluate( () => ( {
						type: window.wp.data
							.select( 'core/editor' )
							.getCurrentPostType(),
						id: window.wp.data
							.select( 'core/editor' )
							.getCurrentPostId(),
					} ) )
				).toEqual( { type: 'pb_pattern', id: slug } );
				await expect(
					patternBuilder.canvas.locator( '[data-block]' ).first()
				).toBeVisible();
				expect( await site.debugLog() ).toBe( '' );
			} );
		}

		test( 'a site pattern has one Edit, and it is WordPress’s own', async ( {
			page,
			patternBuilder,
			requestUtils,
		} ) => {
			const pattern = await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/blocks',
				data: {
					title: 'A site pattern',
					content:
						'<!-- wp:paragraph --><p>Mine</p><!-- /wp:paragraph -->',
					status: 'publish',
				},
			} );

			await patternBuilder.visitSiteEditorPatterns();

			const menu =
				await patternBuilder.openSiteEditorPatternActions(
					'A site pattern'
				);
			const edit = menu.getByRole( 'menuitem', {
				name: 'Edit',
				exact: true,
			} );
			await expect( edit ).toHaveCount( 1 );

			await edit.click();
			await expect( page ).toHaveURL(
				new RegExp( `site-editor\\.php.*wp_block.*${ pattern.id }` )
			);
		} );

		test( 'the module is in the import map and told where the editor is', async ( {
			page,
			patternBuilder,
		} ) => {
			await patternBuilder.visitSiteEditorPatterns();

			const imports = await page
				.locator( 'script[type="importmap"]' )
				.evaluate( ( map ) => JSON.parse( map.textContent ).imports );
			expect( Object.keys( imports ) ).toContain(
				`${ MODULE_NAMESPACE }pattern-actions`
			);

			const settings = await page
				.locator(
					`script[id="wp-script-module-data-${ MODULE_NAMESPACE }pattern-actions"]`
				)
				.evaluate( ( data ) => JSON.parse( data.textContent ) );
			expect( settings.adminEditorUrl ).toContain(
				'/wp-admin/themes.php?page=pattern-builder'
			);
		} );
	} );

	test.describe( 'before WordPress 7.2', () => {
		skipUnlessWordPress( '< 7.2' );

		test( 'no script module of the plugin is printed', async ( {
			page,
			patternBuilder,
			browserErrors,
		} ) => {
			await patternBuilder.visitSiteEditorPatterns();
			expect( await page.content() ).not.toContain( MODULE_NAMESPACE );

			await patternBuilder.visit();
			expect( await page.content() ).not.toContain( MODULE_NAMESPACE );

			expect( browserErrors ).toEqual( [] );
		} );
	} );
} );
