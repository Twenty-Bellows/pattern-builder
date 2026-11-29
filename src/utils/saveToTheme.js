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
 * @return {?{path: string, notes: string[], files: string[]}} The file written, what a
 *                                                             person should know about it
 *                                                             and the files brought into
 *                                                             the theme beside it, or null
 *                                                             for any other response.
 */
export function themeSaveOf( response ) {
	const save = response?.[ THEME_SAVE_FIELD ];

	if ( ! save || typeof save.path !== 'string' || save.path === '' ) {
		return null;
	}

	return {
		path: save.path,
		notes: Array.isArray( save.notes ) ? save.notes : [],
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
 * Whether a request is one that saves the site's styles.
 *
 * @param {Object} options The options `apiFetch` was called with.
 * @return {boolean} Whether its response can carry a save to the theme.
 */
export function isStylesSaveRequest( options ) {
	const method = String( options?.method ?? 'GET' ).toUpperCase();
	const target = String( options?.path ?? options?.url ?? '' );

	return (
		[ 'POST', 'PUT' ].includes( method ) &&
		/\/wp\/v2\/global-styles\/\d+(\?|$)/.test( target )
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
 * The request header that names the style variation chosen since styles were last saved.
 */
export const VARIATION_HEADER = 'X-Pattern-Builder-Style-Variation';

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
