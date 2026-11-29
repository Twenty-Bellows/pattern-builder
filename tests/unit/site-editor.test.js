/**
 * The script modules behind the Site Editor's Patterns list: which rows are
 * theme patterns, which pattern a row stands for, and what the server told the
 * modules about the site.
 */

import {
	SYNCED_INSTANCE_SUFFIX,
	getPatternSlug,
	getThemePattern,
	isThemePatternItem,
} from '../../src/site-editor/pattern-item';
import { getSettings, resetSettings } from '../../src/site-editor/settings';
import actions from '../../src/site-editor/pattern-actions';
import { getEditUrl } from '../../src/site-editor/edit-url';

// The actions module reaches the data stores and the dialogs; neither is under test here.
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '../../src/utils/patternConversion', () => ( {} ) );
jest.mock( '../../src/site-editor/dialogs', () => ( {} ) );

const themeRow = {
	type: 'pattern',
	name: 'acme/hero',
	title: 'Hero',
	patternBuilderSource: 'theme',
};
const syncedRow = {
	...themeRow,
	name: 'acme/hero' + SYNCED_INSTANCE_SUFFIX,
};
const pluginRow = { type: 'pattern', name: 'shop/banner', title: 'Banner' };
const userRow = { type: 'wp_block', id: 12, title: { raw: 'Mine' } };

describe( 'getPatternSlug', () => {
	it( 'is the name of a row', () => {
		expect( getPatternSlug( themeRow ) ).toBe( 'acme/hero' );
	} );

	it( 'maps the entry that inserts a synced pattern back to the pattern', () => {
		expect( syncedRow.name ).toBe( 'acme/hero--synced-instance' );
		expect( getPatternSlug( syncedRow ) ).toBe( 'acme/hero' );
	} );

	it( 'only takes the suffix off the end', () => {
		expect(
			getPatternSlug( { name: 'acme/a--synced-instance-notes' } )
		).toBe( 'acme/a--synced-instance-notes' );
	} );

	it( 'is empty for a row with no name', () => {
		expect( getPatternSlug( userRow ) ).toBe( '' );
		expect( getPatternSlug( undefined ) ).toBe( '' );
	} );
} );

describe( 'isThemePatternItem', () => {
	it( 'accepts a registered pattern the server marked as the theme’s', () => {
		expect( isThemePatternItem( themeRow ) ).toBe( true );
		expect( isThemePatternItem( syncedRow ) ).toBe( true );
	} );

	it( 'refuses a pattern a plugin registered', () => {
		expect( isThemePatternItem( pluginRow ) ).toBe( false );
	} );

	it( 'refuses a user pattern and a template part', () => {
		expect( isThemePatternItem( userRow ) ).toBe( false );
		expect(
			isThemePatternItem( {
				type: 'wp_template_part',
				patternBuilderSource: 'theme',
				name: 'header',
			} )
		).toBe( false );
	} );
} );

describe( 'getThemePattern', () => {
	it( 'gives the pattern the shape the rest of the plugin passes around', () => {
		expect( getThemePattern( syncedRow ) ).toEqual( {
			id: 'acme/hero',
			name: 'acme/hero',
			title: 'Hero',
			source: 'theme',
		} );
	} );

	it( 'is null for any other row', () => {
		expect( getThemePattern( pluginRow ) ).toBeNull();
		expect( getThemePattern( userRow ) ).toBeNull();
	} );
} );

describe( 'getSettings', () => {
	afterEach( () => {
		document.body.innerHTML = '';
		resetSettings();
	} );

	it( 'reads what WordPress printed for one of the plugin’s modules', () => {
		document.body.innerHTML =
			'<script type="application/json" id="wp-script-module-data-@wordpress/other">{"stylesheet":"no"}</script>' +
			'<script type="application/json" id="wp-script-module-data-@pattern-builder/pattern-actions">{"stylesheet":"acme","restNamespace":"pattern-builder/v1"}</script>';

		expect( getSettings() ).toEqual( {
			stylesheet: 'acme',
			restNamespace: 'pattern-builder/v1',
		} );
	} );

	it( 'is empty when nothing was printed, or nothing readable', () => {
		expect( getSettings() ).toEqual( {} );

		resetSettings();
		document.body.innerHTML =
			'<script type="application/json" id="wp-script-module-data-@pattern-builder/pattern-actions">{</script>';
		expect( getSettings() ).toEqual( {} );
	} );
} );

describe( 'the actions module', () => {
	const edit = actions[ 'pattern-builder-edit' ];
	const here = encodeURIComponent( window.location.href );

	beforeEach( () => {
		delete window.patternBuilderSettings;
		resetSettings();
	} );

	afterEach( () => {
		document.body.innerHTML = '';
		resetSettings();
	} );

	it( 'gives Edit a callback, which WordPress requires of an action', () => {
		expect( typeof edit.callback ).toBe( 'function' );
	} );

	it( 'offers Edit on theme pattern rows only', () => {
		expect( edit.isEligible( themeRow ) ).toBe( true );
		expect( edit.isEligible( syncedRow ) ).toBe( true );
		expect( edit.isEligible( pluginRow ) ).toBe( false );
		expect( edit.isEligible( userRow ) ).toBe( false );
	} );

	it( 'opens the pattern a synced row stands for, at the address the server gave the module', () => {
		document.body.innerHTML =
			'<script type="application/json" id="wp-script-module-data-@pattern-builder/pattern-actions">{"adminEditorUrl":"http://example.org/wp-admin/themes.php?page=pattern-builder"}</script>';

		expect( getEditUrl( syncedRow ) ).toBe(
			'http://example.org/wp-admin/themes.php?page=pattern-builder' +
				'&pattern=acme%2Fhero&back=' +
				here
		);
	} );

	it( 'needs nothing a classic bundle leaves on the window', () => {
		expect( getEditUrl( themeRow ) ).toBe(
			'themes.php?page=pattern-builder&pattern=acme%2Fhero&back=' + here
		);
	} );

	it( 'goes nowhere for a row that is not a theme pattern', () => {
		expect( getEditUrl( pluginRow ) ).toBe( '' );
		expect( getEditUrl( userRow ) ).toBe( '' );
		expect( () => edit.callback( [ pluginRow ] ) ).not.toThrow();
	} );
} );
