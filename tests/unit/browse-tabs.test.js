/**
 * The tabs of Appearance → Pattern Builder, and the one it opens on, for each
 * WordPress and each kind of visit.
 */

import { browseTabs, initialTab } from '../../src/admin/tabs';

const keys = ( tabs ) => tabs.map( ( tab ) => tab.key );
const labels = ( tabs ) => tabs.map( ( tab ) => tab.label );

const before = browseTabs( false );
const withSiteEditor = browseTabs( true );

describe( 'the tabs', () => {
	it( 'are the six there have always been, before WordPress 7.2', () => {
		expect( keys( before ) ).toEqual( [
			'theme',
			'user',
			'plugin',
			'uploaded',
			'community',
			'agents',
		] );
		expect( labels( before ) ).toEqual( [
			'Theme',
			'User',
			'Plugin',
			'My collections',
			'Directory',
			'Agent',
		] );
	} );

	it( 'lead with what the Site Editor has no place for, and keep the two lists it leaves patterns out of', () => {
		expect( keys( withSiteEditor ) ).toEqual( [
			'uploaded',
			'community',
			'agents',
			'theme',
			'plugin',
		] );
		expect( labels( withSiteEditor ) ).toEqual( [
			'My collections',
			'Directory',
			'Agent',
			'Theme',
			'Plugin',
		] );
	} );

	it( 'give a tab one key and one name on every WordPress', () => {
		const names = Object.fromEntries(
			before.map( ( tab ) => [ tab.key, tab.label ] )
		);

		withSiteEditor.forEach( ( tab ) =>
			expect( names[ tab.key ] ).toBe( tab.label )
		);
	} );
} );

describe( 'the tab the screen opens on', () => {
	it.each( [
		// tabs, connected, requested, expected
		[ 'before 7.2, disconnected', before, false, undefined, 'theme' ],
		[ 'before 7.2, connected', before, true, undefined, 'theme' ],
		[ 'on 7.2, disconnected', withSiteEditor, false, undefined, 'theme' ],
		[ 'on 7.2, connected', withSiteEditor, true, undefined, 'uploaded' ],
	] )( '%s', ( name, tabs, connected, requested, expected ) => {
		expect( initialTab( { tabs, connected, requested } ) ).toBe( expected );
	} );

	it.each( [
		[ before, false ],
		[ before, true ],
		[ withSiteEditor, false ],
		[ withSiteEditor, true ],
	] )( 'is the one the address names, whoever asks', ( tabs, connected ) => {
		keys( tabs ).forEach( ( requested ) =>
			expect( initialTab( { tabs, connected, requested } ) ).toBe(
				requested
			)
		);
	} );

	it( 'is Theme for user on 7.2, where that tab’s patterns are in the Site Editor', () => {
		[ false, true ].forEach( ( connected ) =>
			expect(
				initialTab( {
					tabs: withSiteEditor,
					connected,
					requested: 'user',
				} )
			).toBe( 'theme' )
		);
	} );

	it( 'is Theme for an address naming no tab there has ever been', () => {
		[ before, withSiteEditor ].forEach( ( tabs ) =>
			expect(
				initialTab( { tabs, connected: true, requested: 'nonsense' } )
			).toBe( 'theme' )
		);
	} );

	it( 'treats an empty tab in the address as none', () => {
		expect(
			initialTab( {
				tabs: withSiteEditor,
				connected: true,
				requested: '',
			} )
		).toBe( 'uploaded' );
	} );
} );
