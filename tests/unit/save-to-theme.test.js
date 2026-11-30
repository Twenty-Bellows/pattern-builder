/**
 * Save goes to the theme: what the editor says about a save, and which rows of the
 * Templates list are offered Save to theme.
 */

import { dispatch } from '@wordpress/data';

import {
	OWN_SAVE_ENDED,
	canResetTemplate,
	canSaveToTheme,
	chosenStyleVariation,
	customizedMessage,
	candidatePatterns,
	customizedStylesMessage,
	nextStyleClaim,
	stylesToSave,
	isCustomizedTemplate,
	isFontLibraryOpen,
	isMenuSaveRequest,
	isPartialVariation,
	isStylesSaveRequest,
	isTemplateCreateRequest,
	menuOfRequest,
	isTemplateSaveRequest,
	isRefusedFailure,
	panelWordsInstead,
	refusalMessage,
	pathsOf,
	savedToThemeMessage,
	siteSaveNotesOf,
	styleSaveNotesOf,
	stylesOfRequest,
	templateMadeBy,
	templateOfRequest,
	templatesShowingMenu,
	themeSaveOf,
	wentToThemeOnly,
	witnessesOf,
} from '../../src/utils/saveToTheme';
import { resetSettings } from '../../src/site-editor/settings';
import templateActions, {
	isSavableToTheme,
	saveToTheme,
} from '../../src/site-editor/template-actions';

jest.mock( '@wordpress/data', () => ( { dispatch: jest.fn() } ) );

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
					patterns: [ 'acme/template-media-header-image' ],
				},
			} )
		).toEqual( {
			path: 'parts/header.html',
			notes: [ 'A note.' ],
			patterns: [ 'acme/template-media-header-image' ],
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

	it( 'gives a save without notes or patterns empty lists', () => {
		expect(
			themeSaveOf( {
				pattern_builder_theme_save: { path: 'templates/index.html' },
			} )
		).toEqual( {
			path: 'templates/index.html',
			notes: [],
			patterns: [],
			files: [],
		} );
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
			patterns: [],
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

describe( 'stylesToSave', () => {
	const unsaved = { path: 'theme.json', buildsOn: '' };

	it( 'is what the server said with the styles, whatever the page was printed with', () => {
		expect(
			stylesToSave(
				{ pattern_builder_styles: { unsaved } },
				{ saveToTheme: { stylesToSave: null } }
			)
		).toEqual( unsaved );
		expect(
			stylesToSave(
				{ pattern_builder_styles: { unsaved: null } },
				{ saveToTheme: { stylesToSave: unsaved } }
			)
		).toBeNull();
	} );

	it( 'is what the page was printed with until the styles are read', () => {
		expect(
			stylesToSave( undefined, {
				saveToTheme: { stylesToSave: unsaved },
			} )
		).toEqual( unsaved );
		expect( stylesToSave( { id: 4 }, { saveToTheme: {} } ) ).toBeNull();
		expect( stylesToSave( undefined, undefined ) ).toBeNull();
	} );

	it( 'names the file, and the variation the styles build on with the other way to save them', () => {
		expect( customizedStylesMessage( unsaved ) ).toBe(
			'These styles have customizations that aren’t in the theme. Save to theme writes them to theme.json.'
		);
		expect(
			customizedStylesMessage( {
				path: 'theme.json',
				buildsOn: 'Evening',
			} )
		).toBe(
			'These styles build on “Evening”. Save them as the theme’s default styles (theme.json), or choose “Evening” again to save changes to that variation.'
		);
	} );
} );

describe( 'nextStyleClaim', () => {
	const evening = {
		title: 'Evening',
		styles: { color: { background: '#000' }, border: { radius: '2px' } },
	};
	const variations = [ evening ];
	const tweaked = {
		styles: { ...evening.styles, color: { background: '#111' } },
	};
	const loose = { styles: { color: { text: '#123' } } };

	it( 'says nothing before a save or an edit in the page', () => {
		expect(
			nextStyleClaim( {
				hasEdits: false,
				saved: false,
				current: 'Evening',
				styles: evening,
				variations,
			} )
		).toBeUndefined();
	} );

	it( 'is the variation picked, and stays it while the pick is edited', () => {
		const picked = nextStyleClaim( {
			hasEdits: true,
			saved: false,
			styles: evening,
			variations,
		} );
		expect( picked ).toBe( 'Evening' );
		expect(
			nextStyleClaim( {
				hasEdits: true,
				saved: false,
				current: picked,
				styles: tweaked,
				variations,
			} )
		).toBe( 'Evening' );
	} );

	it( 'is the theme’s own styles once they are picked, and once a save left the site’s styles empty', () => {
		expect(
			nextStyleClaim( {
				hasEdits: true,
				saved: false,
				current: 'Evening',
				styles: {},
				variations,
			} )
		).toBe( '' );
		// A first save on the theme's own styles said nothing, and the second says ''.
		const afterSave = nextStyleClaim( {
			hasEdits: false,
			saved: true,
			atSave: undefined,
			styles: { settings: {}, styles: {} },
			variations,
		} );
		expect( afterSave ).toBe( '' );
		expect(
			nextStyleClaim( {
				hasEdits: true,
				saved: true,
				current: afterSave,
				styles: loose,
				variations,
			} )
		).toBe( '' );
	} );

	it( 'is the variation a save was written into, for the save after it', () => {
		// The site's styles are left equal to the variation as its file now reads.
		const now = { ...evening, styles: tweaked.styles };
		const afterSave = nextStyleClaim( {
			hasEdits: false,
			saved: true,
			atSave: 'Evening',
			styles: tweaked,
			variations: [ now ],
		} );
		expect( afterSave ).toBe( 'Evening' );
		expect(
			nextStyleClaim( {
				hasEdits: true,
				saved: true,
				current: afterSave,
				styles: { styles: { ...tweaked.styles, spacing: { gap: 0 } } },
				variations: [ now ],
			} )
		).toBe( 'Evening' );
	} );

	it( 'stands as the last save had it where that save left something on the site', () => {
		expect(
			nextStyleClaim( {
				hasEdits: false,
				saved: true,
				atSave: 'Evening',
				styles: loose,
				variations,
			} )
		).toBe( 'Evening' );
		expect(
			nextStyleClaim( {
				hasEdits: false,
				saved: true,
				atSave: undefined,
				styles: loose,
				variations,
			} )
		).toBeUndefined();
	} );

	it( 'goes back to what the last save had when a pick is undone', () => {
		expect(
			nextStyleClaim( {
				hasEdits: false,
				saved: true,
				atSave: undefined,
				current: 'Evening',
				styles: loose,
				variations,
			} )
		).toBeUndefined();
	} );
} );

describe( 'styleSaveNotesOf', () => {
	it( 'is every note of a save of styles, wherever it went', () => {
		expect(
			styleSaveNotesOf( {
				pattern_builder_theme_save: {
					path: 'theme.json',
					notes: [ 'One.' ],
				},
			} )
		).toEqual( [ 'One.' ] );
		expect(
			styleSaveNotesOf( {
				pattern_builder_theme_save: { path: '', notes: [ 'Two.' ] },
			} )
		).toEqual( [ 'Two.' ] );
		expect( styleSaveNotesOf( { id: 1 } ) ).toEqual( [] );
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

describe( 'isRefusedFailure', () => {
	const PAGE = 'Nothing was saved, because templates/page.html changed.';
	const FOOTER = 'Nothing was saved, because parts/footer.html changed.';
	const refusals = new Map( [
		[ 'wp_template/theme//page', { message: PAGE } ],
		[ 'wp_template_part/theme//footer', { message: FOOTER } ],
	] );
	const save = {
		refusals,
		refusedWords: new Set( [ PAGE, FOOTER ] ),
		currentPost: 'wp_template/theme//page',
		savingFailed: 'Saving failed.',
		everyFailureRefused: true,
	};
	const updating = {
		id: 'editor-save',
		status: 'error',
		content: 'Updating failed. Keep this page open and try updating again.',
	};
	const panel = ( content ) => ( {
		id: 'site-editor-save-success',
		status: 'error',
		content,
	} );

	it( 'is the Save panel’s notice, whatever it says, when every failure of the Save was refused', () => {
		for ( const message of [
			PAGE,
			FOOTER,
			'Saving failed.',
			'Sorry, you are not allowed to edit this page.',
		] ) {
			expect( isRefusedFailure( panel( message ), save ) ).toBe( true );
		}
	} );

	it( 'is a notice that says only that saving failed, or says a refusal’s words, when every failure was refused', () => {
		for ( const content of [
			'Saving failed.',
			`Saving failed. ${ PAGE }`,
		] ) {
			expect(
				isRefusedFailure(
					{ id: 'a-generated-id', status: 'error', content },
					save
				)
			).toBe( true );
		}
	} );

	it( 'is not the Save panel’s notice, nor “Saving failed.”, when something else of the Save failed too', () => {
		const unrefused = { ...save, everyFailureRefused: false };
		for ( const notice of [
			panel( PAGE ),
			panel( 'Saving failed.' ),
			{
				id: 'a-generated-id',
				status: 'error',
				content: 'Saving failed.',
			},
		] ) {
			expect( isRefusedFailure( notice, unrefused ) ).toBe( false );
		}
	} );

	it( 'is the editor’s own notice when what the editor holds was refused, whatever else failed', () => {
		expect( isRefusedFailure( updating, save ) ).toBe( true );
		expect(
			isRefusedFailure( updating, {
				...save,
				everyFailureRefused: false,
			} )
		).toBe( true );
		expect(
			isRefusedFailure( updating, { ...save, currentPost: 'page/12' } )
		).toBe( false );
		expect(
			isRefusedFailure(
				{ ...updating, content: `Updating failed. ${ FOOTER }` },
				{ ...save, currentPost: 'page/12' }
			)
		).toBe( false );
	} );

	it( 'is the Save panel’s notice when the only refusal of the Save was since forgotten and nothing else failed', () => {
		expect(
			isRefusedFailure( panel( PAGE ), {
				...save,
				refusals: new Map(),
				refusedWords: new Set( [ PAGE ] ),
			} )
		).toBe( true );
		expect(
			isRefusedFailure( panel( PAGE ), {
				...save,
				refusals: new Map(),
				refusedWords: new Set( [ PAGE ] ),
				everyFailureRefused: false,
			} )
		).toBe( false );
	} );

	it( 'is nothing when the Save had no refusal, and never a notice of the plugin’s or a success', () => {
		expect(
			isRefusedFailure( panel( 'Saving failed.' ), {
				...save,
				refusals: new Map(),
				refusedWords: new Set(),
			} )
		).toBe( false );
		// A refusal that stands from an earlier Save is not this Save's.
		expect(
			isRefusedFailure( panel( 'Saving failed.' ), {
				...save,
				refusedWords: new Set(),
			} )
		).toBe( false );
		expect(
			isRefusedFailure(
				{
					id: 'pattern-builder/save-to-theme-refused/wp_template/theme//page',
					status: 'error',
					content: PAGE,
				},
				save
			)
		).toBe( false );
		expect(
			isRefusedFailure( { ...updating, status: 'success' }, save )
		).toBe( false );
	} );

	it( 'knows a refusal’s words with their entities decoded, as WordPress says them', () => {
		const decode = ( text ) =>
			text.replace( /&#8220;/g, '“' ).replace( /&#8221;/g, '”' );
		const quoted =
			'Nothing was saved, because it places &#8220;Probe&#8221;.';
		const encoded = {
			...save,
			refusedWords: new Set( [ quoted ] ),
			everyFailureRefused: true,
			decode,
		};
		const notice = {
			id: 'a-generated-id',
			status: 'error',
			content:
				'Saving failed. Nothing was saved, because it places “Probe”.',
		};

		expect( isRefusedFailure( notice, encoded ) ).toBe( true );
		expect(
			isRefusedFailure( notice, { ...encoded, decode: undefined } )
		).toBe( false );
	} );

	it( 'is not a notice of another failure that is not the Save’s', () => {
		expect(
			isRefusedFailure(
				{
					id: 'a-generated-id',
					status: 'error',
					content: 'Sorry, you are not allowed to edit this page.',
				},
				save
			)
		).toBe( false );
	} );
} );

describe( 'panelWordsInstead', () => {
	const REFUSED = 'The header was refused.';
	const save = {
		refusedWords: new Set( [ REFUSED ] ),
		otherWords: '',
		savingFailed: 'Saving failed.',
	};
	const panel = ( content ) => ( {
		id: 'site-editor-save-success',
		status: 'error',
		content,
	} );

	it( 'is the first other failure’s words when the panel’s notice says a refusal’s', () => {
		expect(
			panelWordsInstead( panel( REFUSED ), {
				...save,
				otherWords: 'The menu could not be saved.',
			} )
		).toBe( 'The menu could not be saved.' );
	} );

	it( 'is “Saving failed.” when the other failures had no words', () => {
		expect( panelWordsInstead( panel( REFUSED ), save ) ).toBe(
			'Saving failed.'
		);
	} );

	it( 'compares and says the words with their entities decoded, as WordPress says them', () => {
		const decode = ( text ) => text.replace( /&amp;/g, '&' );
		const words = { ...save, decode };

		expect(
			panelWordsInstead( panel( 'The header &amp; footer.' ), {
				...words,
				refusedWords: new Set( [ 'The header &amp; footer.' ] ),
				otherWords: 'Menus &amp; pages could not be saved.',
			} )
		).toBe( 'Menus & pages could not be saved.' );
		expect(
			panelWordsInstead( panel( 'The header & footer.' ), {
				...words,
				refusedWords: new Set( [ 'The header &amp; footer.' ] ),
			} )
		).toBe( 'Saving failed.' );
		expect(
			panelWordsInstead( panel( 'The header & footer.' ), {
				...words,
				refusedWords: new Set( [ 'The header & footer.' ] ),
				otherWords: 'The header &amp; footer.',
			} )
		).toBe( '' );
	} );

	it( 'is nothing for a notice that says no refusal’s words, or is not the panel’s', () => {
		expect( panelWordsInstead( panel( 'Saving failed.' ), save ) ).toBe(
			''
		);
		expect(
			panelWordsInstead( panel( 'The menu could not be saved.' ), {
				...save,
				otherWords: 'The menu could not be saved.',
			} )
		).toBe( '' );
		expect(
			panelWordsInstead(
				{ id: 'editor-save', status: 'error', content: REFUSED },
				save
			)
		).toBe( '' );
		expect(
			panelWordsInstead(
				{ ...panel( REFUSED ), status: 'success' },
				save
			)
		).toBe( '' );
		expect(
			panelWordsInstead( panel( REFUSED ), {
				...save,
				refusedWords: new Set(),
			} )
		).toBe( '' );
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

	describe( 'when run', () => {
		const notices = {
			createErrorNotice: jest.fn(),
			createSuccessNotice: jest.fn(),
		};
		const ended = jest.fn();
		const listen = ( event ) => ended( event.detail );
		let saveEntityRecord;

		beforeEach( () => {
			saveEntityRecord = jest.fn();
			dispatch.mockImplementation( ( store ) =>
				store === 'core' ? { saveEntityRecord } : notices
			);
			window.addEventListener( OWN_SAVE_ENDED, listen );
		} );

		afterEach( () => {
			window.removeEventListener( OWN_SAVE_ENDED, listen );
			jest.clearAllMocks();
		} );

		it( 'names the files it wrote, and says it is done with them', async () => {
			saveEntityRecord.mockResolvedValue( {
				pattern_builder_theme_save: { path: 'templates/page.html' },
			} );

			await saveToTheme( [ customized ] );

			expect( ended ).toHaveBeenCalledWith( {
				records: [ { name: 'wp_template', key: 'acme//page' } ],
				paths: [ 'templates/page.html' ],
			} );
			expect( notices.createSuccessNotice ).toHaveBeenCalledWith(
				'Saved to theme · templates/page.html',
				expect.objectContaining( { type: 'snackbar' } )
			);
		} );

		it( 'leaves its files to the editor’s monitor when that names them', async () => {
			const name = ( event ) => event.preventDefault();
			window.addEventListener( OWN_SAVE_ENDED, name );
			const onActionPerformed = jest.fn();
			saveEntityRecord.mockResolvedValue( {
				pattern_builder_theme_save: { path: 'templates/page.html' },
			} );

			await saveToTheme( [ customized ], { onActionPerformed } );
			window.removeEventListener( OWN_SAVE_ENDED, name );

			expect( notices.createSuccessNotice ).not.toHaveBeenCalled();
			expect( onActionPerformed ).toHaveBeenCalledWith( [ customized ] );
		} );

		it( 'says a refusal decoded, under an id of its own, and says it is done', async () => {
			saveEntityRecord.mockRejectedValue( {
				code: 'pattern_builder_site_data',
				message:
					'Nothing was saved, because of “Tom &amp; Jerry &lt;b&gt;”.',
				data: { status: 409 },
			} );

			await saveToTheme( [ customized ] );

			expect( notices.createErrorNotice ).toHaveBeenCalledWith(
				'Nothing was saved, because of “Tom & Jerry <b>”.',
				{
					type: 'snackbar',
					id: 'pattern-builder/save-to-theme-failed',
				}
			);
			expect( ended ).toHaveBeenCalledWith( {
				records: [ { name: 'wp_template', key: 'acme//page' } ],
				paths: [],
			} );
		} );

		it( 'stops at a refusal, and says it is done with the rows it sent and no other', async () => {
			const part = {
				...customized,
				id: 'acme//footer',
				type: 'wp_template_part',
			};
			const header = { ...part, id: 'acme//header' };
			saveEntityRecord
				.mockResolvedValueOnce( {
					pattern_builder_theme_save: { path: 'templates/page.html' },
				} )
				.mockRejectedValueOnce( {
					code: 'pattern_builder_site_data',
					message: 'Nothing was saved, because of the footer.',
					data: { status: 409 },
				} );

			await saveToTheme( [ customized, part, header ] );

			expect( saveEntityRecord ).toHaveBeenCalledTimes( 2 );
			expect( ended ).toHaveBeenCalledTimes( 1 );
			expect( ended ).toHaveBeenCalledWith( {
				records: [
					{ name: 'wp_template', key: 'acme//page' },
					{ name: 'wp_template_part', key: 'acme//footer' },
				],
				paths: [ 'templates/page.html' ],
			} );
			expect( notices.createErrorNotice ).toHaveBeenCalledWith(
				'Nothing was saved, because of the footer.',
				expect.objectContaining( { type: 'snackbar' } )
			);
			expect( notices.createSuccessNotice ).toHaveBeenCalledWith(
				'Saved to theme · templates/page.html',
				expect.objectContaining( { type: 'snackbar' } )
			);
		} );
	} );
} );

describe( 'stylesOfRequest', () => {
	it( 'names the Global Styles a request saves', () => {
		expect(
			stylesOfRequest( {
				method: 'PUT',
				path: '/wp/v2/global-styles/12?_locale=user',
			} )
		).toBe( '12' );
		expect(
			stylesOfRequest( {
				url: 'https://example.com/wp-json/wp/v2/global-styles/7',
			} )
		).toBe( '7' );
	} );

	it( 'names none for any other request', () => {
		expect(
			stylesOfRequest( { path: '/wp/v2/global-styles/themes/acme' } )
		).toBeNull();
		expect(
			stylesOfRequest( { path: '/wp/v2/global-styles/12/revisions' } )
		).toBeNull();
		expect( stylesOfRequest( undefined ) ).toBeNull();
	} );
} );

describe( 'templateMadeBy', () => {
	it( 'names the template or part a create made, by its answer', () => {
		expect(
			templateMadeBy(
				{ method: 'POST', path: '/wp/v2/templates?_locale=user' },
				{ id: 'simple-theme//single-post' }
			)
		).toEqual( {
			postType: 'wp_template',
			id: 'simple-theme//single-post',
		} );
		expect(
			templateMadeBy(
				{
					method: 'POST',
					url: 'https://example.org/wp/v2/template-parts',
				},
				{ id: 'simple-theme//aside' }
			)
		).toEqual( {
			postType: 'wp_template_part',
			id: 'simple-theme//aside',
		} );
	} );

	it( 'names nothing for a save of one template, or an answer with no id', () => {
		expect(
			templateMadeBy(
				{ method: 'POST', path: '/wp/v2/templates/simple-theme//page' },
				{ id: 'simple-theme//page' }
			)
		).toBeNull();
		expect(
			templateMadeBy( { method: 'POST', path: '/wp/v2/templates' }, {} )
		).toBeNull();
		expect(
			templateMadeBy( { method: 'POST', path: '/wp/v2/templates' } )
		).toBeNull();
	} );
} );

describe( 'templateOfRequest', () => {
	it( 'names the part a save is of', () => {
		expect(
			templateOfRequest( {
				method: 'PUT',
				path: '/wp/v2/template-parts/simple-theme//header?_locale=user',
			} )
		).toEqual( {
			postType: 'wp_template_part',
			id: 'simple-theme//header',
		} );
	} );

	it( 'reads an encoded id, and prefers the one the body carries', () => {
		expect(
			templateOfRequest( {
				method: 'POST',
				path: '/wp/v2/templates/simple-theme%2F%2Fpage',
			} )
		).toEqual( { postType: 'wp_template', id: 'simple-theme//page' } );
		expect(
			templateOfRequest( {
				path: '/wp/v2/templates/x',
				data: { id: 'simple-theme//page' },
			} )
		).toEqual( { postType: 'wp_template', id: 'simple-theme//page' } );
	} );

	it( 'names nothing for a request that creates a template, or is of something else', () => {
		expect(
			templateOfRequest( { method: 'POST', path: '/wp/v2/templates' } )
		).toBeNull();
		expect( templateOfRequest( { path: '/wp/v2/pages/3' } ) ).toBeNull();
		expect( templateOfRequest( undefined ) ).toBeNull();
	} );
} );

describe( 'candidatePatterns', () => {
	it( 'lists what the file references and what the editor marked, each once', () => {
		expect(
			candidatePatterns(
				{ pattern_builder_theme: { references: [ 'a/one', 'a/two' ] } },
				'<!-- wp:group {"metadata":{"patternName":"a/two","name":"Two"}} --><!-- wp:image {"metadata":{"patternName":"a\\/three"}} /-->'
			)
		).toEqual( [ 'a/one', 'a/two', 'a/three' ] );
	} );

	it( 'lists nothing for a template the server said nothing about', () => {
		expect( candidatePatterns( undefined ) ).toEqual( [] );
		expect(
			candidatePatterns( { pattern_builder_theme: null }, '' )
		).toEqual( [] );
	} );
} );

describe( 'witnessesOf', () => {
	const parse = ( content ) => [ content ];
	const serialize = ( blocks ) => `editor(${ blocks[ 0 ] })`;
	const patterns = [
		{ name: 'a/one', content: 'ONE' },
		{ name: 'a/two', content: 'TWO' },
		{ name: 'a/none' },
	];

	it( 'is the editor’s own writing of each pattern asked for', () => {
		expect(
			witnessesOf( [ 'a/one', 'a/two' ], patterns, parse, serialize )
		).toEqual( { 'a/one': 'editor(ONE)', 'a/two': 'editor(TWO)' } );
	} );

	it( 'leaves out a pattern the editor does not have, or cannot write', () => {
		expect(
			witnessesOf( [ 'a/gone', 'a/none' ], patterns, parse, serialize )
		).toEqual( {} );
		expect(
			witnessesOf(
				[ 'a/one' ],
				patterns,
				() => {
					throw new Error( 'cannot parse' );
				},
				serialize
			)
		).toEqual( {} );
		expect(
			witnessesOf( [ 'a/one' ], undefined, parse, serialize )
		).toEqual( {} );
	} );

	it( 'leaves out a pattern a save wrote since the editor was given it', () => {
		expect(
			witnessesOf(
				[ 'a/one', 'a/two' ],
				patterns,
				parse,
				serialize,
				new Set( [ 'a/one' ] )
			)
		).toEqual( { 'a/two': 'editor(TWO)' } );
	} );
} );

describe( 'isMenuSaveRequest', () => {
	it( 'is a save of a menu, new or not', () => {
		expect(
			isMenuSaveRequest( { method: 'POST', path: '/wp/v2/navigation' } )
		).toBe( true );
		expect(
			isMenuSaveRequest( {
				method: 'put',
				path: '/wp/v2/navigation/9?_locale=user',
			} )
		).toBe( true );
	} );

	it( 'is not a read of one, or a save of anything else', () => {
		expect( isMenuSaveRequest( { path: '/wp/v2/navigation/9' } ) ).toBe(
			false
		);
		expect(
			isMenuSaveRequest( {
				method: 'POST',
				path: '/wp/v2/navigation-fallback',
			} )
		).toBe( false );
		expect(
			isMenuSaveRequest( {
				method: 'PUT',
				path: '/wp/v2/templates/a//b',
			} )
		).toBe( false );
	} );
} );

describe( 'menuOfRequest', () => {
	it( 'is the menu a save updates', () => {
		expect(
			menuOfRequest( {
				method: 'POST',
				path: '/wp/v2/navigation/9?_locale=user',
			} )
		).toBe( 9 );
		expect(
			menuOfRequest( {
				method: 'POST',
				path: '/wp/v2/navigation',
				data: { id: 12 },
			} )
		).toBe( 12 );
	} );

	it( 'is none for a save that makes a new menu', () => {
		expect(
			menuOfRequest( {
				method: 'POST',
				path: '/wp/v2/navigation?_locale=user',
				data: { title: 'Classic', content: '' },
			} )
		).toBe( 0 );
		expect( menuOfRequest( undefined ) ).toBe( 0 );
	} );
} );

describe( 'templatesShowingMenu', () => {
	const nav = ( ref ) => ( {
		name: 'core/navigation',
		attributes: { ref },
		innerBlocks: [],
	} );
	const group = ( ...innerBlocks ) => ( {
		name: 'core/group',
		attributes: {},
		innerBlocks,
	} );
	const part = ( slug, innerBlocks, theme ) => ( {
		name: 'core/template-part',
		attributes: { slug, theme },
		innerBlocks,
	} );

	it( 'is the part a Navigation block is inside', () => {
		const header = [ group( nav( 9 ) ) ];
		const blocks = [ part( 'header', header ), nav( 4 ) ];

		expect(
			templatesShowingMenu(
				blocks,
				9,
				{ postType: 'wp_template', id: 'simple-theme//page' },
				'simple-theme'
			)
		).toEqual( [
			{
				postType: 'wp_template_part',
				id: 'simple-theme//header',
				blocks: header,
			},
		] );
	} );

	it( 'is the template on screen for a block inside no part', () => {
		const blocks = [ group( nav( 9 ) ), nav( 9 ) ];

		expect(
			templatesShowingMenu(
				blocks,
				'9',
				{ postType: 'wp_template_part', id: 'simple-theme//header' },
				'simple-theme'
			)
		).toEqual( [
			{
				postType: 'wp_template_part',
				id: 'simple-theme//header',
				blocks,
			},
		] );
	} );

	it( 'is nothing for a page’s own blocks, whichever template shows the page', () => {
		const page = [ group( nav( 9 ) ), nav( 9 ) ];

		for ( const root of [
			{ postType: 'page', id: 3 },
			{ postType: 'post', id: 4 },
			{ postType: 'wp_navigation', id: 9 },
			{ postType: undefined, id: undefined },
			null,
		] ) {
			expect(
				templatesShowingMenu( page, 9, root, 'simple-theme' )
			).toEqual( [] );
		}
	} );

	it( 'is the part a page places, and never what is inside another document', () => {
		const header = [ nav( 9 ) ];
		const blocks = [
			part( 'header', header ),
			{
				name: 'core/post-content',
				attributes: {},
				innerBlocks: [ nav( 9 ) ],
			},
			part( 'footer', [
				{
					name: 'core/block',
					attributes: { ref: 5 },
					innerBlocks: [ nav( 9 ) ],
				},
			] ),
		];

		expect(
			templatesShowingMenu(
				blocks,
				9,
				{ postType: 'page', id: 3 },
				'simple-theme'
			)
		).toEqual( [
			{
				postType: 'wp_template_part',
				id: 'simple-theme//header',
				blocks: header,
			},
		] );
	} );

	it( 'is nothing for another theme’s part, another menu, or blocks that are no template’s', () => {
		expect(
			templatesShowingMenu(
				[ part( 'header', [ nav( 9 ) ], 'other-theme' ) ],
				9,
				null,
				'simple-theme'
			)
		).toEqual( [] );
		expect(
			templatesShowingMenu(
				[ nav( 4 ) ],
				9,
				{ postType: 'wp_template', id: 'simple-theme//page' },
				'simple-theme'
			)
		).toEqual( [] );
		expect(
			templatesShowingMenu(
				[ nav( 9 ) ],
				9,
				{ postType: 'page', id: 3 },
				'simple-theme'
			)
		).toEqual( [] );
	} );
} );
