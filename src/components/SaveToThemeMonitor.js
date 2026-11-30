/**
 * Says where a save of a template or of styles went, why one was refused, and that a
 * template has something saved on the site that the theme's file doesn't.
 */

import apiFetch from '@wordpress/api-fetch';
import { parse, serialize } from '@wordpress/blocks';
import { store as coreStore } from '@wordpress/core-data';
import {
	dispatch,
	resolveSelect,
	select,
	subscribe,
	useSelect,
} from '@wordpress/data';
import {
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalConfirmDialog as ConfirmDialog,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { __, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import { addQueryArgs } from '@wordpress/url';

import {
	BASE_HEADER,
	DOCUMENT_PARAM,
	EDITOR_FIELD,
	EVERYTHING_HEADER,
	FALLBACK_PARAM,
	FILE_CHANGED,
	FILE_PARAM,
	FOLLOWS_MENU_PARAM,
	MENUS_PARAM,
	OVERWRITE_PARAM,
	OWN_SAVE_ENDED,
	PATTERNS_PARAM,
	READ_PARAM,
	SAVE_PANEL_NOTICE,
	STYLES_ENTITY,
	TEMPLATE_POST_TYPES,
	THEME_SAVE_FIELD,
	THEME_STYLES_CHANGED,
	VARIATION_HEADER,
	WITNESSES_PARAM,
	candidatePatterns,
	canResetTemplate,
	canSaveToTheme,
	customizedMessage,
	customizedStylesMessage,
	isCustomizedTemplate,
	isMenuSaveRequest,
	isStylesSaveRequest,
	isTemplateCreateRequest,
	menuOfRequest,
	isTemplateSaveRequest,
	templateMadeBy,
	isRefusedFailure,
	nextStyleClaim,
	panelWordsInstead,
	refusalMessage,
	savedToThemeMessage,
	isFontLibraryOpen,
	pathsOf,
	styleSaveNotesOf,
	stylesOfRequest,
	stylesToSave,
	templateOfRequest,
	templatesShowingMenu,
	themeSaveOf,
	wentToThemeOnly,
	witnessesOf,
} from '../utils/saveToTheme';

/**
 * The ids core gives the notice of a finished save, whether it went through or failed:
 * the Site Editor's panel, and the editor's own Save.
 */
const CORE_SAVE_NOTICES = [ SAVE_PANEL_NOTICE, 'editor-save' ];

const SAVED_NOTICE = 'pattern-builder/saved-to-theme';
const RESET_NOTICE = 'pattern-builder/template-reset';
const NOTES_NOTICE = 'pattern-builder/saved-to-theme-notes';
const REFUSED_NOTICE = 'pattern-builder/save-to-theme-refused';
const CUSTOMIZED_NOTICE = 'pattern-builder/template-customized';
const NOT_FOLLOWED_NOTICE = 'pattern-builder/menu-not-written';
const STYLES_NOTES = 'pattern-builder/styles-notes';
const STYLES_CUSTOMIZED = 'pattern-builder/styles-customized';
const STYLES_REFUSED = 'pattern-builder/styles-refused';

/**
 * The event that says `window.patternBuilderSettings` changed after the page was printed.
 */
export const SETTINGS_CHANGED = 'pattern-builder-settings-changed';

/**
 * The saves to the theme no notice has named yet. Each holds what `themeSaveOf()` read
 * from its answer, the file written as `path`, the `notes` a person should read, the
 * `patterns` written with it and the `files` brought in beside it, and the `entity` that
 * wrote it, as `name/key`, or null when nothing names it.
 *
 * @type {{path: string, notes: string[], patterns: string[], files: string[], entity: ?string}[]}
 */
let unannounced = [];

/**
 * The entities of each save the plugin makes outside the Save panel that is under way, as
 * `name/key`: what they write is theirs to name, and no notice of a Save beside them names
 * it.
 *
 * @type {Set<string[]>}
 */
const ownSaves = new Set();

/**
 * The entities of the save in progress, or of the last one, as `kind/name/key`. The
 * entities of one Save are not all saving at once, so a save is over when its notice has
 * been seen, and the next thing to start saving begins another.
 *
 * @type {Map<string, {kind: string, name: string, key: string}>}
 */
const saving = new Map();

let wasSaving = false;
let saveEnded = true;

/**
 * How many saves under way go on with the last Save rather than begin another: Save
 * anyway, and the saves that follow a menu. Nobody pressed Save for either.
 */
let continuing = 0;

/**
 * Whether the Save in progress holds a save the person started that is not of menus alone,
 * and has yet to end.
 */
let personSave = false;

/**
 * The menus whose save started in this Save, by ID.
 *
 * @type {Set<number>}
 */
const menusOfSave = new Set();

/**
 * The menus of this Save whose save failed, by ID. Each refuses the saves of the templates
 * that show it for the rest of the Save.
 *
 * @type {Set<number>}
 */
const menusFailed = new Set();

/**
 * The menus this Save waited for, by ID: those its templates waited for, and those a read
 * held back while it was saving. A save of one that starts while nothing else is saving
 * goes on with this Save.
 *
 * @type {Set<number>}
 */
const menusWaitedFor = new Set();

/**
 * The templates refused in this Save for a menu, by `postType/id`, with the words: their
 * saves that follow in the same Save are refused too, the editor's second save of its own
 * entity among them.
 *
 * @type {Map<string, string>}
 */
const refusedForMenu = new Map();

/**
 * Whether a styles save of the save in progress wrote a theme file.
 */
let stylesWentToTheme = false;

/**
 * The style variation the next save of styles is said to be of: its title, '' for the
 * theme's own styles, undefined for nothing to say. `nextStyleClaim()` says how it follows
 * the styles.
 *
 * @type {string|undefined}
 */
let chosenVariation;

/**
 * Whether styles were saved in this page, and what the last such save was said to be of.
 */
let stylesSaved = false;
let claimAtSave;

/**
 * The styles and the variations last looked at, so each state of them is looked at once.
 */
let stylesSeen;
let variationsSeen;

/**
 * Whether the save of styles under way is the person's word to write all the site's styles
 * into the theme.
 */
let savingEverything = false;

/**
 * What the theme's styles the editor holds were read from, as the server names it: with
 * the page, and again whenever they are read again here. A save of styles sends it back,
 * and is refused when the theme's files have changed since.
 *
 * @type {string|undefined}
 */
let stylesBase;

/**
 * Follows the styles as they are picked, edited and saved, for what the next save of them
 * is said to be of.
 */
function watchChosenVariation() {
	const core = select( coreStore );
	const id = core.__experimentalGetCurrentGlobalStylesId?.();
	if ( ! id ) {
		return;
	}

	const user = core.getEditedEntityRecord( 'root', STYLES_ENTITY, id );
	const variations =
		core.__experimentalGetCurrentThemeGlobalStylesVariations?.();
	if ( user === stylesSeen && variations === variationsSeen ) {
		return;
	}
	stylesSeen = user;
	variationsSeen = variations;

	chosenVariation = nextStyleClaim( {
		hasEdits: core.hasEditsForEntityRecord( 'root', STYLES_ENTITY, id ),
		saved: stylesSaved,
		atSave: claimAtSave,
		current: chosenVariation,
		styles: user,
		variations,
	} );
}

/**
 * Whether the Site Editor is showing its canvas, where notices are shown. Its other
 * screens, Design → Styles among them, show snackbars and no notices.
 *
 * @return {boolean} Whether a notice would be seen.
 */
function showsNotices() {
	return (
		! window.location.pathname.endsWith( '/site-editor.php' ) ||
		new URLSearchParams( window.location.search ).get( 'canvas' ) === 'edit'
	);
}

/**
 * What is being said of styles, by id: each once, as a notice where notices are shown and
 * as a snackbar where they are not.
 *
 * @type {Map<string, {status: string, message: string, actions: Object[], as?: string}>}
 */
const said = new Map();

/**
 * Puts each thing being said of styles where it is seen on the screen now, and forgets
 * what the person dismissed.
 */
function placeWhatIsSaid() {
	if ( said.size === 0 ) {
		return;
	}

	const { createNotice, removeNotice } = dispatch( noticesStore );
	const up = new Set(
		select( noticesStore )
			.getNotices()
			.map( ( notice ) => notice.id )
	);
	const as = showsNotices() ? 'notice' : 'snackbar';
	const idAs = ( id, form ) =>
		form === 'notice' ? id : `${ id }-snackbar`;

	for ( const [ id, saying ] of said ) {
		if ( saying.as && ! up.has( idAs( id, saying.as ) ) ) {
			said.delete( id );
			continue;
		}
		if ( saying.as === as ) {
			continue;
		}
		if ( saying.as ) {
			removeNotice( idAs( id, saying.as ) );
		}
		saying.as = as;
		createNotice(
			saying.status,
			saying.message,
			as === 'notice'
				? {
						id: idAs( id, as ),
						isDismissible: saying.status !== 'info',
						actions: saying.actions,
				  }
				: {
						id: idAs( id, as ),
						type: 'snackbar',
						explicitDismiss: true,
						// A snackbar has room for one.
						actions: saying.actions.slice( 0, 1 ),
				  }
		);
	}
}

/**
 * Says something of styles where it will be seen.
 *
 * @param {string}   id      What it is, so it is said once.
 * @param {string}   status  `info`, `warning` or `error`.
 * @param {string}   message The words.
 * @param {Object[]} actions What can be done about it, the first of which a snackbar offers.
 */
function say( id, status, message, actions = [] ) {
	unsay( id );
	said.set( id, { status, message, actions } );
	placeWhatIsSaid();
}

/**
 * Takes down something said of styles.
 *
 * @param {string} id What it is.
 */
function unsay( id ) {
	const saying = said.get( id );
	if ( ! saying ) {
		return;
	}
	said.delete( id );
	if ( saying.as ) {
		dispatch( noticesStore ).removeNotice(
			saying.as === 'notice' ? id : `${ id }-snackbar`
		);
	}
}

/**
 * The refusals that stand, by the `name/key` of what was refused: the entity; the words,
 * to know WordPress's own notices of them by; the error they were read from, which stands
 * until that entity's next save is answered; whether it was over files that changed; and
 * the notice that says them, which other refusals in the same words share.
 *
 * @type {Map<string, {record: Object, message: string, error: Object, fileChanged: boolean, notice: string}>}
 */
const refusals = new Map();

/**
 * The words of every refusal said in this Save, those since forgotten included.
 *
 * @type {Set<string>}
 */
const refusedWords = new Set();

/**
 * The notices of WordPress's that have been looked at.
 *
 * @type {WeakSet<Object>}
 */
const seenNotices = new WeakSet();

/**
 * The notices on screen when the save in progress began: an earlier save's, which says
 * nothing of this one, however long it stays.
 *
 * @type {WeakSet<Object>}
 */
const earlierNotices = new WeakSet();

/**
 * The save errors already shown, so each is shown once.
 *
 * @type {WeakSet<Object>}
 */
const reported = new WeakSet();

let installed = false;

/**
 * The lists of templates and parts the Site Editor's page carries as it is printed.
 * `apiFetch` answers the first request for each from the page, however long after.
 */
const PRELOADED_LISTS = [
	'/wp/v2/templates?context=edit&per_page=-1',
	'/wp/v2/template-parts?context=edit&per_page=-1',
];

let preloadsDropped = false;

/**
 * Uses up the lists printed with the page, once a template has been saved.
 *
 * The editor reads its lists again after every save, and the first read of each is
 * answered from the page: with the template as it was before the save, still stored on
 * the site. Asking first leaves the editor's own request to reach the server.
 */
function dropPreloadedLists() {
	if (
		preloadsDropped ||
		! window.location.pathname.endsWith( '/site-editor.php' )
	) {
		return;
	}
	preloadsDropped = true;

	for ( const path of PRELOADED_LISTS ) {
		apiFetch( { path } ).catch( () => {} );
	}
}

/**
 * The notes of the saves named since the Save began, each once, in the order raised.
 *
 * @type {string[]}
 */
let notesOfSave = [];

/**
 * Adds the notes of the saves just named to those of the Save, and shows them all when
 * that adds any.
 *
 * @param {{path: string, notes: string[]}[]} saves The saves a notice just named.
 */
function showNotes( saves ) {
	const fresh = [
		...new Set( saves.flatMap( ( save ) => save.notes ) ),
	].filter( ( note ) => ! notesOfSave.includes( note ) );
	if ( fresh.length === 0 ) {
		return;
	}

	notesOfSave = [ ...notesOfSave, ...fresh ];
	dispatch( noticesStore ).createWarningNotice( notesOfSave.join( ' ' ), {
		id: NOTES_NOTICE,
	} );
}

/**
 * How many Saves have begun in this page, which numbers each.
 */
let saveNumber = 0;

/**
 * What the plugin's own "Saved to theme" snackbar names: the Save it is of, by number, the
 * files, and its words, to know it by while it is up.
 *
 * @type {?{save: number, paths: string[], message: string}}
 */
let ownSnackbar = null;

/**
 * Names files written to the theme in the plugin's own snackbar. One already up for the
 * same Save takes them after its own, so two saves of one Save end in one message.
 *
 * @param {string[]} paths  The files.
 * @param {number}   [save] The Save they were written in, by number.
 */
function nameOwnFiles( paths, save = saveNumber ) {
	if ( paths.length === 0 ) {
		return;
	}

	const earlier =
		ownSnackbar?.save === save &&
		select( noticesStore )
			.getNotices()
			.some(
				( notice ) =>
					notice.id === SAVED_NOTICE &&
					notice.content === ownSnackbar.message
			)
			? ownSnackbar.paths
			: [];
	const all = [ ...earlier, ...paths ];
	const message = savedToThemeMessage( all );
	ownSnackbar = { save, paths: all, message };

	dispatch( noticesStore ).createSuccessNotice( message, {
		id: SAVED_NOTICE,
		type: 'snackbar',
	} );
}

/**
 * Names what some entities wrote to the theme in a snackbar of the plugin's own, for a
 * save WordPress raises no notice for. What anything else wrote, a Save under way beside
 * it included, is left for its own notice to name.
 *
 * @param {string[]} entities The entities, as `name/key`.
 * @param {number}   [save]   The Save they saved in, by number.
 */
function announceSaves( entities, save = saveNumber ) {
	const saves = unannounced.filter( ( entry ) =>
		entities.includes( entry.entity )
	);
	forgetSavesOf( entities );

	const paths = pathsOf( saves );
	if ( paths.length ) {
		nameOwnFiles( paths, save );
		showNotes( saves );
	}
}

/**
 * Leaves for no other save to name what some entities wrote to the theme: a save of them
 * that said what came of it in words of its own. What anything else wrote, a Save under
 * way beside it included, is still to be named.
 *
 * @param {string[]} entities The entities, as `name/key`.
 */
function forgetSavesOf( entities ) {
	unannounced = unannounced.filter(
		( entry ) => ! entities.includes( entry.entity )
	);
}

/**
 * Whether the editor's own Save of its post is under way. It counts as saving from before
 * the Save panel's saves start.
 *
 * @return {boolean} Whether it is.
 */
function isEditorSaving() {
	const editor = select( 'core/editor' );

	return Boolean(
		editor?.isSavingPost?.() && ! editor?.isAutosavingPost?.()
	);
}

/**
 * Ends the Save when it is a save of some entities alone: when nothing else was saved in
 * it and nothing else is saving. A Save beside it, from the panel or the editor, ends with
 * WordPress's notice of it, and one it went on with, with what that is still waiting for.
 *
 * @param {string[]} entities The entities, as `name/key`.
 */
function endSaveIfOwn( entities ) {
	const others = [
		...saving.values(),
		...( select( coreStore ).__experimentalGetEntitiesBeingSaved?.() ??
			[] ),
	].some( ( { name, key } ) => ! entities.includes( `${ name }/${ key }` ) );

	if ( ! others && ! isEditorSaving() ) {
		endSave();
	}
}

/**
 * How each own save under way was made, by the `name/key` of each entity it saves, so a
 * refusal of it can make the same save again.
 *
 * @type {Map<string, {save: Function, nameFiles: boolean}>}
 */
const ownSaveCalls = new Map();

/**
 * Runs a save the plugin makes outside the Save panel, which says what came of it: in a
 * snackbar that names the files its entities wrote, or in words of its own or none, which
 * leaves those files for no other save to name. It ends the Save when the Save is its own.
 *
 * @param {string[]} entities            What it saves, as `name/key`.
 * @param {Function} save                Starts the save, and returns its promise.
 * @param {Object}   [options]           How what came of it is said.
 * @param {boolean}  [options.nameFiles] Whether the files are named here.
 * @param {number}   [options.inSave]    The Save it goes on with, by number, when not the
 *                                       last to begin.
 * @return {Promise<*>} What the save settles with.
 */
async function ownSave( entities, save, { nameFiles = false, inSave } = {} ) {
	const call = { save, nameFiles };
	ownSaves.add( entities );
	entities.forEach( ( entity ) => ownSaveCalls.set( entity, call ) );
	try {
		return await save();
	} finally {
		ownSaves.delete( entities );
		entities.forEach( ( entity ) => {
			if ( ownSaveCalls.get( entity ) === call ) {
				ownSaveCalls.delete( entity );
			}
		} );
		if ( nameFiles ) {
			announceSaves( entities, inSave );
		} else {
			forgetSavesOf( entities );
		}
		endSaveIfOwn( entities );
	}
}

/**
 * Ends a save of templates to the theme made outside the Save panel, by another of the
 * plugin's scripts: neither the files of the templates it sent nor the refusal of one is
 * said again. The files it hands over are named here, as every own save's are, and the
 * event is marked as handled so that script does not name them too. An event without
 * that detail is ignored.
 *
 * @param {CustomEvent} event The event that says so, whose detail holds the templates it
 *                            sent whose answer it said, as `records`, and the files they
 *                            wrote, as `paths`.
 */
function endOwnSave( event ) {
	const { records, paths } = event?.detail ?? {};
	if (
		! Array.isArray( records ) ||
		! records.every(
			( record ) =>
				typeof record?.name === 'string' &&
				[ 'string', 'number' ].includes( typeof record.key )
		)
	) {
		return;
	}

	const entities = records.map( ( { name, key } ) => `${ name }/${ key }` );
	forgetSavesOf( entities );
	entities.forEach( forgetRefusal );
	if (
		Array.isArray( paths ) &&
		paths.every( ( path ) => typeof path === 'string' )
	) {
		nameOwnFiles( paths );
		event.preventDefault();
	}
	endSaveIfOwn( entities );
}

/**
 * Ends the Save once the editor has taken in the answer of a save WordPress raises no
 * notice for and nothing here names: the next save is then another Save.
 */
function endSaveOnceAnswered() {
	setTimeout( () => {
		endSave();
	} );
}

/**
 * Sends a save that goes on with the last Save instead of beginning another, so what that
 * Save was refused for, and the menus that failed in it, still stand.
 *
 * @param {Function} save Starts the save, and returns its promise.
 * @return {Promise<*>} What the save settles with.
 */
async function goOnWithSave( save ) {
	continuing++;
	try {
		return await save();
	} finally {
		continuing--;
	}
}

let awaitingFontLibrary = false;

/**
 * The entities the Font Library saved to the theme while its window is open, as
 * `name/key`.
 *
 * @type {Set<string>}
 */
const fontLibrarySaves = new Set();

/**
 * Names the saves the Font Library made once its window is closed, and ends the Save: a
 * snackbar raised while it is open sits under it, and is gone before anyone sees it.
 *
 * @param {string} entity The entity it saved, as `name/key`.
 */
function announceOnceFontLibraryCloses( entity ) {
	fontLibrarySaves.add( entity );
	if ( awaitingFontLibrary ) {
		return;
	}
	awaitingFontLibrary = true;

	const observer = new window.MutationObserver( () => {
		if ( ! isFontLibraryOpen( document ) ) {
			observer.disconnect();
			awaitingFontLibrary = false;
			announceSaves( [ ...fontLibrarySaves ] );
			fontLibrarySaves.clear();
			endSave();
		}
	} );
	observer.observe( document.body, { childList: true, subtree: true } );
}

/**
 * The snackbars of WordPress's that were given file names, by id: what each said before,
 * what it says now, and the saves it names.
 *
 * @type {Map<string, {base: string, message: string, saves: Object[]}>}
 */
const replaced = new Map();

/**
 * Puts the file names into WordPress's own snackbar once it appears, so a save ends in
 * one message. When everything saved went to the theme the message is the plugin's;
 * otherwise WordPress's stays, with the files after it. A snackbar that already names
 * files takes the ones that arrive after it.
 */
function replaceCoreNotice() {
	const notice = select( noticesStore )
		.getNotices()
		.find(
			( candidate ) =>
				CORE_SAVE_NOTICES.includes( candidate.id ) &&
				candidate.status === 'success' &&
				! earlierNotices.has( candidate )
		);
	if ( ! notice ) {
		return;
	}
	if ( ! seenNotices.has( notice ) ) {
		seenNotices.add( notice );
		endSave( true );
	}
	const own = ( entry ) =>
		[ ...ownSaves ].some( ( entities ) =>
			entities.includes( entry.entity )
		);
	const arrived = unannounced.filter( ( entry ) => ! own( entry ) );
	if ( arrived.length === 0 ) {
		return;
	}

	const earlier = replaced.get( notice.id );
	const isOurs = earlier?.message === notice.content;
	const onlyTemplates = wentToThemeOnly(
		[ ...saving.values() ],
		stylesWentToTheme
	);
	let base = '';
	if ( isOurs ) {
		// A styles save answers after its template's notice is up: once it has gone to
		// the theme too, WordPress's words have nothing left to stand for.
		base = onlyTemplates ? '' : earlier.base;
	} else if ( ! onlyTemplates ) {
		base = notice.content;
	}
	const saves = [ ...( isOurs ? earlier.saves : [] ), ...arrived ];
	const message = savedToThemeMessage( pathsOf( saves ), base );
	unannounced = unannounced.filter( own );
	replaced.set( notice.id, { base, message, saves } );

	dispatch( noticesStore ).createSuccessNotice( message, {
		id: notice.id,
		type: 'snackbar',
		actions: base ? notice.actions : [],
	} );
	showNotes( saves );
}

/**
 * Whether a notice is on screen.
 *
 * @param {string} id The notice's id.
 * @return {boolean} Whether it is up.
 */
function isUp( id ) {
	return select( noticesStore )
		.getNotices()
		.some( ( notice ) => notice.id === id );
}

/**
 * Takes down a notice of refusals once no refusal of the Save is said by it.
 *
 * @param {string} id The notice's id.
 */
function takeDownUnlessShared( id ) {
	if ( [ ...refusals.values() ].some( ( { notice } ) => notice === id ) ) {
		return;
	}

	if ( id === STYLES_REFUSED ) {
		unsay( id );
		return;
	}
	if ( isUp( id ) ) {
		dispatch( noticesStore ).removeNotice( id );
	}
}

/**
 * Forgets the refusal of an entity whose save has since been answered otherwise.
 *
 * @param {string} entity The entity, as `name/key`.
 */
function forgetRefusal( entity ) {
	const refusal = refusals.get( entity );
	if ( ! refusal ) {
		return;
	}

	refusals.delete( entity );
	takeDownUnlessShared( refusal.notice );
}

/**
 * Ends the Save. One that WordPress's own notice ends, which only the Save panel's Save and
 * the editor's own raise, takes down the refusals of what it left out, unless it saved
 * menus alone: the Save panel still lists each as unsaved, and its reason is said again
 * when it is saved.
 *
 * @param {boolean} [announced] Whether WordPress's own notice of the Save ended it.
 */
function endSave( announced = false ) {
	saveEnded = true;
	const takesDownLeftOut = announced && personSave;
	personSave = false;
	if ( ! takesDownLeftOut ) {
		return;
	}

	for ( const [ entity, { record } ] of [ ...refusals ] ) {
		if (
			! saving.has( `${ record.kind }/${ record.name }/${ record.key }` )
		) {
			forgetRefusal( entity );
		}
	}
}

/**
 * Says why the save of a template or of styles was refused, once for each set of words:
 * a refusal over files that changed in a notice of its entity's own, with Save anyway;
 * any other in a notice of its words, which every refusal in the same words shares.
 *
 * @param {Object} record      The entity refused.
 * @param {string} record.kind Its kind.
 * @param {string} record.name Its name.
 * @param {string} record.key  Its key.
 * @param {Object} error       The error its save ended with.
 * @param {string} message     The words to say.
 */
function sayRefusal( { kind, name, key }, error, message ) {
	const entity = `${ name }/${ key }`;
	const isStyles = name === STYLES_ENTITY;
	const fileChanged = error.code === FILE_CHANGED;
	const earlier = refusals.get( entity );
	refusals.delete( entity );

	// Files that changed under the page are read again by loading it again, which the
	// message says costs what is unsaved here.
	const actions =
		error.code === 'pattern_builder_theme_changed'
			? [
					{
						label: __( 'Reload', 'pattern-builder' ),
						onClick: () => window.location.reload(),
					},
			  ]
			: [];
	const refusal = {
		record: { kind, name, key },
		message,
		error,
		fileChanged,
		notice: '',
	};
	refusedWords.add( message );
	const shared = fileChanged
		? undefined
		: [ ...refusals.values() ].find(
				( other ) => ! other.fileChanged && other.message === message
		  );

	if ( fileChanged ) {
		refusal.notice = `${ REFUSED_NOTICE }/${ entity }`;
		refusals.set( entity, refusal );
		// Made again as it was made: an own save may have no edits to save, which a save
		// of the edits would send nothing for.
		const again = ownSaveCalls.get( entity ) ?? {
			save: () =>
				dispatch( coreStore ).saveEditedEntityRecord( kind, name, key ),
			nameFiles: true,
		};
		const inSave = saveNumber;
		dispatch( noticesStore ).createErrorNotice( message, {
			id: refusal.notice,
			// The files named changed under the editor. What is on screen is the
			// person's to keep over those files as they are now, if they say so, now
			// that they have been told; a file that changes again is refused again.
			actions: [
				{
					label: __( 'Save anyway', 'pattern-builder' ),
					onClick: () => {
						overwriteNext.set( entity, error.data?.marks ?? {} );
						// WordPress raises no notice for it: what it wrote is named here,
						// and a refusal of it is said as any other is.
						ownSave( [ entity ], () => goOnWithSave( again.save ), {
							nameFiles: again.nameFiles,
							inSave,
						} ).catch( () => {} );
					},
				},
			],
		} );
	} else if ( shared && ( ! isStyles || shared.notice === STYLES_REFUSED ) ) {
		refusal.notice = shared.notice;
		refusals.set( entity, refusal );
	} else if ( isStyles ) {
		// Styles are saved from screens that show no notices too, so words they share
		// with a template are said as theirs.
		refusal.notice = STYLES_REFUSED;
		refusals.set( entity, refusal );
		if ( shared ) {
			const former = shared.notice;
			for ( const other of refusals.values() ) {
				if ( other.notice === former ) {
					other.notice = STYLES_REFUSED;
				}
			}
			takeDownUnlessShared( former );
		}
		say( STYLES_REFUSED, 'error', message, actions );
	} else {
		// Keyed by the words themselves, which no entity's notice id can be.
		refusal.notice = `${ REFUSED_NOTICE }:${ message }`;
		refusals.set( entity, refusal );
		dispatch( noticesStore ).createErrorNotice( message, {
			id: refusal.notice,
			actions,
		} );
	}

	if ( earlier && earlier.notice !== refusal.notice ) {
		takeDownUnlessShared( earlier.notice );
	}
}

/**
 * Shows the server's reason when a save of a template or of styles was refused, and takes
 * down the editor's notices that say only that saving failed. With the switch on, the
 * server takes every save of styles, a theme it cannot write included, so a refusal is
 * said whatever the page was told about the theme.
 */
function reportRefusals() {
	const { getLastEntitySaveError, isSavingEntityRecord } =
		select( coreStore );

	for ( const record of saving.values() ) {
		const { kind, name, key } = record;
		const entity = `${ name }/${ key }`;
		if (
			! (
				TEMPLATE_POST_TYPES.includes( name ) || name === STYLES_ENTITY
			) ||
			following.has( entity ) ||
			isSavingEntityRecord( kind, name, key )
		) {
			continue;
		}

		const error = getLastEntitySaveError( kind, name, key );
		if ( ! error ) {
			// Saved again in the same Save, and this time it went through.
			forgetRefusal( entity );
			continue;
		}
		if ( reported.has( error ) ) {
			continue;
		}
		reported.add( error );

		// Said as text, as WordPress says the words of a failure.
		const message = decodeEntities( refusalMessage( error ) );
		if ( message ) {
			sayRefusal( record, error, message );
		} else {
			// Saved again and failed for a reason WordPress's own notice says.
			forgetRefusal( entity );
		}
	}

	// WordPress's own words, in its own text domain, to find its notice by.
	const savingFailed = __( 'Saving failed.' );
	const theirs = select( noticesStore )
		.getNotices()
		.filter(
			( notice ) =>
				! earlierNotices.has( notice ) && notice.status === 'error'
		);

	// A Save is over once WordPress has said it failed, whatever is done with its notice.
	if (
		theirs.some(
			( notice ) =>
				CORE_SAVE_NOTICES.includes( notice.id ) ||
				notice.content === savingFailed
		)
	) {
		endSave( true );
	}

	if ( refusals.size === 0 && refusedWords.size === 0 ) {
		return;
	}

	// The failures of the Save that still stand and are not refusals shown.
	const others = [ ...saving.values() ]
		.map( ( { kind, name, key } ) => ( {
			entity: `${ name }/${ key }`,
			error: getLastEntitySaveError( kind, name, key ),
		} ) )
		.filter(
			( { entity, error } ) =>
				error && refusals.get( entity )?.error !== error
		);

	// One Save can raise two notices of WordPress's, in either order and before or after
	// the refusals are in: the Save panel's, and the editor's for its own entity.
	const editor = select( 'core/editor' );
	const save = {
		refusals,
		refusedWords,
		currentPost: `${ editor?.getCurrentPostType?.() }/${ editor?.getCurrentPostId?.() }`,
		savingFailed,
		everyFailureRefused: others.length === 0,
		otherWords: others.find( ( { error } ) => error.message )?.error
			.message,
		decode: decodeEntities,
	};

	for ( const notice of theirs ) {
		if ( isRefusedFailure( notice, save ) ) {
			dispatch( noticesStore ).removeNotice( notice.id );
			continue;
		}

		// The panel's notice stays, for what else failed: in that failure's words.
		const words = panelWordsInstead( notice, save );
		if ( words ) {
			dispatch( noticesStore ).createErrorNotice( words, {
				id: notice.id,
				type: notice.type,
				actions: notice.actions,
			} );
		}
	}
}

/**
 * Reads the theme's own styles and its style variations again, after a save changed the
 * files they come from. The editor reads each once and lays the site's styles over them,
 * so without this it would show the theme as it was until the page is loaded again.
 *
 * @return {Promise<void>}
 */
export async function refreshThemeStyles() {
	const stylesheet = select( coreStore ).getCurrentTheme()?.stylesheet;
	if ( ! stylesheet ) {
		return;
	}

	// A query of its own, so neither answer is one the page was printed with.
	const query = { context: 'view', _pattern_builder: Date.now() };
	const base = `/wp/v2/global-styles/themes/${ stylesheet }`;

	try {
		const [ answer, variations ] = await Promise.all( [
			apiFetch( { path: addQueryArgs( base, query ), parse: false } ),
			apiFetch( { path: addQueryArgs( `${ base }/variations`, query ) } ),
		] );
		const styles = await answer.json();
		stylesBase = answer.headers.get( BASE_HEADER ) ?? stylesBase;
		const actions = dispatch( coreStore );

		actions.__experimentalReceiveThemeBaseGlobalStyles?.(
			stylesheet,
			styles
		);
		actions.__experimentalReceiveThemeGlobalStyleVariations?.(
			stylesheet,
			variations
		);
	} catch {
		// The save stands; a reload shows the theme as it is.
	}
}

/**
 * How long a template's save waits for the menus saved with it.
 */
const MENU_WAIT = 20000;

/**
 * The reads of a menu WordPress takes the menu's lock for: of the menu, of its revisions,
 * and of any list of menus. A save of the menu waits for each to end before it starts.
 */
const MENU_READS = [
	'getEntityRecord',
	'getEntityRecords',
	'getRevisions',
	'getRevision',
];

/**
 * Whether WordPress is reading a menu, so a save of it waits.
 *
 * @param {number} key The menu's ID.
 * @return {boolean} Whether a read that holds its lock is under way.
 */
function isMenuBeingRead( key ) {
	const resolvers = select( coreStore ).getCachedResolvers?.() ?? {};
	let reading = false;

	for ( const selector of MENU_READS ) {
		resolvers[ selector ]?.forEach?.( ( state, args ) => {
			if (
				state?.status === 'resolving' &&
				args?.[ 0 ] === 'postType' &&
				args?.[ 1 ] === 'wp_navigation' &&
				// A read asked for by a screen's address names its menu as a string.
				( selector === 'getEntityRecords' ||
					Number( args[ 2 ] ) === key )
			) {
				reading = true;
			}
		} );
	}

	return reading;
}

/**
 * The IDs of the menus being saved.
 *
 * @return {number[]} Their IDs.
 */
function menusBeingSaved() {
	return ( select( coreStore ).__experimentalGetEntitiesBeingSaved?.() ?? [] )
		.filter( ( { name } ) => name === 'wp_navigation' )
		.map( ( { key } ) => key );
}

/**
 * The menus with changes to save that are not saving and that WordPress is reading: a
 * save of one started now waits for the read to end.
 *
 * @param {number[]} inFlight The IDs of the menus being saved.
 * @return {number[]} Their IDs.
 */
function menusHeldBack( inFlight = menusBeingSaved() ) {
	return ( select( coreStore ).__experimentalGetDirtyEntityRecords?.() ?? [] )
		.filter(
			( { name, key } ) =>
				name === 'wp_navigation' &&
				! inFlight.includes( key ) &&
				isMenuBeingRead( key )
		)
		.map( ( { key } ) => key );
}

/**
 * The menus a Save has not been answered for: those saving, and those with changes to save
 * that WordPress is reading. The editor starts every save of one Save in one turn, and a
 * menu's waits for a read of it to end; once the read ends, the menu is saving if it is in
 * the Save.
 *
 * @return {{saving: number[], loading: number[]}} Their IDs: of the menus saving or saved in
 *                                                 this Save, and of those only being read.
 */
function menusUnanswered() {
	const inFlight = menusBeingSaved();
	const held = menusHeldBack( inFlight );

	return {
		saving: [
			...inFlight,
			...held.filter( ( key ) => menusOfSave.has( key ) ),
		],
		loading: held.filter( ( key ) => ! menusOfSave.has( key ) ),
	};
}

/**
 * Whether a look at the menus waited for is due, so that one change of the stores after
 * another asks for no more than one.
 */
let lettingGo = false;

/**
 * Forgets each menu waited for that is neither saving nor being read, looked at a turn
 * after a change of the stores: the save a read held back starts in the turn that read
 * ends.
 */
function letGoOfMenus() {
	if ( lettingGo || menusWaitedFor.size === 0 ) {
		return;
	}
	lettingGo = true;

	setTimeout( () => {
		lettingGo = false;
		const inFlight = menusBeingSaved();
		for ( const menu of [ ...menusWaitedFor ] ) {
			if ( ! inFlight.includes( menu ) && ! isMenuBeingRead( menu ) ) {
				menusWaitedFor.delete( menu );
			}
		}
	} );
}

/**
 * The blocks on screen, each with the blocks inside it. A template part's blocks are a
 * list of the part's own, which the template's tree does not hold, so each block is asked
 * for the blocks inside it.
 *
 * @param {string} [clientId] The block whose blocks to list; none for the document's.
 * @return {Object[]} The blocks.
 */
function blocksOnScreen( clientId ) {
	return ( select( 'core/block-editor' )?.getBlocks?.( clientId ) ?? [] ).map(
		( block ) => ( {
			...block,
			innerBlocks: blocksOnScreen( block.clientId ),
		} )
	);
}

/**
 * The document the editor has open.
 *
 * @return {{postType: string, id: string}} Its post type and ID.
 */
function documentOnScreen() {
	const editor = select( 'core/editor' );

	return {
		postType: editor?.getCurrentPostType?.(),
		id: editor?.getCurrentPostId?.(),
	};
}

/**
 * Whether a template being saved shows any of some menus: by its own blocks on screen, or,
 * for one that is not on screen, by the markup being saved.
 *
 * @param {?{postType: string, id: string}} template The template.
 * @param {Array<number|string>}            menus    The menus' IDs.
 * @param {string|undefined}                content  The markup being saved, if any.
 * @return {boolean} Whether one of its Navigation blocks shows one of them.
 */
function showsMenu( template, menus, content ) {
	if ( ! template || menus.length === 0 ) {
		return false;
	}

	const key = `${ template.postType }/${ template.id }`;
	const theme = select( coreStore ).getCurrentTheme?.()?.stylesheet ?? '';
	const blocks = blocksOnScreen();
	const root = documentOnScreen();
	let saved;

	return menus.some( ( menu ) => {
		if (
			templatesShowingMenu( blocks, menu, root, theme ).some(
				( owner ) => `${ owner.postType }/${ owner.id }` === key
			)
		) {
			return true;
		}
		if ( typeof content !== 'string' ) {
			return false;
		}
		if ( saved === undefined ) {
			try {
				saved = parse( content );
			} catch {
				saved = [];
			}
		}

		return templatesShowingMenu( saved, menu, template, theme ).length > 0;
	} );
}

/**
 * Resolves once the menus of the Save are answered, and fails a template's save when a
 * menu it shows was not saved.
 *
 * A menu named by a Navigation block is written into the template's file, from the menu as
 * the site holds it. One Save sends the template and the menu at the same moment, and a
 * template that arrived first, or went on after a menu it shows failed, would be written
 * with the menu as it was before. A template that shows a menu that failed in its Save is
 * refused as soon as that is seen, whatever else is still saving, and so is one already
 * refused for a menu in it. One still waiting after `MENU_WAIT` is refused if it shows a
 * menu not yet answered, and sent otherwise.
 *
 * @param {?{postType: string, id: string}} template The template being saved.
 * @param {string|undefined}                content  The markup being saved, if any.
 * @return {Promise<void>} Settles when the menus are answered.
 */
function menusSaved( template, content ) {
	const key = template ? `${ template.postType }/${ template.id }` : '';
	const refuse = ( message, reject ) => {
		if ( key ) {
			refusedForMenu.set( key, message );
		}
		reject( {
			code: 'pattern_builder_menu_not_saved',
			message,
			data: { status: 409 },
		} );
	};

	return new Promise( ( resolve, reject ) => {
		const started = Date.now();
		const check = () => {
			if ( refusedForMenu.has( key ) ) {
				refuse( refusedForMenu.get( key ), reject );
				return;
			}
			if ( showsMenu( template, [ ...menusFailed ], content ) ) {
				refuse(
					__(
						'The template was not saved, because a menu saved with it could not be saved, and its file would have been written with the menu as it was. Save again.',
						'pattern-builder'
					),
					reject
				);
				return;
			}

			const unanswered = menusUnanswered();
			const all = [ ...unanswered.saving, ...unanswered.loading ];
			all.forEach( ( menu ) => menusWaitedFor.add( menu ) );
			if ( all.length && Date.now() - started <= MENU_WAIT ) {
				setTimeout( check, 50 );
			} else if ( showsMenu( template, unanswered.saving, content ) ) {
				refuse(
					__(
						'The template was not saved, because a menu saved with it had not finished saving, and its file would have been written with the menu as it was. Save again.',
						'pattern-builder'
					),
					reject
				);
			} else if ( showsMenu( template, unanswered.loading, content ) ) {
				refuse(
					__(
						'The template was not saved, because a menu it shows was still loading, and its file would have been written with the menu as it was. Save again.',
						'pattern-builder'
					),
					reject
				);
			} else {
				resolve();
			}
		};

		// After the turn in which the editor starts every save of this Save.
		setTimeout( check, 0 );
	} );
}

/**
 * A template as the editor writes it when nobody has touched it.
 *
 * @param {string} content The template's markup, as it was read.
 * @return {string} The same, parsed and written back by the editor.
 */
function documentAsRead( content ) {
	try {
		return serialize( parse( content ) );
	} catch {
		return content;
	}
}

/**
 * A template's save request with what the server compares the saved blocks against: the
 * editor's own writing of each pattern the template may hold a copy of, when the template
 * was read, and the marks of its file and of its media patterns as they were read.
 *
 * @param {Object} options The options `apiFetch` was called with.
 * @return {Promise<Object>} The options to send.
 */
async function withEvidence( options ) {
	if ( ! options.data ) {
		return options;
	}

	const template = templateOfRequest( options );
	const record = template
		? select( coreStore ).getEntityRecord(
				'postType',
				template.postType,
				template.id
		  )
		: undefined;
	const content =
		typeof options.data?.content === 'string'
			? options.data.content
			: record?.content?.raw ?? '';
	const slugs = candidatePatterns( record, content );
	const read = record?.[ EDITOR_FIELD ]?.read;
	const file = record?.[ EDITOR_FIELD ]?.file;
	const marks = record?.[ EDITOR_FIELD ]?.patterns;
	const key = template ? `${ template.postType }/${ template.id }` : '';
	const overwrite = overwriteNext.get( key );
	overwriteNext.delete( key );

	let patterns = [];
	if ( slugs.length ) {
		try {
			patterns = await resolveSelect( coreStore ).getBlockPatterns();
		} catch {}
	}

	return {
		...options,
		data: {
			...options.data,
			// When the template was read says which menus were changed since, whether
			// or not it holds a pattern.
			...( read ? { [ READ_PARAM ]: read } : {} ),
			...( typeof file === 'string' ? { [ FILE_PARAM ]: file } : {} ),
			// The template's media patterns as read: a save never writes over one that
			// changed since. An empty list is sent too, and says none was referenced.
			...( marks && typeof marks === 'object'
				? { [ PATTERNS_PARAM ]: marks }
				: {} ),
			...( overwrite ? { [ OVERWRITE_PARAM ]: overwrite } : {} ),
			// A save sent after a menu may differ from the template as it was read in
			// its menus alone, and the editor's own writing of what it read is what
			// that is measured against: parsing rewrites blocks nobody touched. Only
			// while the record is the theme's file: a customization is not the file.
			...( options.data[ FOLLOWS_MENU_PARAM ] &&
			record?.source === 'theme' &&
			typeof record?.content?.raw === 'string'
				? { [ DOCUMENT_PARAM ]: documentAsRead( record.content.raw ) }
				: {} ),
			...( menusMade.size
				? { [ FALLBACK_PARAM ]: [ ...menusMade ] }
				: {} ),
			...( menusChanged.size
				? { [ MENUS_PARAM ]: [ ...menusChanged ] }
				: {} ),
			...( slugs.length
				? {
						[ WITNESSES_PARAM ]: witnessesOf(
							slugs,
							patterns,
							parse,
							serialize,
							patternsWritten
						),
				  }
				: {} ),
		},
	};
}

/**
 * The patterns a save to the theme wrote while this page was open. The editor was given
 * each as it was when the page loaded and does not read them again, so it no longer bears
 * witness to them.
 *
 * @type {Set<string>}
 */
const patternsWritten = new Set();

/**
 * Has the editor read the theme's patterns again once a save wrote some, before the
 * editor takes in the save's answer: the answer references them, and the editor shows a
 * reference with the pattern as it last read it.
 *
 * @param {string[]} names The patterns the save wrote.
 * @return {Promise<void>} Settled once they are read, or reading failed.
 */
async function patternsReadAgain( names ) {
	names.forEach( ( name ) => patternsWritten.add( name ) );
	try {
		await dispatch( coreStore ).invalidateResolution(
			'getBlockPatterns',
			[]
		);
		await resolveSelect( coreStore ).getBlockPatterns();
	} catch {}
}

/**
 * The templates whose next save the person chose to send over files that changed, by
 * `postType/id`: for each, the mark of every file the refusal named, by its path.
 *
 * @type {Map<string, Object<string, string>>}
 */
const overwriteNext = new Map();

/**
 * When each template's save was last sent, by `postType/id`.
 *
 * @type {Map<string, number>}
 */
const templateSaveSent = new Map();

/**
 * The menus saved since the templates showing them were last looked for, each with when
 * its save was sent.
 *
 * @type {Map<number, number>}
 */
const menusJustSaved = new Map();

let followingMenus = false;

/**
 * The templates a save is being sent for after a menu, by `postType/id`.
 *
 * @type {Set<string>}
 */
const following = new Set();

/**
 * Every menu saved in the editor since the page loaded. The editor reads a template again
 * after each save, so when it last read one says nothing of a menu changed before that.
 *
 * @type {Set<number>}
 */
const menusChanged = new Set();

/**
 * The menus WordPress handed the editor for Navigation blocks that name none, and that
 * the editor has not saved since. On a site with a classic menu, or with no menu at all,
 * WordPress makes that menu when it is first asked, which is after the template was read
 * and is nobody building a menu.
 *
 * @type {Set<number>}
 */
const menusMade = new Set();

/**
 * How far before a menu's save a template's can have been sent and still be of the same
 * Save: the editor sends every save of one Save in one turn.
 */
const SAME_SAVE = 1000;

/**
 * Saves to the theme each template on screen that shows a menu just saved, when the
 * Save that saved the menu did not save the template too.
 *
 * A menu built or changed from a Navigation block changes the menu and nothing of the
 * template: the editor saves the menu alone, and the theme's file would go on without
 * it. The template is sent as it is on screen, so its file takes the menu. One with edits
 * of its own that were left out of the Save is left alone: saving it is still the
 * person's to choose, and its next save writes the menu.
 *
 * Nobody pressed Save for this, so it is held to less than a save is. Only where the
 * blocks on screen are a template's or a part's own: a page in the post editor is neither,
 * whichever template it uses. And the save says what it is, and the server writes it only
 * if nothing but the file's Navigation blocks would change; when the file is no longer
 * what this editor shows, it is left alone and the person is told.
 */
function followMenus() {
	if ( followingMenus ) {
		return;
	}
	followingMenus = true;

	const follow = async () => {
		const core = select( coreStore );
		if ( ( core.__experimentalGetEntitiesBeingSaved?.() ?? [] ).length ) {
			setTimeout( follow, 100 );
			return;
		}

		const menus = [ ...menusJustSaved ];
		menusJustSaved.clear();
		followingMenus = false;

		const root = documentOnScreen();
		const blocks = blocksOnScreen();
		const theme = core.getCurrentTheme?.()?.stylesheet ?? '';
		const saved = [];

		for ( const [ menu, sent ] of menus ) {
			for ( const owner of templatesShowingMenu(
				blocks,
				menu,
				root,
				theme
			) ) {
				const key = `${ owner.postType }/${ owner.id }`;
				if (
					( templateSaveSent.get( key ) ?? 0 ) >= sent - SAME_SAVE ||
					core.hasEditsForEntityRecord(
						'postType',
						owner.postType,
						owner.id
					)
				) {
					continue;
				}

				templateSaveSent.set( key, Date.now() );
				following.add( key );
				try {
					await goOnWithSave( () =>
						dispatch( coreStore ).saveEntityRecord(
							'postType',
							owner.postType,
							{
								id: owner.id,
								content: serialize( owner.blocks ),
								[ FOLLOWS_MENU_PARAM ]: true,
							},
							{ throwOnError: true }
						)
					);
					saved.push( key );
				} catch ( error ) {
					// Said here, as what it is: nobody's Save failed.
					reported.add( error );
					endSave();
					const message = decodeEntities( refusalMessage( error ) );
					if ( message ) {
						dispatch( noticesStore ).createWarningNotice( message, {
							id: NOT_FOLLOWED_NOTICE,
						} );
					}
				}
				following.delete( key );
			}
		}

		if ( saved.length ) {
			announceSaves( saved );
			endSave();
		}
	};

	setTimeout( follow, 100 );
}

/**
 * Whether saving a template goes to the theme on this site, as the page or the toggle
 * last said.
 *
 * @return {boolean} Whether the switch is on.
 */
function isSwitchOn() {
	return window.patternBuilderSettings?.saveToTheme?.enabled === true;
}

/**
 * Starts listening for saves, once per page.
 */
export function installSaveToThemeMonitor() {
	if ( installed ) {
		return;
	}
	installed = true;
	stylesBase = window.patternBuilderSettings?.saveToTheme?.stylesBase;
	window.addEventListener( THEME_STYLES_CHANGED, () => {
		if ( isSwitchOn() ) {
			refreshThemeStyles();
		}
	} );
	window.addEventListener( OWN_SAVE_ENDED, endOwnSave );

	apiFetch.use( ( options, next ) => {
		// With the switch off this is WordPress's own editor, and nothing here takes part.
		if ( ! isSwitchOn() ) {
			return next( options );
		}

		if ( isStylesSaveRequest( options ) ) {
			if ( canSaveToTheme( window.patternBuilderSettings ) ) {
				const headers = { ...options.headers };
				if ( stylesBase ) {
					headers[ BASE_HEADER ] = stylesBase;
				}
				if ( savingEverything ) {
					// All of it goes where the notice said, whatever was picked since.
					headers[ EVERYTHING_HEADER ] = '1';
				} else if ( chosenVariation !== undefined ) {
					headers[ VARIATION_HEADER ] =
						encodeURIComponent( chosenVariation );
				}
				options = { ...options, headers };
			}

			const claim = savingEverything ? undefined : chosenVariation;

			return next( options ).then(
				async ( body ) => {
					const save = themeSaveOf( body );
					const notes = styleSaveNotesOf( body );
					stylesBase = body?.[ THEME_SAVE_FIELD ]?.base ?? stylesBase;
					stylesSaved = true;
					claimAtSave = claim;

					if ( notes.length ) {
						// What stayed on the site and why, or what a file took from where.
						say( STYLES_NOTES, 'warning', notes.join( ' ' ) );
					}
					if ( save ) {
						// Before the editor has the answer: it takes what was written out of the
						// site's styles, and the theme's have to hold it by then.
						await refreshThemeStyles();
						stylesWentToTheme = true;
						const entity = `${ STYLES_ENTITY }/${ stylesOfRequest(
							options
						) }`;
						// Its notes are said already.
						unannounced.push( { ...save, notes: [], entity } );

						// WordPress raises no notice for the save the Font Library makes.
						if ( isFontLibraryOpen( document ) ) {
							announceOnceFontLibraryCloses( entity );
						}
					} else if ( isFontLibraryOpen( document ) ) {
						endSaveOnceAnswered();
					}

					return body;
				},
				( error ) => {
					if ( isFontLibraryOpen( document ) ) {
						endSaveOnceAnswered();
					}
					throw error;
				}
			);
		}

		// The menu for blocks that name none, as WordPress hands it over.
		if (
			/\/wp-block-editor\/v1\/navigation-fallback/.test(
				String( options?.path ?? options?.url ?? '' )
			)
		) {
			return next( options ).then( ( body ) => {
				if (
					Number.isInteger( body?.id ) &&
					! menusChanged.has( body.id )
				) {
					menusMade.add( body.id );
				}

				return body;
			} );
		}

		if ( isMenuSaveRequest( options ) ) {
			const sent = Date.now();
			const made = ! menuOfRequest( options );

			return next( options ).then(
				( body ) => {
					if ( body?.id ) {
						// Made or changed, a menu saved from the editor is someone's work.
						menusMade.delete( body.id );
						menusChanged.add( body.id );

						// A menu just made is named by its block, which is a change to the
						// template for its own Save to carry.
						if (
							! made &&
							canSaveToTheme( window.patternBuilderSettings )
						) {
							menusJustSaved.set( body.id, sent );
							followMenus();
						}
					}

					return body;
				},
				( error ) => {
					const menu = menuOfRequest( options );
					if ( menusOfSave.has( menu ) ) {
						menusFailed.add( menu );
					}
					throw error;
				}
			);
		}

		if ( ! isTemplateSaveRequest( options ) ) {
			return next( options );
		}

		const template = templateOfRequest( options );

		return menusSaved( template, options.data?.content )
			.then( () => {
				if ( template ) {
					templateSaveSent.set(
						`${ template.postType }/${ template.id }`,
						Date.now()
					);
				}

				return withEvidence( options );
			} )
			.then( ( evidenced ) => next( evidenced ) )
			.then( async ( body ) => {
				dropPreloadedLists();

				const save = themeSaveOf( body );
				if ( save?.patterns.length ) {
					await patternsReadAgain( save.patterns );
				}
				const written = template ?? templateMadeBy( options, body );
				const entity = written
					? `${ written.postType }/${ written.id }`
					: null;
				if ( save ) {
					unannounced.push( { ...save, entity } );

					// WordPress says a new template was created, in a snackbar with no name
					// to find it by, so where it went is said beside it.
					if ( isTemplateCreateRequest( options ) && entity ) {
						setTimeout( () => {
							announceSaves( [ entity ] );
							// Saved before it had an id, it is in the Save under none.
							endSaveIfOwn( [
								entity,
								`${ written.postType }/undefined`,
							] );
						} );
					}
				}

				return body;
			} );
	} );

	subscribe( () => {
		if ( ! isSwitchOn() ) {
			return;
		}

		// What is dispatched from here calls this again before it returns: it is looked
		// at again once this pass is over instead.
		if ( watching ) {
			changedWhileWatching = true;
			return;
		}
		watching = true;
		try {
			let passes = 0;
			do {
				changedWhileWatching = false;
				watchSaves();
			} while ( changedWhileWatching && ++passes < MAX_PASSES );

			if ( changedWhileWatching ) {
				// eslint-disable-next-line no-console
				console.warn(
					`Pattern Builder: the stores were still changing after ${ MAX_PASSES } passes over a save; looking again at their next change.`
				);
			}
		} finally {
			watching = false;
		}
	} );
}

/**
 * Whether the stores' latest change is being looked at, and whether they changed again
 * while it was.
 */
let watching = false;
let changedWhileWatching = false;

/**
 * How many times one change of the stores is looked at again, at most, when what is
 * dispatched from here changes them again.
 */
const MAX_PASSES = 20;

/**
 * Whether the last Save, not seen to end, has something still to come: a menu it waited
 * for, still saving or being read, or the saves of the Font Library, named together once
 * its window closes.
 *
 * @return {boolean} Whether a save beginning now goes on with it.
 */
function lastSaveGoesOn() {
	return ! saveEnded && ( menusWaitedFor.size > 0 || awaitingFontLibrary );
}

/**
 * Begins a Save the person started. What a menu that failed refuses is of one Save, so it
 * is forgotten whether or not the last Save goes on, and so are the menus waited for and
 * the warning that a part was not updated after a menu. Unless the last Save goes on, a
 * refusal of it whose entity holds no edits any more comes down, and no save to the theme
 * from before is named by this one; any other refusal stands until that entity is saved in
 * this Save, whose answer then decides, or until this Save ends without it.
 */
function beginSave() {
	menusOfSave.clear();
	menusFailed.clear();
	refusedForMenu.clear();
	menusWaitedFor.clear();
	if ( isUp( NOT_FOLLOWED_NOTICE ) ) {
		dispatch( noticesStore ).removeNotice( NOT_FOLLOWED_NOTICE );
	}

	if ( ! saveEnded ) {
		return;
	}
	saveEnded = false;
	saveNumber++;
	personSave = false;
	saving.clear();
	unannounced = [];
	notesOfSave = [];
	refusedWords.clear();
	stylesWentToTheme = false;

	const { hasEditsForEntityRecord } = select( coreStore );
	for ( const [ entity, { record } ] of [ ...refusals ] ) {
		if (
			! hasEditsForEntityRecord( record.kind, record.name, record.key )
		) {
			forgetRefusal( entity );
		}
	}

	unsay( STYLES_NOTES );
	if ( isUp( NOTES_NOTICE ) ) {
		dispatch( noticesStore ).removeNotice( NOTES_NOTICE );
	}
}

/**
 * Follows the saves of a Save as the stores change: when a new one begins, what each
 * entity's save was refused for, and the notices WordPress raises for it.
 */
function watchSaves() {
	const beingSaved =
		select( coreStore ).__experimentalGetEntitiesBeingSaved?.() ?? [];
	// The editor saves its own entity once more after the Save panel has, and counts
	// as saving from before the panel's saves start: a moment between the two saves
	// of that entity, when nothing else is saving, is still the same Save.
	const editor = select( 'core/editor' );
	const editorSaving = isEditorSaving();
	const isSaving = beingSaved.length > 0 || editorSaving;

	if ( isSaving && ! wasSaving ) {
		// A menu the last Save waited for, whose save a read held back.
		const lateMenu =
			! editorSaving &&
			beingSaved.every(
				( { name, key } ) =>
					name === 'wp_navigation' && menusWaitedFor.has( key )
			);
		if ( continuing === 0 && ! lateMenu && ! lastSaveGoesOn() ) {
			// Over, though nothing was seen to end it: WordPress raises no notice for it.
			endSave();
		}
		if ( saveEnded && ! lateMenu ) {
			// The notices on screen are an earlier save's, however long they stay.
			select( noticesStore )
				.getNotices()
				.forEach( ( notice ) => earlierNotices.add( notice ) );
			replaced.clear();
		}
		if ( continuing === 0 && ! lateMenu ) {
			beginSave();
		}
	}
	wasSaving = isSaving;

	if (
		continuing === 0 &&
		( ( editorSaving &&
			editor.getCurrentPostType?.() !== 'wp_navigation' ) ||
			beingSaved.some( ( { name } ) => name !== 'wp_navigation' ) )
	) {
		personSave = true;
	}
	for ( const { kind, name, key } of beingSaved ) {
		saving.set( `${ kind }/${ name }/${ key }`, { kind, name, key } );
		if ( name === 'wp_navigation' ) {
			menusOfSave.add( key );
		}
	}
	if ( isSaving ) {
		menusHeldBack().forEach( ( menu ) => menusWaitedFor.add( menu ) );
	}
	letGoOfMenus();

	if ( canSaveToTheme( window.patternBuilderSettings ) ) {
		watchChosenVariation();
	}
	reportRefusals();
	replaceCoreNotice();
	placeWhatIsSaid();
}

/**
 * Saves a template to the theme as it stands: with the edits on screen when there are
 * any, and as it is saved on the site when there are none.
 *
 * @param {string} postType `wp_template` or `wp_template_part`.
 * @param {string} id       The template's id.
 * @return {Promise<boolean>} Whether it was saved.
 */
export function saveTemplateToTheme( postType, id ) {
	const { hasEditsForEntityRecord } = select( coreStore );
	const { saveEditedEntityRecord, saveEntityRecord } = dispatch( coreStore );

	// WordPress raises no notice for it.
	return ownSave(
		[ `${ postType }/${ id }` ],
		async () =>
			Boolean(
				hasEditsForEntityRecord( 'postType', postType, id )
					? await saveEditedEntityRecord( 'postType', postType, id )
					: await saveEntityRecord( 'postType', postType, { id } )
			),
		{ nameFiles: true }
	);
}

/**
 * Resets a template to the theme's file the way WordPress's own Reset does: the file's
 * blocks become the template's, marked as coming from the theme, and saving that removes
 * what was stored on the site.
 *
 * @param {Object} record The template or template part.
 * @return {Promise<void>}
 */
export function resetTemplate( record ) {
	// WordPress raises no notice for it.
	return ownSave( [ `${ record.type }/${ record.id }` ], () =>
		resetFromFile( record )
	);
}

/**
 * Makes the theme's file a template's again, and says so.
 *
 * @param {Object} record The template or template part.
 * @return {Promise<void>}
 */
async function resetFromFile( record ) {
	const { createErrorNotice, createSuccessNotice } = dispatch( noticesStore );

	try {
		const config = select( coreStore ).getEntityConfig(
			'postType',
			record.type
		);
		const file = await apiFetch( {
			path: addQueryArgs( `${ config.baseURL }/${ record.id }`, {
				context: 'edit',
				source: record.origin ?? 'theme',
			} ),
		} );

		dispatch( coreStore ).editEntityRecord(
			'postType',
			record.type,
			record.id,
			{
				content: file.content.raw,
				blocks: parse( file.content.raw ),
				source: 'theme',
			},
			{ undoIgnore: true }
		);
		await dispatch( coreStore ).saveEditedEntityRecord(
			'postType',
			record.type,
			record.id,
			{ throwOnError: true }
		);

		createSuccessNotice(
			sprintf(
				/* translators: %s: the template or template part's name. */
				__( '“%s” reset.', 'pattern-builder' ),
				record.title?.raw || record.slug
			),
			{ type: 'snackbar', id: RESET_NOTICE }
		);
	} catch ( error ) {
		createErrorNotice(
			error?.message && error.code !== 'unknown_error'
				? decodeEntities( error.message )
				: __(
						'The template could not be reset. Reload and try again.',
						'pattern-builder'
				  ),
			{ type: 'snackbar' }
		);
	}
}

/**
 * Writes all the site's styles hold into the theme, on the person's word: every save
 * before this one wrote what it changed, and left what was there.
 *
 * @param {number} id The id of the site's Global Styles.
 * @return {Promise<boolean>} Whether it was saved.
 */
export async function saveStylesToTheme( id ) {
	const record = select( coreStore ).getEditedEntityRecord(
		'root',
		STYLES_ENTITY,
		id
	);

	try {
		// WordPress raises no notice for it.
		await ownSave(
			[ `${ STYLES_ENTITY }/${ id }` ],
			async () => {
				savingEverything = true;
				try {
					return await dispatch( coreStore ).saveEntityRecord(
						'root',
						STYLES_ENTITY,
						{
							id,
							settings: record?.settings ?? {},
							styles: record?.styles ?? {},
						},
						{ throwOnError: true }
					);
				} finally {
					savingEverything = false;
				}
			},
			{ nameFiles: true }
		);

		return true;
	} catch ( error ) {
		// A refusal in plain words is said where every refused save of styles is.
		if ( ! refusalMessage( error ) ) {
			dispatch( noticesStore ).createErrorNotice(
				__(
					'The styles could not be saved to the theme. Reload and try again.',
					'pattern-builder'
				),
				{ type: 'snackbar', explicitDismiss: true }
			);
		}

		return false;
	}
}

/**
 * Resets the site's styles as WordPress's own Reset styles does: they are emptied in the
 * editor, and saving that, which the person does with WordPress's Save, is what removes
 * them from the site.
 *
 * @param {number} id The id of the site's Global Styles.
 */
export function resetStyles( id ) {
	dispatch( coreStore ).editEntityRecord( 'root', STYLES_ENTITY, id, {
		settings: {},
		styles: {},
	} );
}

/**
 * Says, of styles that hold something Save to theme would write, that it would, into
 * which file, and the two ways out: Save to theme, and Reset. The server says whether it
 * would; styles whose customizations no file can take are left unremarked.
 *
 * @return {null} Nothing is rendered.
 */
const CustomizedStyles = () => {
	const isSiteEditor =
		window.location.pathname.endsWith( '/site-editor.php' );
	const { id, path, buildsOn } = useSelect(
		( registry ) => {
			if (
				! isSiteEditor ||
				! canSaveToTheme( window.patternBuilderSettings )
			) {
				return {};
			}

			const core = registry( coreStore );
			const stylesId = core.__experimentalGetCurrentGlobalStylesId?.();
			if (
				! stylesId ||
				core.hasEditsForEntityRecord(
					'root',
					STYLES_ENTITY,
					stylesId
				) ||
				core.isSavingEntityRecord( 'root', STYLES_ENTITY, stylesId )
			) {
				return {};
			}

			return {
				id: stylesId,
				...stylesToSave(
					core.getEntityRecord( 'root', STYLES_ENTITY, stylesId ),
					window.patternBuilderSettings
				),
			};
		},
		[ isSiteEditor ]
	);

	useEffect( () => {
		if ( ! id || ! path ) {
			return undefined;
		}

		say(
			STYLES_CUSTOMIZED,
			'info',
			customizedStylesMessage( { path, buildsOn } ),
			[
				{
					label: __( 'Save to theme', 'pattern-builder' ),
					onClick: () => saveStylesToTheme( id ),
				},
				{
					label: __( 'Reset', 'pattern-builder' ),
					onClick: () => resetStyles( id ),
				},
			]
		);

		return () => unsay( STYLES_CUSTOMIZED );
	}, [ id, path, buildsOn ] );

	return null;
};

/**
 * Starts the monitor, and raises one notice on a template or part that has something saved
 * on the site the theme's file doesn't, with the two ways out of that: Save to theme, and
 * Reset, which asks first.
 *
 * @return {Element} The confirmation Reset asks for, or what is said of styles.
 */
export const SaveToThemeMonitor = () => {
	const [ , refresh ] = useState( 0 );
	const [ resetting, setResetting ] = useState( false );
	useEffect( () => {
		installSaveToThemeMonitor();

		const changed = () => refresh( ( count ) => count + 1 );
		window.addEventListener( SETTINGS_CHANGED, changed );

		return () => window.removeEventListener( SETTINGS_CHANGED, changed );
	}, [] );

	const record = useSelect( ( registry ) => {
		const editor = registry( 'core/editor' );
		const postType = editor?.getCurrentPostType?.();
		const id = editor?.getCurrentPostId?.();

		if ( ! TEMPLATE_POST_TYPES.includes( postType ) || ! id ) {
			return undefined;
		}

		return registry( coreStore ).getEntityRecord(
			'postType',
			postType,
			id
		);
	}, [] );

	const active = canSaveToTheme( window.patternBuilderSettings );
	const customized = active && isCustomizedTemplate( record );
	const resettable = customized && canResetTemplate( record );
	const postType = record?.type;
	const id = record?.id;

	useEffect( () => {
		if ( ! customized ) {
			return undefined;
		}

		const actions = [
			{
				label: __( 'Save to theme', 'pattern-builder' ),
				onClick: () => saveTemplateToTheme( postType, id ),
			},
		];
		if ( resettable ) {
			actions.push( {
				label: __( 'Reset', 'pattern-builder' ),
				// It removes what is stored on the site with its revisions, so it asks first.
				onClick: () => setResetting( true ),
			} );
		}

		dispatch( noticesStore ).createInfoNotice(
			customizedMessage( postType ),
			{ id: CUSTOMIZED_NOTICE, isDismissible: false, actions }
		);

		return () => dispatch( noticesStore ).removeNotice( CUSTOMIZED_NOTICE );
	}, [ customized, resettable, postType, id ] );

	if ( ! resetting ) {
		return <CustomizedStyles />;
	}

	return (
		<ConfirmDialog
			isOpen
			// WordPress's own words for the same question, in its own text domain.
			confirmButtonText={ __( 'Reset' ) }
			onCancel={ () => setResetting( false ) }
			onConfirm={ () => {
				setResetting( false );
				resetTemplate( record );
			} }
		>
			{ __( 'Reset to default and clear all customizations?' ) }
		</ConfirmDialog>
	);
};
