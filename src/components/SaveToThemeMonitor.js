/**
 * Says where a template's save went, why one was refused, and that a template has
 * something saved on the site that the theme's file doesn't.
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
import { __, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import { addQueryArgs } from '@wordpress/url';

import {
	DOCUMENT_PARAM,
	EDITOR_FIELD,
	FALLBACK_PARAM,
	FILE_CHANGED,
	FILE_PARAM,
	FOLLOWS_MENU_PARAM,
	MENUS_PARAM,
	OVERWRITE_PARAM,
	PATTERNS_PARAM,
	READ_PARAM,
	TEMPLATE_POST_TYPES,
	WITNESSES_PARAM,
	candidatePatterns,
	canResetTemplate,
	canSaveToTheme,
	customizedMessage,
	isCustomizedTemplate,
	isMenuSaveRequest,
	isTemplateCreateRequest,
	menuOfRequest,
	isTemplateSaveRequest,
	refusalMessage,
	savedToThemeMessage,
	templateOfRequest,
	templatesShowingMenu,
	themeSaveOf,
	witnessesOf,
} from '../utils/saveToTheme';

/**
 * The ids core gives the snackbar of a finished save: the Site Editor's panel, and the
 * editor's own Save.
 */
const CORE_SUCCESS_NOTICES = [ 'site-editor-save-success', 'editor-save' ];

const SAVED_NOTICE = 'pattern-builder/saved-to-theme';
const NOTES_NOTICE = 'pattern-builder/saved-to-theme-notes';
const REFUSED_NOTICE = 'pattern-builder/save-to-theme-refused';
const CUSTOMIZED_NOTICE = 'pattern-builder/template-customized';
const NOT_FOLLOWED_NOTICE = 'pattern-builder/menu-not-written';

/**
 * The event that says `window.patternBuilderSettings` changed after the page was printed.
 */
export const SETTINGS_CHANGED = 'pattern-builder-settings-changed';

/**
 * The saves to the theme no notice has named yet.
 *
 * @type {{path: string, notes: string[]}[]}
 */
let unannounced = [];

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
 * Whether the editor's own notice of a failed save is still to come, and is to be taken
 * down because the reason is already on screen.
 */
let coreFailureExpected = false;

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
 * Shows the notes of the saves just announced, or clears the last ones.
 *
 * @param {{path: string, notes: string[]}[]} saves The saves a notice just named.
 */
function showNotes( saves ) {
	const notes = [ ...new Set( saves.flatMap( ( save ) => save.notes ) ) ];

	if ( notes.length ) {
		dispatch( noticesStore ).createWarningNotice( notes.join( ' ' ), {
			id: NOTES_NOTICE,
		} );
	} else {
		dispatch( noticesStore ).removeNotice( NOTES_NOTICE );
	}
}

/**
 * Names the saves to the theme in a snackbar of the plugin's own, for a save WordPress
 * raises no notice for.
 */
export function announceSaves() {
	const saves = unannounced;
	unannounced = [];
	saveEnded = true;

	const message = savedToThemeMessage( saves.map( ( save ) => save.path ) );
	if ( message ) {
		dispatch( noticesStore ).createSuccessNotice( message, {
			id: SAVED_NOTICE,
			type: 'snackbar',
		} );
		showNotes( saves );
	}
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
				CORE_SUCCESS_NOTICES.includes( candidate.id ) &&
				candidate.status === 'success' &&
				! earlierNotices.has( candidate )
		);
	if ( ! notice ) {
		return;
	}
	if ( ! seenNotices.has( notice ) ) {
		seenNotices.add( notice );
		saveEnded = true;
	}
	if ( unannounced.length === 0 ) {
		return;
	}

	const earlier = replaced.get( notice.id );
	const isOurs = earlier?.message === notice.content;
	const onlyTemplates = [ ...saving.values() ].every( ( { name } ) =>
		TEMPLATE_POST_TYPES.includes( name )
	);
	let base = '';
	if ( isOurs ) {
		base = earlier.base;
	} else if ( ! onlyTemplates ) {
		base = notice.content;
	}
	const saves = [ ...( isOurs ? earlier.saves : [] ), ...unannounced ];
	const message = savedToThemeMessage(
		saves.map( ( save ) => save.path ),
		base
	);
	unannounced = [];
	replaced.set( notice.id, { base, message, saves } );

	dispatch( noticesStore ).createSuccessNotice( message, {
		id: notice.id,
		type: 'snackbar',
		actions: base ? notice.actions : [],
	} );
	showNotes( saves );
}

/**
 * Shows the server's reason when a template's save was refused, and takes down the
 * editor's notice that says only that saving failed.
 */
function reportRefusals() {
	const { getLastEntitySaveError, isSavingEntityRecord } =
		select( coreStore );

	for ( const { kind, name, key } of saving.values() ) {
		if (
			! TEMPLATE_POST_TYPES.includes( name ) ||
			following.has( `${ name }/${ key }` ) ||
			isSavingEntityRecord( kind, name, key )
		) {
			continue;
		}

		const error = getLastEntitySaveError( kind, name, key );
		if ( ! error || reported.has( error ) ) {
			continue;
		}
		reported.add( error );

		const message = refusalMessage( error );
		if ( message ) {
			coreFailureExpected = true;
			dispatch( noticesStore ).createErrorNotice( message, {
				// One notice for each file, so each can be saved anyway by itself.
				id:
					error.code === FILE_CHANGED
						? `${ REFUSED_NOTICE }/${ name }/${ key }`
						: REFUSED_NOTICE,
				// The files named changed under the editor. What is on screen is the
				// person's to keep over those files as they are now, if they say so, now
				// that they have been told; a file that changes again is refused again.
				actions:
					error.code === FILE_CHANGED
						? [
								{
									label: __(
										'Save anyway',
										'pattern-builder'
									),
									onClick: () => {
										overwriteNext.set(
											`${ name }/${ key }`,
											error.data?.marks ?? {}
										);
										dispatch(
											coreStore
										).saveEditedEntityRecord(
											kind,
											name,
											key
										);
									},
								},
						  ]
						: [],
			} );
		}
	}

	if ( ! coreFailureExpected ) {
		return;
	}

	// WordPress's own words, in its own text domain, to find its notice by.
	const savingFailed = __( 'Saving failed.' );
	const coreFailure = select( noticesStore )
		.getNotices()
		.find(
			( notice ) =>
				notice.status === 'error' &&
				( notice.id === 'editor-save' ||
					notice.content === savingFailed )
		);

	if ( coreFailure ) {
		coreFailureExpected = false;
		saveEnded = true;
		dispatch( noticesStore ).removeNotice( coreFailure.id );
	}
}

/**
 * How long a template's save waits for the menus saved with it.
 */
const MENU_WAIT = 20000;

/**
 * Resolves once the menus saved with a template are saved, and fails the template's save
 * when one of them was not.
 *
 * A menu named by a Navigation block is written into the template's file, from the menu as
 * the site holds it. One Save sends the template and the menu at the same moment, and a
 * template that arrived first, or went on after a menu that failed, would be written with
 * the menu as it was before.
 *
 * @return {Promise<void>} Settles when the menus are saved.
 */
function menusSaved() {
	const waited = new Map();
	const savingMenus = () =>
		(
			select( coreStore ).__experimentalGetEntitiesBeingSaved?.() ?? []
		).filter( ( { name } ) => name === 'wp_navigation' );
	const refusal = ( message ) => ( {
		code: 'pattern_builder_menu_not_saved',
		message,
		data: { status: 409 },
	} );

	return new Promise( ( resolve, reject ) => {
		const started = Date.now();
		const check = () => {
			const menus = savingMenus();
			menus.forEach( ( menu ) => waited.set( menu.key, menu ) );

			if ( menus.length && Date.now() - started > MENU_WAIT ) {
				reject(
					refusal(
						__(
							'The template was not saved, because a menu saved with it had not finished saving, and its file would have been written with the menu as it was. Save again.',
							'pattern-builder'
						)
					)
				);
			} else if ( menus.length ) {
				setTimeout( check, 50 );
			} else if (
				[ ...waited.values() ].some( ( { kind, name, key } ) =>
					select( coreStore ).getLastEntitySaveError(
						kind,
						name,
						key
					)
				)
			) {
				reject(
					refusal(
						__(
							'The template was not saved, because a menu saved with it could not be saved, and its file would have been written with the menu as it was. Save again.',
							'pattern-builder'
						)
					)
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

		const editor = select( 'core/editor' );
		const postType = editor?.getCurrentPostType?.();
		const root = { postType, id: editor?.getCurrentPostId?.() };
		// A template part's blocks are a list of the part's own, which the template's
		// tree does not hold: each block is asked for the blocks inside it.
		const inside = ( clientId ) =>
			(
				select( 'core/block-editor' )?.getBlocks?.( clientId ) ?? []
			).map( ( block ) => ( {
				...block,
				innerBlocks: inside( block.clientId ),
			} ) );
		const blocks = inside();
		const theme = core.getCurrentTheme?.()?.stylesheet ?? '';
		let saved = false;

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
					await dispatch( coreStore ).saveEntityRecord(
						'postType',
						owner.postType,
						{
							id: owner.id,
							content: serialize( owner.blocks ),
							[ FOLLOWS_MENU_PARAM ]: true,
						},
						{ throwOnError: true }
					);
					saved = true;
				} catch ( error ) {
					// Said here, as what it is: nobody's Save failed.
					reported.add( error );
					const message = refusalMessage( error );
					if ( message ) {
						dispatch( noticesStore ).createWarningNotice( message, {
							id: NOT_FOLLOWED_NOTICE,
						} );
					}
				}
				following.delete( key );
			}
		}

		if ( saved ) {
			announceSaves();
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

	apiFetch.use( ( options, next ) => {
		// With the switch off this is WordPress's own editor, and nothing here takes part.
		if ( ! isSwitchOn() ) {
			return next( options );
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

			return next( options ).then( ( body ) => {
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
			} );
		}

		if ( ! isTemplateSaveRequest( options ) ) {
			return next( options );
		}

		const template = templateOfRequest( options );
		if ( template ) {
			templateSaveSent.set(
				`${ template.postType }/${ template.id }`,
				Date.now()
			);
		}

		return menusSaved()
			.then( () => withEvidence( options ) )
			.then( ( evidenced ) => next( evidenced ) )
			.then( async ( body ) => {
				dropPreloadedLists();

				const save = themeSaveOf( body );
				if ( save?.patterns.length ) {
					await patternsReadAgain( save.patterns );
				}
				if ( save ) {
					unannounced.push( save );

					// WordPress says a new template was created, in a snackbar with no name
					// to find it by, so where it went is said beside it.
					if ( isTemplateCreateRequest( options ) ) {
						setTimeout( announceSaves );
					}
				}

				return body;
			} );
	} );

	subscribe( () => {
		if ( ! isSwitchOn() ) {
			return;
		}

		const beingSaved =
			select( coreStore ).__experimentalGetEntitiesBeingSaved?.() ?? [];

		if ( beingSaved.length && ! wasSaving && saveEnded ) {
			saveEnded = false;
			// A new save: what the last one was refused for no longer stands, and the
			// notice it ended with is not this one's.
			saving.clear();
			select( noticesStore )
				.getNotices()
				.forEach( ( notice ) => earlierNotices.add( notice ) );
			replaced.clear();
			coreFailureExpected = false;
			if (
				select( noticesStore )
					.getNotices()
					.some( ( notice ) => notice.id === REFUSED_NOTICE )
			) {
				dispatch( noticesStore ).removeNotice( REFUSED_NOTICE );
			}
		}
		wasSaving = beingSaved.length > 0;

		for ( const { kind, name, key } of beingSaved ) {
			saving.set( `${ kind }/${ name }/${ key }`, { kind, name, key } );

			// What this file's last save was refused for no longer stands; another
			// file's refusal does, until that file is saved again.
			const refusal = `${ REFUSED_NOTICE }/${ name }/${ key }`;
			if (
				select( noticesStore )
					.getNotices()
					.some( ( notice ) => notice.id === refusal )
			) {
				dispatch( noticesStore ).removeNotice( refusal );
			}
		}

		reportRefusals();
		replaceCoreNotice();
	} );
}

/**
 * Saves a template to the theme as it stands: with the edits on screen when there are
 * any, and as it is saved on the site when there are none.
 *
 * @param {string} postType `wp_template` or `wp_template_part`.
 * @param {string} id       The template's id.
 * @return {Promise<boolean>} Whether it was saved.
 */
export async function saveTemplateToTheme( postType, id ) {
	const { hasEditsForEntityRecord } = select( coreStore );
	const { saveEditedEntityRecord, saveEntityRecord } = dispatch( coreStore );

	const saved = hasEditsForEntityRecord( 'postType', postType, id )
		? await saveEditedEntityRecord( 'postType', postType, id )
		: await saveEntityRecord( 'postType', postType, { id } );

	announceSaves();

	return Boolean( saved );
}

/**
 * Resets a template to the theme's file the way WordPress's own Reset does: the file's
 * blocks become the template's, marked as coming from the theme, and saving that removes
 * what was stored on the site.
 *
 * @param {Object} record The template or template part.
 * @return {Promise<void>}
 */
export async function resetTemplate( record ) {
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
			{ type: 'snackbar', id: SAVED_NOTICE }
		);
	} catch ( error ) {
		createErrorNotice(
			error?.message && error.code !== 'unknown_error'
				? error.message
				: __(
						'The template could not be reset. Reload and try again.',
						'pattern-builder'
				  ),
			{ type: 'snackbar' }
		);
	}
}

/**
 * Raises one notice on a template or part that has something saved on the site the
 * theme's file doesn't, with the two ways out of that: Save to theme, and Reset, which
 * asks first.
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
		return null;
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
