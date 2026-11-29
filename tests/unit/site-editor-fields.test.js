/**
 * The two fields Pattern Builder changes in the Site Editor's Patterns list:
 * what each kind of row is labelled, how the label sorts, and whose title is a
 * link.
 */

import { renderToString } from '@wordpress/element';

import fields, { getPatternLabel } from '../../src/site-editor/pattern-fields';
import {
	getPatternKind,
	isSyncedPattern,
} from '../../src/site-editor/pattern-item';
import { resetSettings } from '../../src/site-editor/settings';

jest.mock(
	'@wordpress/core-fields/wp_block',
	() => ( {
		__esModule: true,
		default: {
			title: {
				getValue: ( { item } ) =>
					( item.title?.raw ?? item.title ?? '' ).replace(
						'&amp;',
						'&'
					) || '(no title)',
				render: ( { item } ) => (
					<span data-testid="core-title">
						{ item.title?.raw ?? item.title }
					</span>
				),
			},
			'sync-status': {
				render: () => <span data-testid="core-status">core</span>,
			},
		},
	} ),
	{ virtual: true }
);

const rows = {
	theme: {
		type: 'pattern',
		name: 'acme/hero',
		title: 'Hero &amp; more',
		patternBuilderSource: 'theme',
		patternBuilderSynced: false,
	},
	themeSynced: {
		type: 'pattern',
		name: 'acme/footer--synced-instance',
		title: 'Footer',
		patternBuilderSource: 'theme',
		patternBuilderSynced: true,
	},
	site: {
		type: 'wp_block',
		id: 12,
		title: { raw: 'Mine' },
		wp_pattern_sync_status: 'unsynced',
	},
	siteByMeta: {
		type: 'wp_block',
		id: 13,
		title: { raw: 'Mine too' },
		meta: { wp_pattern_sync_status: 'unsynced' },
	},
	siteSynced: { type: 'wp_block', id: 14, title: { raw: 'Shared' } },
	themeDirectory: {
		type: 'pattern',
		name: 'directory/hero',
		title: 'Directory hero',
		patternBuilderSource: 'theme-directory',
	},
	plugin: {
		type: 'pattern',
		name: 'shop/banner',
		title: 'Banner',
		patternBuilderSource: 'plugin',
	},
	unmarked: { type: 'pattern', name: 'other/thing', title: 'Thing' },
	templatePart: { type: 'wp_template_part', id: 'acme//header' },
};

describe( 'getPatternKind and isSyncedPattern', () => {
	it.each( [
		[ 'theme', 'theme', false ],
		[ 'themeSynced', 'theme', true ],
		[ 'site', 'site', false ],
		[ 'siteByMeta', 'site', false ],
		[ 'siteSynced', 'site', true ],
		[ 'themeDirectory', 'theme-directory', false ],
		[ 'plugin', 'plugin', false ],
		[ 'unmarked', null, false ],
		[ 'templatePart', null, false ],
	] )( 'reads the %s row', ( row, kind, synced ) => {
		expect( getPatternKind( rows[ row ] ) ).toBe( kind );
		expect( isSyncedPattern( rows[ row ] ) ).toBe( synced );
	} );

	it( 'does not take a theme pattern’s name for its sync status', () => {
		expect(
			isSyncedPattern( {
				...rows.themeSynced,
				patternBuilderSynced: false,
			} )
		).toBe( false );
	} );
} );

describe( 'getPatternLabel', () => {
	it.each( [
		[ 'theme', 'Theme' ],
		[ 'themeSynced', 'Theme · Synced' ],
		[ 'site', 'Site' ],
		[ 'siteByMeta', 'Site' ],
		[ 'siteSynced', 'Site · Synced' ],
		[ 'themeDirectory', 'Theme' ],
		[ 'plugin', 'Plugin' ],
		[ 'unmarked', '' ],
		[ 'templatePart', '' ],
	] )( 'labels the %s row', ( row, label ) => {
		expect( getPatternLabel( rows[ row ] ) ).toBe( label );
	} );
} );

/**
 * Renders a field for a row into a detached element.
 *
 * @param {Function} Field A field's `render`.
 * @param {Object}   item  The row.
 * @return {HTMLElement} What it rendered.
 */
const rendered = ( Field, item ) => {
	const container = document.createElement( 'div' );
	container.innerHTML = renderToString( <Field item={ item } /> );
	return container;
};

describe( 'the title field', () => {
	const Title = fields.title.render;

	beforeEach( () => {
		delete window.patternBuilderSettings;
		resetSettings();
	} );

	it( 'makes a theme pattern’s title a link to the editor, named by the title', () => {
		const link = rendered( Title, rows.themeSynced ).querySelector( 'a' );

		expect( link.textContent ).toBe( 'Footer' );
		expect( link.getAttribute( 'href' ) ).toContain(
			'themes.php?page=pattern-builder&pattern=acme%2Ffooter&back='
		);
		expect( link.closest( '[data-testid="core-title"]' ) ).toBeNull();
	} );

	it( 'shows the title as WordPress words it', () => {
		expect(
			rendered( Title, rows.theme ).querySelector( 'a' ).textContent
		).toBe( 'Hero & more' );
		expect(
			rendered( Title, { ...rows.theme, title: '' } ).querySelector( 'a' )
				.textContent
		).toBe( '(no title)' );
	} );

	it( 'keeps a long title on one line, cut short', () => {
		const link = rendered( Title, rows.theme ).querySelector( 'a' );

		expect( link.style.textOverflow ).toBe( 'ellipsis' );
		expect( link.style.whiteSpace ).toBe( 'nowrap' );
	} );

	it( 'gives the sync status field nothing but a way to draw itself', () => {
		expect( Object.keys( fields[ 'sync-status' ] ) ).toEqual( [
			'render',
		] );
	} );

	it.each( [
		'site',
		'siteSynced',
		'themeDirectory',
		'plugin',
		'unmarked',
		'templatePart',
	] )( 'leaves the %s row’s title to WordPress', ( row ) => {
		const title = rendered( Title, rows[ row ] );

		expect(
			title.querySelector( '[data-testid="core-title"]' )
		).not.toBeNull();
		expect( title.querySelector( 'a' ) ).toBeNull();
	} );
} );

describe( 'the label field', () => {
	const Label = fields[ 'sync-status' ].render;

	it.each( [
		[ 'theme', 'Theme' ],
		[ 'themeSynced', 'Theme · Synced' ],
		[ 'site', 'Site' ],
		[ 'siteSynced', 'Site · Synced' ],
		[ 'themeDirectory', 'Theme' ],
		[ 'plugin', 'Plugin' ],
	] )( 'shows the %s row’s label as text', ( row, label ) => {
		const status = rendered( Label, rows[ row ] );

		expect( status.textContent ).toBe( label );
		expect(
			status.querySelector( '[data-testid="core-status"]' )
		).toBeNull();
	} );

	it.each( [ 'unmarked', 'templatePart' ] )(
		'leaves the %s row to WordPress',
		( row ) => {
			expect(
				rendered( Label, rows[ row ] ).querySelector(
					'[data-testid="core-status"]'
				)
			).not.toBeNull();
		}
	);
} );
