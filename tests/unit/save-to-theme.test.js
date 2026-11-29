/**
 * Save goes to the theme: what the editor says about a save, and which rows of the
 * Templates list are offered Save to theme.
 */

import {
	canResetTemplate,
	canSaveToTheme,
	chosenStyleVariation,
	customizedMessage,
	isCustomizedTemplate,
	isFontLibraryOpen,
	isPartialVariation,
	isStylesSaveRequest,
	isTemplateCreateRequest,
	isTemplateSaveRequest,
	refusalMessage,
	pathsOf,
	savedToThemeMessage,
	siteSaveNotesOf,
	themeSaveOf,
	wentToThemeOnly,
} from '../../src/utils/saveToTheme';
import { resetSettings } from '../../src/site-editor/settings';
import templateActions, {
	isSavableToTheme,
} from '../../src/site-editor/template-actions';

const ON = { saveToTheme: { enabled: true }, themeWrite: { allowed: true } };

describe( 'canSaveToTheme', () => {
	it( 'is true when the switch is on and the theme can be written', () => {
		expect( canSaveToTheme( ON ) ).toBe( true );
	} );

	it( 'is false with the switch off, or when nothing was printed', () => {
		expect(
			canSaveToTheme( { ...ON, saveToTheme: { enabled: false } } )
		).toBe( false );
		expect( canSaveToTheme( undefined ) ).toBe( false );
		expect( canSaveToTheme( {} ) ).toBe( false );
	} );

	it( 'is false when the theme’s files cannot be changed', () => {
		expect(
			canSaveToTheme( { ...ON, themeWrite: { allowed: false } } )
		).toBe( false );
	} );
} );

describe( 'isCustomizedTemplate', () => {
	it( 'is a template or a part with something saved on the site', () => {
		expect(
			isCustomizedTemplate( { type: 'wp_template', source: 'custom' } )
		).toBe( true );
		expect(
			isCustomizedTemplate( {
				type: 'wp_template_part',
				source: 'custom',
			} )
		).toBe( true );
	} );

	it( 'is not one that comes from the theme’s file or a plugin', () => {
		expect(
			isCustomizedTemplate( { type: 'wp_template', source: 'theme' } )
		).toBe( false );
		expect(
			isCustomizedTemplate( { type: 'wp_template', source: 'plugin' } )
		).toBe( false );
	} );

	it( 'is nothing else', () => {
		expect( isCustomizedTemplate( undefined ) ).toBe( false );
		expect(
			isCustomizedTemplate( { type: 'wp_block', source: 'custom' } )
		).toBe( false );
		expect( isCustomizedTemplate( { type: 'page' } ) ).toBe( false );
	} );
} );

describe( 'canResetTemplate', () => {
	it( 'needs something of the theme’s or a plugin’s to go back to', () => {
		expect(
			canResetTemplate( {
				type: 'wp_template_part',
				source: 'custom',
				has_theme_file: true,
			} )
		).toBe( true );
		expect(
			canResetTemplate( {
				type: 'wp_template',
				source: 'custom',
				has_theme_file: false,
				plugin: 'acme',
			} )
		).toBe( true );
		expect(
			canResetTemplate( {
				type: 'wp_template',
				source: 'custom',
				has_theme_file: false,
			} )
		).toBe( false );
		expect(
			canResetTemplate( {
				type: 'wp_template',
				source: 'theme',
				has_theme_file: true,
			} )
		).toBe( false );
	} );
} );

describe( 'customizedMessage', () => {
	it( 'names the kind of thing in WordPress’s words', () => {
		expect( customizedMessage( 'wp_template' ) ).toBe(
			'This template has customizations that aren’t in the theme.'
		);
		expect( customizedMessage( 'wp_template_part' ) ).toBe(
			'This template part has customizations that aren’t in the theme.'
		);
	} );
} );

describe( 'themeSaveOf', () => {
	it( 'reads where a save went from its response', () => {
		expect(
			themeSaveOf( {
				id: 'acme//header',
				pattern_builder_theme_save: {
					path: 'parts/header.html',
					notes: [ 'A note.' ],
				},
			} )
		).toEqual( {
			path: 'parts/header.html',
			notes: [ 'A note.' ],
			files: [],
		} );
	} );

	it( 'is null for a response that says nothing of the theme', () => {
		expect( themeSaveOf( { id: 'acme//header' } ) ).toBeNull();
		expect( themeSaveOf( undefined ) ).toBeNull();
		expect(
			themeSaveOf( { pattern_builder_theme_save: { path: '' } } )
		).toBeNull();
	} );

	it( 'gives a save without notes an empty list', () => {
		expect(
			themeSaveOf( {
				pattern_builder_theme_save: { path: 'templates/index.html' },
			} )
		).toEqual( { path: 'templates/index.html', notes: [], files: [] } );
	} );

	it( 'reads the files a save of styles brought into the theme', () => {
		expect(
			themeSaveOf( {
				pattern_builder_theme_save: {
					path: 'theme.json',
					files: [ 'assets/fonts/inter-400-normal.woff2', 7 ],
				},
			} )
		).toEqual( {
			path: 'theme.json',
			notes: [],
			files: [ 'assets/fonts/inter-400-normal.woff2' ],
		} );
	} );
} );

describe( 'isFontLibraryOpen', () => {
	it( 'is true while the Font Library’s window is in the page', () => {
		document.body.innerHTML = '<div class="font-library-modal"></div>';
		expect( isFontLibraryOpen( document ) ).toBe( true );

		document.body.innerHTML = '<div class="components-modal"></div>';
		expect( isFontLibraryOpen( document ) ).toBe( false );
	} );

	it( 'is false where there is no page to look at', () => {
		expect( isFontLibraryOpen( undefined ) ).toBe( false );
	} );
} );

describe( 'pathsOf', () => {
	it( 'names each save’s file and then the files it brought in', () => {
		expect(
			pathsOf( [
				{ path: 'parts/header.html', notes: [] },
				{
					path: 'theme.json',
					notes: [],
					files: [
						'assets/fonts/inter-400-normal.woff2',
						'assets/fonts/inter-700-normal.woff2',
					],
				},
			] )
		).toEqual( [
			'parts/header.html',
			'theme.json',
			'assets/fonts/inter-400-normal.woff2',
			'assets/fonts/inter-700-normal.woff2',
		] );
	} );

	it( 'makes a font and its theme.json one message', () => {
		expect(
			savedToThemeMessage(
				pathsOf( [
					{
						path: 'theme.json',
						files: [ 'assets/fonts/inter-400-normal.woff2' ],
					},
				] )
			)
		).toBe(
			'Saved to theme · theme.json, assets/fonts/inter-400-normal.woff2'
		);
	} );
} );

describe( 'isTemplateSaveRequest', () => {
	it( 'is a create or an update of a template or a part', () => {
		expect(
			isTemplateSaveRequest( {
				method: 'PUT',
				path: '/wp/v2/template-parts/acme//header?_locale=user',
			} )
		).toBe( true );
		expect(
			isTemplateSaveRequest( {
				method: 'POST',
				path: '/wp/v2/templates',
			} )
		).toBe( true );
	} );

	it( 'is not a read, a delete, or another route', () => {
		expect(
			isTemplateSaveRequest( { path: '/wp/v2/templates/acme//index' } )
		).toBe( false );
		expect(
			isTemplateSaveRequest( {
				method: 'DELETE',
				path: '/wp/v2/templates/acme//index',
			} )
		).toBe( false );
		expect(
			isTemplateSaveRequest( { method: 'POST', path: '/wp/v2/pages/3' } )
		).toBe( false );
		expect(
			isTemplateSaveRequest( {
				method: 'POST',
				path: '/wp/v2/templates-of-doom',
			} )
		).toBe( false );
	} );
} );

describe( 'isStylesSaveRequest', () => {
	it( 'is a write to the site’s Global Styles', () => {
		expect(
			isStylesSaveRequest( {
				method: 'PUT',
				path: '/wp/v2/global-styles/12?_locale=user',
			} )
		).toBe( true );
		expect(
			isStylesSaveRequest( {
				method: 'POST',
				url: 'https://example.com/wp-json/wp/v2/global-styles/12',
			} )
		).toBe( true );
	} );

	it( 'is not a read, a revision, or the theme’s own styles', () => {
		expect(
			isStylesSaveRequest( { path: '/wp/v2/global-styles/12' } )
		).toBe( false );
		expect(
			isStylesSaveRequest( {
				method: 'POST',
				path: '/wp/v2/global-styles/12/revisions',
			} )
		).toBe( false );
		expect(
			isStylesSaveRequest( {
				method: 'POST',
				path: '/wp/v2/global-styles/themes/simple-theme',
			} )
		).toBe( false );
		expect( isStylesSaveRequest( undefined ) ).toBe( false );
	} );
} );

describe( 'chosenStyleVariation', () => {
	const dark = {
		title: 'Dark',
		settings: { color: { palette: { theme: [ { slug: 'base' } ] } } },
		styles: {
			color: { background: '#000' },
			border: { radius: '2px' },
			css: '.dark {}',
		},
	};
	const sunrise = {
		title: 'Sunrise',
		settings: { color: { palette: { theme: [ { slug: 'sun' } ] } } },
	};
	const serif = {
		title: 'Serif',
		styles: { typography: { fontFamily: 'serif' } },
	};
	const variations = [ sunrise, serif, dark ];

	it( 'is the variation the styles are, whatever CSS was joined to it', () => {
		expect(
			chosenStyleVariation(
				{
					settings: dark.settings,
					styles: { ...dark.styles, css: '.dark {} .mine {}' },
				},
				variations
			)
		).toBe( 'Dark' );
	} );

	it( 'is the theme’s own styles when the styles hold nothing', () => {
		expect( chosenStyleVariation( {}, variations ) ).toBe( '' );
		expect(
			chosenStyleVariation(
				{ settings: {}, styles: { blocks: {} } },
				variations
			)
		).toBe( '' );
	} );

	it( 'says nothing of styles that are a variation with changes, or colors alone', () => {
		expect(
			chosenStyleVariation(
				{
					settings: dark.settings,
					styles: { ...dark.styles, color: { background: '#111' } },
				},
				variations
			)
		).toBeUndefined();
		expect(
			chosenStyleVariation( { settings: sunrise.settings }, variations )
		).toBeUndefined();
		expect(
			chosenStyleVariation( { styles: serif.styles }, undefined )
		).toBeUndefined();
	} );

	it( 'knows a variation of colors or of typography alone', () => {
		expect( isPartialVariation( sunrise ) ).toBe( true );
		expect( isPartialVariation( serif ) ).toBe( true );
		expect( isPartialVariation( dark ) ).toBe( false );
	} );
} );

describe( 'siteSaveNotesOf', () => {
	it( 'is why a save of styles wrote no file of the theme’s', () => {
		expect(
			siteSaveNotesOf( {
				pattern_builder_theme_save: { path: '', notes: [ 'Why.' ] },
			} )
		).toEqual( [ 'Why.' ] );
	} );

	it( 'is nothing for a save that went to the theme, or to core', () => {
		expect(
			siteSaveNotesOf( {
				pattern_builder_theme_save: {
					path: 'theme.json',
					notes: [ 'Note.' ],
				},
			} )
		).toEqual( [] );
		expect( siteSaveNotesOf( { id: 3 } ) ).toEqual( [] );
		expect( siteSaveNotesOf( undefined ) ).toEqual( [] );
	} );
} );

describe( 'wentToThemeOnly', () => {
	const part = { kind: 'postType', name: 'wp_template_part', key: 'a//b' };
	const styles = { kind: 'root', name: 'globalStyles', key: 12 };
	const page = { kind: 'postType', name: 'page', key: 3 };

	it( 'is true for templates, and for styles whose save wrote a file', () => {
		expect( wentToThemeOnly( [ part ], false ) ).toBe( true );
		expect( wentToThemeOnly( [ part, styles ], true ) ).toBe( true );
	} );

	it( 'is false when styles stayed on the site, or something else was saved', () => {
		expect( wentToThemeOnly( [ part, styles ], false ) ).toBe( false );
		expect( wentToThemeOnly( [ styles, page ], true ) ).toBe( false );
	} );
} );

describe( 'isTemplateCreateRequest', () => {
	it( 'is a POST to the collection', () => {
		expect(
			isTemplateCreateRequest( {
				method: 'POST',
				path: '/wp/v2/templates?_locale=user',
			} )
		).toBe( true );
		expect(
			isTemplateCreateRequest( {
				method: 'POST',
				path: '/wp/v2/template-parts',
			} )
		).toBe( true );
	} );

	it( 'is not an update of one template', () => {
		expect(
			isTemplateCreateRequest( {
				method: 'PUT',
				path: '/wp/v2/templates/acme//index',
			} )
		).toBe( false );
		expect(
			isTemplateCreateRequest( {
				method: 'POST',
				path: '/wp/v2/templates/acme//index',
			} )
		).toBe( false );
	} );
} );

describe( 'savedToThemeMessage', () => {
	it( 'names the file', () => {
		expect( savedToThemeMessage( [ 'parts/header.html' ] ) ).toBe(
			'Saved to theme · parts/header.html'
		);
	} );

	it( 'names each of a few files once', () => {
		expect(
			savedToThemeMessage( [
				'parts/header.html',
				'templates/index.html',
				'parts/header.html',
			] )
		).toBe( 'Saved to theme · parts/header.html, templates/index.html' );
	} );

	it( 'counts more than three', () => {
		expect(
			savedToThemeMessage( [ 'a.html', 'b.html', 'c.html', 'd.html' ] )
		).toBe( 'Saved to theme · 4 files' );
	} );

	it( 'follows WordPress’s own words when other things were saved too', () => {
		expect(
			savedToThemeMessage( [ 'parts/header.html' ], 'Site updated.' )
		).toBe( 'Site updated. Saved to theme · parts/header.html' );
	} );

	it( 'says nothing when nothing went to the theme', () => {
		expect( savedToThemeMessage( [], 'Site updated.' ) ).toBe( '' );
	} );
} );

describe( 'refusalMessage', () => {
	it( 'is the server’s reason for a refusal of this plugin’s', () => {
		expect(
			refusalMessage( {
				code: 'pattern_builder_site_data',
				message: 'Nothing was saved, because…',
				data: { status: 400 },
			} )
		).toBe( 'Nothing was saved, because…' );
		expect(
			refusalMessage( {
				code: 'pb_template_has_php',
				message: 'The template was not stored.',
			} )
		).toBe( 'The template was not stored.' );
	} );

	it( 'is any other refusal that comes in plain words', () => {
		expect(
			refusalMessage( {
				code: 'rest_cannot_manage_templates',
				message: 'Sorry, you are not allowed to do that.',
				data: { status: 403 },
			} )
		).toBe( 'Sorry, you are not allowed to do that.' );
	} );

	it( 'leaves a failed server and a lost connection to the editor', () => {
		expect(
			refusalMessage( {
				code: 'internal_server_error',
				message: 'There has been a critical error.',
				data: { status: 500 },
			} )
		).toBe( '' );
		expect(
			refusalMessage( {
				code: 'invalid_json',
				message: 'The response is not a valid JSON response.',
			} )
		).toBe( '' );
		expect( refusalMessage( undefined ) ).toBe( '' );
	} );
} );

describe( 'Save to theme on a row', () => {
	const print = ( settings ) => {
		document.head.innerHTML = `<script type="application/json" id="wp-script-module-data-@pattern-builder/template-actions">${ JSON.stringify(
			settings
		) }</script>`;
		resetSettings();
	};
	const customized = {
		id: 'acme//page',
		type: 'wp_template',
		source: 'custom',
		has_theme_file: true,
	};

	afterEach( () => {
		document.head.innerHTML = '';
		resetSettings();
	} );

	it( 'is offered on a customized template and a customized part', () => {
		print( ON );

		expect( isSavableToTheme( customized ) ).toBe( true );
		expect(
			isSavableToTheme( { ...customized, type: 'wp_template_part' } )
		).toBe( true );
	} );

	it( 'is offered on a template made on the site, which has no file yet', () => {
		print( ON );

		expect(
			isSavableToTheme( { ...customized, has_theme_file: false } )
		).toBe( true );
	} );

	it( 'is not offered on a row nothing is hiding', () => {
		print( ON );

		expect( isSavableToTheme( { ...customized, source: 'theme' } ) ).toBe(
			false
		);
	} );

	it( 'is not offered with the switch off or a theme that cannot be written', () => {
		print( { ...ON, saveToTheme: { enabled: false } } );
		expect( isSavableToTheme( customized ) ).toBe( false );

		print( { ...ON, themeWrite: { allowed: false } } );
		expect( isSavableToTheme( customized ) ).toBe( false );
	} );

	it( 'gives the action registered in PHP its JavaScript half', () => {
		const action = templateActions[ 'pattern-builder-save-to-theme' ];

		expect( action.isEligible ).toBe( isSavableToTheme );
		expect( typeof action.callback ).toBe( 'function' );
		expect( action.supportsBulk ).toBe( true );
	} );
} );
