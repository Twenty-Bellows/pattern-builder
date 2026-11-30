/**
 * Save goes to the theme: what the editor needs to know to say so.
 *
 * Nothing here reads the page. A classic bundle passes `window.patternBuilderSettings`
 * and a script module passes what it was printed, and both get the same answers.
 */

import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * The post types whose Save can go to the theme.
 */
export const TEMPLATE_POST_TYPES = [ 'wp_template', 'wp_template_part' ];

/**
 * The entity the Site Editor saves styles as.
 */
export const STYLES_ENTITY = 'globalStyles';

/**
 * The field of a REST response that says its save went to the theme.
 */
export const THEME_SAVE_FIELD = 'pattern_builder_theme_save';

/**
 * How many files a notice names before it counts them instead.
 */
const NAMED_FILES = 3;

/**
 * Whether saving a template writes the theme's file on this site, and can.
 *
 * @param {Object|undefined} settings What the server printed for the editor.
 * @return {boolean} Whether the switch is on and the theme can be written.
 */
export function canSaveToTheme( settings ) {
	return (
		settings?.saveToTheme?.enabled === true &&
		settings?.themeWrite?.allowed !== false
	);
}

/**
 * Whether a record is a template or a template part with something saved on the site: a
 * customization over a theme file, or one made in the Site Editor that has no file.
 *
 * @param {Object|undefined} record A template or template part, as REST returns it.
 * @return {boolean} Whether a row in the database stands in for, or instead of, a file.
 */
export function isCustomizedTemplate( record ) {
	return (
		TEMPLATE_POST_TYPES.includes( record?.type ) &&
		record.source === 'custom'
	);
}

/**
 * Whether WordPress's own Reset applies to a record, by WordPress's own rule: there has to
 * be something of the theme's, or of a plugin's, to go back to.
 *
 * @param {Object|undefined} record A template or template part.
 * @return {boolean} Whether it can be reset.
 */
export function canResetTemplate( record ) {
	return (
		isCustomizedTemplate( record ) &&
		( Boolean( record.has_theme_file ) ||
			( record.type === 'wp_template' && Boolean( record.plugin ) ) )
	);
}

/**
 * What the notice on a customized template or part says.
 *
 * @param {string} postType `wp_template` or `wp_template_part`.
 * @return {string} The sentence.
 */
export function customizedMessage( postType ) {
	return postType === 'wp_template_part'
		? __(
				'This template part has customizations that aren’t in the theme.',
				'pattern-builder'
		  )
		: __(
				'This template has customizations that aren’t in the theme.',
				'pattern-builder'
		  );
}

/**
 * What a response says about where its save went.
 *
 * @param {*} response The parsed body of a REST response.
 * @return {?{path: string, notes: string[], patterns: string[], files: string[]}} The file
 *     written, what a person should know about it, the patterns written with it and the
 *     files brought into the theme beside it, or null for any other response.
 */
export function themeSaveOf( response ) {
	const save = response?.[ THEME_SAVE_FIELD ];

	if ( ! save || typeof save.path !== 'string' || save.path === '' ) {
		return null;
	}

	return {
		path: save.path,
		notes: Array.isArray( save.notes ) ? save.notes : [],
		patterns: Array.isArray( save.patterns ) ? save.patterns : [],
		files: Array.isArray( save.files )
			? save.files.filter( ( file ) => typeof file === 'string' )
			: [],
	};
}

/**
 * Every theme file some saves wrote: each save's own, then the files it brought in.
 *
 * @param {{path: string, files?: string[]}[]} saves What `themeSaveOf()` made of each.
 * @return {string[]} Paths inside the theme, in the order a notice names them.
 */
export function pathsOf( saves ) {
	return saves.flatMap( ( save ) => [ save.path, ...( save.files ?? [] ) ] );
}

/**
 * Whether a request is one that saves a template or a template part.
 *
 * @param {Object} options The options `apiFetch` was called with.
 * @return {boolean} Whether its response can carry a save to the theme.
 */
export function isTemplateSaveRequest( options ) {
	const method = String( options?.method ?? 'GET' ).toUpperCase();
	const target = String( options?.path ?? options?.url ?? '' );

	return (
		[ 'POST', 'PUT' ].includes( method ) &&
		/\/wp\/v2\/(templates|template-parts)(\/|\?|$)/.test( target )
	);
}

/**
 * The site's Global Styles a request saves.
 *
 * @param {Object} options The options `apiFetch` was called with.
 * @return {string|null} Its id, or null for a request that names none.
 */
export function stylesOfRequest( options ) {
	const match = /\/wp\/v2\/global-styles\/(\d+)(\?|$)/.exec(
		String( options?.path ?? options?.url ?? '' )
	);

	return match ? match[ 1 ] : null;
}

/**
 * Whether a request is one that saves the site's styles.
 *
 * @param {Object} options The options `apiFetch` was called with.
 * @return {boolean} Whether its response can carry a save to the theme.
 */
export function isStylesSaveRequest( options ) {
	const method = String( options?.method ?? 'GET' ).toUpperCase();

	return (
		[ 'POST', 'PUT' ].includes( method ) &&
		stylesOfRequest( options ) !== null
	);
}

/**
 * Whether the Font Library is open. It saves the site's styles itself as a font is
 * installed, activated or removed, and WordPress raises no notice for that save.
 *
 * @param {Document|undefined} doc The editor's document.
 * @return {boolean} Whether a styles save answering now is the Font Library's.
 */
export function isFontLibraryOpen( doc ) {
	return Boolean( doc?.querySelector?.( '.font-library-modal' ) );
}

/**
 * The request header that names the style variation a save of styles is of: what
 * `nextStyleClaim()` last returned.
 */
export const VARIATION_HEADER = 'X-Pattern-Builder-Style-Variation';

/**
 * The header that says what the theme's styles were read from: the server gives it with
 * the theme's styles, and a save of styles sends it back.
 */
export const BASE_HEADER = 'X-Pattern-Builder-Styles-Base';

/**
 * The request header that says a save of styles is the person's word to write all the
 * site's styles into the theme, and not that save's changes alone.
 */
export const EVERYTHING_HEADER = 'X-Pattern-Builder-Save-To-Theme';

/**
 * The event that says something in the page wrote the files the theme's styles are read
 * from: its colors or sizes into theme.json, a file into `styles/`.
 */
export const THEME_STYLES_CHANGED = 'pattern-builder-theme-styles-changed';

/**
 * Says the files the theme's styles are read from were written by something in this page,
 * so the editor reads them again and its next save of styles is made over them. Without
 * it that save is refused, as one made over files someone else changed would be.
 */
export function announceThemeStylesChanged() {
	window.dispatchEvent( new window.CustomEvent( THEME_STYLES_CHANGED ) );
}

/**
 * The event that says a save of templates to the theme made outside the Save panel is
 * over, and has said what came of it in words of its own.
 */
export const OWN_SAVE_ENDED = 'pattern-builder-own-save-ended';

/**
 * Says a save of templates to the theme made outside the Save panel is over, so nothing
 * of it is said again: neither the files those templates wrote nor why one was refused.
 * The files it hands over are named where every own save's are, when the editor's
 * monitor is there to name them.
 *
 * @param {{name: string, key: string}[]} records The templates it sent whose answer it
 *                                                said, by post type and id.
 * @param {string[]}                      paths   The files they wrote.
 * @return {boolean} Whether the files were named.
 */
export function announceOwnSaveEnded( records, paths ) {
	return ! window.dispatchEvent(
		new window.CustomEvent( OWN_SAVE_ENDED, {
			detail: { records, paths },
			cancelable: true,
		} )
	);
}

/**
 * The field of a Global Styles response that says what Save to theme would write of the
 * site's styles as they are stored.
 */
export const STYLES_FIELD = 'pattern_builder_styles';

/**
 * What Save to theme would write of the site's styles, as the server last said: with the
 * styles themselves once they are read, and with the page until then.
 *
 * @param {Object|undefined} record   The site's styles as saved.
 * @param {Object|undefined} settings `window.patternBuilderSettings`.
 * @return {?{path: string, buildsOn: string}} The file it would write and the style
 *                                             variation the styles build on, or null when
 *                                             it would change no file.
 */
export function stylesToSave( record, settings ) {
	const said =
		record && STYLES_FIELD in record
			? record[ STYLES_FIELD ]?.unsaved
			: settings?.saveToTheme?.stylesToSave;

	return said?.path
		? { path: String( said.path ), buildsOn: String( said.buildsOn ?? '' ) }
		: null;
}

/**
 * What the notice on styles that hold something Save to theme would write says: the file
 * it writes, and, of styles that build on a style variation, the other way to save them.
 *
 * @param {{path: string, buildsOn: string}} unsaved What `stylesToSave()` returned.
 * @return {string} The sentences.
 */
export function customizedStylesMessage( unsaved ) {
	if ( unsaved?.buildsOn ) {
		return sprintf(
			/* translators: 1: a style variation's title, 2: a file in the theme, e.g. theme.json. */
			__(
				'These styles build on “%1$s”. Save them as the theme’s default styles (%2$s), or choose “%1$s” again to save changes to that variation.',
				'pattern-builder'
			),
			unsaved.buildsOn,
			unsaved.path
		);
	}

	return sprintf(
		/* translators: %s: a file in the theme, e.g. theme.json. */
		__(
			'These styles have customizations that aren’t in the theme. Save to theme writes them to %s.',
			'pattern-builder'
		),
		unsaved?.path ?? 'theme.json'
	);
}

/**
 * Everything a response says of a save of styles that a person should read.
 *
 * @param {*} response The parsed body of a REST response.
 * @return {string[]} The notes, whether or not a file was written.
 */
export function styleSaveNotesOf( response ) {
	const notes = response?.[ THEME_SAVE_FIELD ]?.notes;

	return Array.isArray( notes ) ? notes : [];
}

/**
 * What a response says of a save of styles that wrote no file of the theme's.
 *
 * @param {*} response The parsed body of a REST response.
 * @return {string[]} What a person should know: why the styles stayed on the site.
 */
export function siteSaveNotesOf( response ) {
	const save = response?.[ THEME_SAVE_FIELD ];

	return save && ! save.path && Array.isArray( save.notes ) ? save.notes : [];
}

/**
 * Whether two values of a set of styles are the same, as the editor's own test of the
 * chosen variation has it, but for CSS: the editor joins a variation's CSS to the site's
 * when the variation is chosen, so the two never match there.
 *
 * @param {*} a A value.
 * @param {*} b A value.
 * @return {boolean} Whether they hold the same.
 */
function sameStyles( a, b ) {
	const isEmpty = ( value ) =>
		value === undefined ||
		value === null ||
		( typeof value === 'object' &&
			Object.keys( value ).every(
				( key ) => key === 'css' || isEmpty( value[ key ] )
			) );

	if ( isEmpty( a ) || isEmpty( b ) ) {
		return isEmpty( a ) && isEmpty( b );
	}
	if ( typeof a !== 'object' || typeof b !== 'object' ) {
		return a === b;
	}
	if ( Array.isArray( a ) !== Array.isArray( b ) ) {
		return false;
	}

	return [ ...new Set( [ ...Object.keys( a ), ...Object.keys( b ) ] ) ]
		.filter( ( key ) => key !== 'css' )
		.every( ( key ) => sameStyles( a[ key ], b[ key ] ) );
}

/**
 * A tree with only the values kept under some keys, wherever they are.
 *
 * @param {Object}   tree       A tree.
 * @param {string[]} properties The keys to keep.
 * @return {Object} What is left.
 */
function onlyProperties( tree, properties ) {
	const kept = {};

	for ( const [ key, value ] of Object.entries( tree ?? {} ) ) {
		if ( properties.includes( key ) ) {
			kept[ key ] = value;
		} else if ( value && typeof value === 'object' ) {
			const inner = onlyProperties( value, properties );
			if ( Object.keys( inner ).length ) {
				kept[ key ] = inner;
			}
		}
	}

	return kept;
}

/**
 * Whether a style variation is one of colors alone, or of typography alone, by the editor's
 * own rule. Such a variation is added to a set of styles; it is never the set.
 *
 * @param {Object} variation A style variation of the theme's.
 * @return {boolean} Whether it is.
 */
export function isPartialVariation( variation ) {
	const whole = {
		settings: variation?.settings,
		styles: variation?.styles,
	};

	return [ [ 'color' ], [ 'typography', 'spacing' ] ].some( ( properties ) =>
		sameStyles( onlyProperties( whole, properties ), whole )
	);
}

/**
 * What the styles being edited say was chosen: a style variation of the theme's when they
 * are that variation exactly, and the theme's own styles when they hold nothing.
 *
 * @param {Object|undefined} user       The site's styles as they are being edited.
 * @param {Object[]}         variations The theme's style variations.
 * @return {string|undefined} The variation's title, '' for the theme's own styles, and
 *                            undefined when the styles are neither, which says nothing new.
 */
export function chosenStyleVariation( user, variations ) {
	const styles = { settings: user?.settings, styles: user?.styles };

	if ( sameStyles( styles, {} ) ) {
		return '';
	}

	const chosen = ( variations ?? [] ).find(
		( variation ) =>
			! isPartialVariation( variation ) &&
			sameStyles( styles, {
				settings: variation.settings,
				styles: variation.styles,
			} )
	);

	return chosen ? String( chosen.title ?? '' ) : undefined;
}

/**
 * The style variation a save of styles is said to be of: the one the styles equalled after
 * the last save or pick in this page.
 *
 * A pick makes the styles a variation exactly, or empties them for the theme's own; an
 * edit after it leaves them equal to nothing, and the pick stands. A save leaves the site's
 * styles equal to the variation it wrote, or empty, and where it left something beside
 * them, what that save was said to be of stands. Before any save or edit in the page
 * nothing is said, and the server goes by what the site's styles hold.
 *
 * @param {Object}           state
 * @param {boolean}          state.hasEdits   Whether the styles have unsaved edits.
 * @param {boolean}          state.saved      Whether styles were saved in this page.
 * @param {string|undefined} state.atSave     What the last save in this page was said to be of.
 * @param {string|undefined} state.current    What was said until now.
 * @param {Object|undefined} state.styles     The styles as they are being edited.
 * @param {Object[]}         state.variations The theme's style variations.
 * @return {string|undefined} A variation's title, '' for the theme's own styles, undefined
 *                            for nothing to say.
 */
export function nextStyleClaim( {
	hasEdits,
	saved,
	atSave,
	current,
	styles,
	variations,
} ) {
	const equalled = chosenStyleVariation( styles, variations );

	if ( hasEdits ) {
		return equalled !== undefined ? equalled : current;
	}
	if ( ! saved ) {
		return undefined;
	}

	return equalled !== undefined ? equalled : atSave;
}

/**
 * Whether everything a Save held went to the theme: templates and template parts do, and
 * styles do when their save said so.
 *
 * @param {{name: string}[]} entities      The entities of the Save.
 * @param {boolean}          stylesToTheme Whether a styles save in it wrote a theme file.
 * @return {boolean} Whether WordPress's own notice has nothing left to say.
 */
export function wentToThemeOnly( entities, stylesToTheme ) {
	return entities.every(
		( { name } ) =>
			TEMPLATE_POST_TYPES.includes( name ) ||
			( name === STYLES_ENTITY && stylesToTheme )
	);
}

/**
 * Whether a request is one that creates a template or a template part.
 *
 * @param {Object} options The options `apiFetch` was called with.
 * @return {boolean} Whether it is a POST to the collection rather than to one of its items.
 */
export function isTemplateCreateRequest( options ) {
	return (
		isTemplateSaveRequest( options ) &&
		String( options.method ).toUpperCase() === 'POST' &&
		/\/wp\/v2\/(templates|template-parts)\/?(\?|$)/.test(
			String( options.path ?? options.url ?? '' )
		)
	);
}

/**
 * The template a request that makes one made, as its answer names it.
 *
 * @param {Object} options  The options `apiFetch` was called with.
 * @param {*}      response The parsed body of its response.
 * @return {?{postType: string, id: string}} The template, or null for any other request
 *                                           or an answer that names none.
 */
export function templateMadeBy( options, response ) {
	if (
		! isTemplateCreateRequest( options ) ||
		typeof response?.id !== 'string'
	) {
		return null;
	}

	return {
		postType: /\/wp\/v2\/templates\/?(\?|$)/.test(
			String( options.path ?? options.url ?? '' )
		)
			? 'wp_template'
			: 'wp_template_part',
		id: response.id,
	};
}

/**
 * The snackbar for one save, or several at once.
 *
 * @param {string[]} paths       The theme files written, as paths inside the theme.
 * @param {string}   coreMessage WordPress's own notice, when the save also held things
 *                               that did not go to the theme; empty otherwise.
 * @return {string} The message; empty when nothing went to the theme.
 */
export function savedToThemeMessage( paths, coreMessage = '' ) {
	const files = [ ...new Set( paths ) ];

	if ( files.length === 0 ) {
		return '';
	}

	const saved =
		files.length > NAMED_FILES
			? sprintf(
					/* translators: %d: how many theme files were written. */
					_n(
						'Saved to theme · %d file',
						'Saved to theme · %d files',
						files.length,
						'pattern-builder'
					),
					files.length
			  )
			: sprintf(
					/* translators: %s: the theme files written, comma separated. */
					__( 'Saved to theme · %s', 'pattern-builder' ),
					files.join( ', ' )
			  );

	return coreMessage ? `${ coreMessage } ${ saved }` : saved;
}

/**
 * What to say when a save to the theme was refused, in place of the editor's own notice,
 * which says only that saving failed.
 *
 * A refusal of the request comes in plain words written to be read: this plugin's own, or
 * another 4xx. A server that failed, an answer that was not JSON and a lost connection
 * are left to the editor.
 *
 * @param {Object|undefined} error The error a save of a template ended with.
 * @return {string} The reason to show; empty to leave the editor's notice alone.
 */
export function refusalMessage( error ) {
	if ( ! error?.message ) {
		return '';
	}

	const code = String( error.code ?? '' );
	const status = Number( error.data?.status ?? 0 );
	const isOurs = /^(pattern_builder_|pb_)/.test( code );
	const isPlainRefusal =
		status >= 400 &&
		status < 500 &&
		code !== 'invalid_json' &&
		code !== 'unknown_error' &&
		! /<\/?[^>]*>/.test( error.message );

	return isOurs || isPlainRefusal ? error.message : '';
}

/**
 * The id WordPress gives the Site Editor's Save panel's notice, of a Save that went
 * through or of one that failed.
 */
export const SAVE_PANEL_NOTICE = 'site-editor-save-success';

/**
 * Whether a notice is WordPress's own word that a save failed, when the refusals shown
 * for the same Save already say why.
 *
 * The editor's notice of its own entity says that entity failed, so it goes when that
 * entity was refused. The Save panel's stands for the whole Save, whatever words it
 * carries, so it goes only when the Save had a refusal and every failure of it still
 * standing is a refusal shown: a refusal since forgotten, because its entity went
 * through on a second save, leaves nothing for it to say.
 *
 * @param {Object}                         notice                   A notice in the store.
 * @param {Object}                         save                     The Save.
 * @param {Map<string, {message: string}>} save.refusals            The refusals shown, by the `name/key` of what was refused.
 * @param {Set<string>}                    save.refusedWords        The words of every refusal said in the Save, forgotten ones included.
 * @param {string}                         save.currentPost         The editor's own entity, as `name/key`.
 * @param {string}                         save.savingFailed        WordPress's "Saving failed.", in its own text domain.
 * @param {boolean}                        save.everyFailureRefused Whether every entity of it that failed was refused.
 * @param {Function}                       [save.decode]            Decodes HTML entities, which WordPress does to the words it says.
 * @return {boolean} Whether the notice says no more than the refusals do.
 */
export function isRefusedFailure(
	notice,
	{
		refusals,
		refusedWords,
		currentPost,
		savingFailed,
		everyFailureRefused,
		decode = String,
	}
) {
	if (
		notice?.status !== 'error' ||
		String( notice.id ).startsWith( 'pattern-builder/' )
	) {
		return false;
	}

	if ( notice.id === 'editor-save' ) {
		return refusals.has( currentPost );
	}

	return (
		refusedWords.size > 0 &&
		everyFailureRefused &&
		( notice.id === SAVE_PANEL_NOTICE ||
			decode( String( notice.content ?? '' ) ) ===
				decode( savingFailed ) ||
			saysAny( notice, refusedWords, decode ) )
	);
}

/**
 * The words the Save panel's notice of a failed Save is to carry instead of its own,
 * when it stays beside the refusals. On 7.2 it carries the first failure's words, which
 * are often a refusal's already said, and leave unnamed what else failed.
 *
 * @param {Object}      notice            A notice in the store.
 * @param {Object}      save              The Save.
 * @param {Set<string>} save.refusedWords The words of every refusal said in the Save.
 * @param {string}      save.otherWords   The words of its first failure that was not a refusal, if any had words.
 * @param {string}      save.savingFailed WordPress's "Saving failed.", in its own text domain.
 * @param {Function}    [save.decode]     Decodes HTML entities, which WordPress does to the words it says.
 * @return {string} The words to say instead, decoded; empty to leave the notice as it is.
 */
export function panelWordsInstead(
	notice,
	{ refusedWords, otherWords, savingFailed, decode = String }
) {
	if (
		notice?.id !== SAVE_PANEL_NOTICE ||
		notice.status !== 'error' ||
		! saysAny( notice, refusedWords, decode )
	) {
		return '';
	}

	const words = decode( otherWords || savingFailed );

	return words === decode( String( notice.content ?? '' ) ) ? '' : words;
}

/**
 * Whether a notice carries any of some words, each side with its entities decoded.
 *
 * @param {Object}      notice A notice in the store.
 * @param {Set<string>} words  The words.
 * @param {Function}    decode Decodes HTML entities.
 * @return {boolean} Whether its content holds one of them.
 */
function saysAny( notice, words, decode ) {
	const content = decode( String( notice?.content ?? '' ) );

	return [ ...words ].some(
		( message ) => message !== '' && content.includes( decode( message ) )
	);
}

/**
 * The request parameters the server reads beside a template: the editor's witnesses, and
 * when the editor read the template.
 */
export const WITNESSES_PARAM = 'pattern_builder_witnesses';
export const READ_PARAM = 'pattern_builder_read';

/**
 * The request parameter that lists the menus saved in the editor since the page loaded.
 */
export const MENUS_PARAM = 'pattern_builder_menus';

/**
 * The request parameters that say which file the editor read, as the server marked it in
 * `EDITOR_FIELD`, and which files that changed since the person chose to save over: the
 * mark of each, by its path, as the refusal named them.
 */
export const FILE_PARAM = 'pattern_builder_file';
export const OVERWRITE_PARAM = 'pattern_builder_overwrite';

/**
 * The request parameter that says, by name, which file of each of the template's media
 * patterns the editor read, as the server marked them in `EDITOR_FIELD`.
 */
export const PATTERNS_PARAM = 'pattern_builder_patterns';

/**
 * The request parameter on a save nobody pressed Save for: the one sent after a menu.
 */
export const FOLLOWS_MENU_PARAM = 'pattern_builder_follows_menu';

/**
 * The request parameter that carries, with a save sent after a menu, the editor's own
 * writing of the template as it read it.
 */
export const DOCUMENT_PARAM = 'pattern_builder_document';

/**
 * The request parameter that names the menu WordPress gave the editor for Navigation
 * blocks that name none.
 */
export const FALLBACK_PARAM = 'pattern_builder_fallback';

/**
 * The code of the server's refusal to save over a file that changed under the editor.
 */
export const FILE_CHANGED = 'pattern_builder_theme_file_changed';

/**
 * Blocks whose inner blocks are another document's: a synced pattern's, or the page's
 * inside its template.
 */
const OTHER_DOCUMENTS = [ 'core/block', 'core/post-content' ];

/**
 * The field of a template's REST response that says which patterns its file references,
 * when it was read, and the marks of its file and of its media patterns.
 */
export const EDITOR_FIELD = 'pattern_builder_theme';

/**
 * Which template a save request is of.
 *
 * @param {Object} options The options `apiFetch` was called with.
 * @return {?{postType: string, id: string}} The entity, or null for a request that
 *                                           creates one or names none.
 */
export function templateOfRequest( options ) {
	const target = String( options?.path ?? options?.url ?? '' );
	const match = /\/wp\/v2\/(templates|template-parts)\/([^?]+)/.exec(
		target
	);

	if ( ! match ) {
		return null;
	}

	let id = match[ 2 ];
	try {
		id = decodeURIComponent( id );
	} catch {}

	return {
		postType:
			match[ 1 ] === 'templates' ? 'wp_template' : 'wp_template_part',
		id: typeof options?.data?.id === 'string' ? options.data.id : id,
	};
}

/**
 * The patterns a template being saved may hold a copy of: the ones its file references,
 * as the server listed them, and the ones the editor marked a block with.
 *
 * @param {Object|undefined} record  The template, as REST returned it.
 * @param {string}           content The markup about to be saved, when there is any.
 * @return {string[]} Pattern slugs, each once.
 */
export function candidatePatterns( record, content = '' ) {
	const listed = record?.[ EDITOR_FIELD ]?.references;
	const slugs = new Set( Array.isArray( listed ) ? listed : [] );

	for ( const match of String( content ).matchAll(
		/"patternName":"((?:[^"\\]|\\.)*)"/g
	) ) {
		try {
			slugs.add( JSON.parse( `"${ match[ 1 ] }"` ) );
		} catch {}
	}

	return [ ...slugs ];
}

/**
 * Each pattern as the editor itself writes it when nobody has touched it.
 *
 * The editor does not keep a pattern as its file has it: parsing applies every block's
 * migrations, and writing it back spells attributes and HTML the editor's way. Only the
 * editor can say what that comes to, so it says, and the server compares the saved blocks
 * with this instead of guessing at what the editor did.
 *
 * @param {string[]}    slugs     The patterns to bear witness to.
 * @param {Object[]}    patterns  The patterns the editor was given, each with a `name` and
 *                                its `content`.
 * @param {Function}    parse     The editor's parser.
 * @param {Function}    serialize The editor's serializer.
 * @param {Set<string>} written   The patterns a save wrote since the editor was given
 *                                them, which it no longer has as they are.
 * @return {Object<string, string>} Markup by pattern slug, for the patterns that were found.
 */
export function witnessesOf(
	slugs,
	patterns,
	parse,
	serialize,
	written = new Set()
) {
	const witnesses = {};

	for ( const slug of slugs ) {
		if ( written.has( slug ) ) {
			continue;
		}

		const pattern = ( patterns ?? [] ).find(
			( candidate ) => candidate?.name === slug
		);

		if ( typeof pattern?.content !== 'string' ) {
			continue;
		}

		try {
			witnesses[ slug ] = serialize( parse( pattern.content ) );
		} catch {}
	}

	return witnesses;
}

/**
 * Whether a request is one that saves a menu.
 *
 * @param {Object} options The options `apiFetch` was called with.
 * @return {boolean} Whether it creates or updates a `wp_navigation` post.
 */
export function isMenuSaveRequest( options ) {
	const method = String( options?.method ?? 'GET' ).toUpperCase();
	const target = String( options?.path ?? options?.url ?? '' );

	return (
		[ 'POST', 'PUT' ].includes( method ) &&
		/\/wp\/v2\/navigation(\/|\?|$)/.test( target )
	);
}

/**
 * Which menu a save request is of.
 *
 * @param {Object} options The options `apiFetch` was called with.
 * @return {number} The menu's ID; 0 for a request that makes a new one, or is of
 *                  something else.
 */
export function menuOfRequest( options ) {
	const match = /\/wp\/v2\/navigation\/(\d+)/.exec(
		String( options?.path ?? options?.url ?? '' )
	);

	return match ? Number( match[ 1 ] ) : Number( options?.data?.id ) || 0;
}

/**
 * The templates and template parts on screen whose blocks show a menu by its ID.
 *
 * A Navigation block belongs to the template part it is inside, and to the document on
 * screen when it is inside none and that document is a template or a part. A page's own
 * blocks are no template's, whichever template shows the page, and neither are the blocks
 * inside a synced pattern or inside the page's content. Only the active theme's are
 * answered: another theme's part is not this theme's to write.
 *
 * @param {Object[]} blocks The editor's blocks.
 * @param {number}   menuId A `wp_navigation` post's ID.
 * @param {?Object}  root   The document the blocks are of: `postType` and `id`. Anything
 *                          but a template or a part is the owner of nothing.
 * @param {string}   theme  The active theme's stylesheet.
 * @return {{postType: string, id: string, blocks: Object[]}[]} Each with its own blocks.
 */
export function templatesShowingMenu( blocks, menuId, root, theme ) {
	const found = new Map();
	const walk = ( list, owner ) => {
		for ( const block of list ?? [] ) {
			let inside = owner;

			if (
				block?.name === 'core/template-part' &&
				block.attributes?.slug
			) {
				inside = {
					postType: 'wp_template_part',
					id: `${ block.attributes.theme || theme }//${
						block.attributes.slug
					}`,
					blocks: block.innerBlocks ?? [],
				};
			} else if (
				block?.name === 'core/navigation' &&
				owner &&
				Number( block.attributes?.ref ) === Number( menuId )
			) {
				found.set( `${ owner.postType }/${ owner.id }`, owner );
			}

			if ( ! OTHER_DOCUMENTS.includes( block?.name ) ) {
				walk( block?.innerBlocks, inside );
			}
		}
	};

	walk(
		blocks,
		TEMPLATE_POST_TYPES.includes( root?.postType ) && root.id
			? { postType: root.postType, id: root.id, blocks: blocks ?? [] }
			: null
	);

	return [ ...found.values() ].filter( ( { id } ) =>
		String( id ).startsWith( `${ theme }//` )
	);
}
