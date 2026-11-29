/**
 * Asking before a save takes a name away from the places that fill it.
 *
 * An instance of a synced pattern stores what was changed in it under the name of the
 * block. A save that turns a block's overrides off, or renames it, leaves every such place
 * showing the pattern's own content again, with nothing anywhere to say so.
 */

import apiFetch from '@wordpress/api-fetch';
import { parse } from '@wordpress/blocks';
import { store as coreStore } from '@wordpress/core-data';
import { dispatch, select, subscribe } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { addFilter } from '@wordpress/hooks';
import { store as noticesStore } from '@wordpress/notices';
import { addQueryArgs } from '@wordpress/url';

import { overrideChanges } from './overrides';
import { PATTERN_POST_TYPES, THEME_PATTERN } from './patternSettings';

/**
 * The id core's editor gives the notice it raises when a save does not happen.
 */
const SAVE_NOTICE = 'editor-save';

/**
 * The question waiting on an answer, and whoever is showing it.
 *
 * @type {{pending: ?Object, listeners: Set<Function>}}
 */
const question = { pending: null, listeners: new Set() };

/**
 * Tells whoever shows the question that it changed.
 */
function announce() {
	question.listeners.forEach( ( listener ) => listener( question.pending ) );
}

/**
 * Listens for the question a save is waiting on.
 *
 * @param {Function} listener Called with the question, or null once it is answered.
 * @return {Function} Stops listening.
 */
export function onOverrideQuestion( listener ) {
	question.listeners.add( listener );
	listener( question.pending );

	return () => question.listeners.delete( listener );
}

/**
 * Answers the question a save is waiting on.
 *
 * @param {boolean} goAhead Whether to save.
 */
export function answerOverrideQuestion( goAhead ) {
	const { pending } = question;

	question.pending = null;
	announce();
	pending?.resolve( goAhead );
}

/**
 * Asks whether to save, and waits for the answer.
 *
 * @param {Object} what `{ removed, added, places }`.
 * @return {Promise<boolean>} Whether to save.
 */
function ask( what ) {
	return new Promise( ( resolve ) => {
		question.pending = { ...what, resolve };
		announce();
	} );
}

/**
 * The request that answers which places fill some of a pattern's override names.
 *
 * @param {string}        postType 'pb_pattern' or 'wp_block'.
 * @param {string|number} id       The pattern's namespaced name, or its post ID.
 * @param {string[]}      names    The names to ask about.
 * @return {string} A REST path.
 */
export function filledOverridesPath( postType, id, names ) {
	return addQueryArgs( '/pattern-builder/v1/filled-overrides', {
		type: postType === THEME_PATTERN ? 'theme' : 'user',
		id: String( id ),
		names,
	} );
}

/**
 * Keeps the editor from reporting a save the person called off as one that failed.
 *
 * The editor raises its notice in the same turn the save is refused, so the notice is
 * taken down as it goes up rather than a moment later. An earlier save's notice has the
 * same id and says it worked; only the one that says this save failed is taken down.
 */
function withoutFailureNotice() {
	const stop = subscribe( () => {
		const raised = select( noticesStore )
			.getNotices()
			.some(
				( notice ) =>
					notice.id === SAVE_NOTICE && notice.status === 'error'
			);

		if ( raised ) {
			stop();
			dispatch( noticesStore ).removeNotice( SAVE_NOTICE );
		}
	}, noticesStore );

	setTimeout( stop, 1000 );
}

/**
 * Whether the person has agreed to the save that is about to be sent.
 *
 * The server refuses to store a theme pattern whose change takes a name away from places
 * that fill it, whoever asks and by whatever path, unless the request says the person was
 * shown those places. This is that word, good for one request.
 */
let confirmed = false;

/**
 * Takes the person's agreement for the request about to be sent, if they gave it.
 *
 * @return {boolean} Whether the request may say the change was confirmed.
 */
export function takeOverrideConfirmation() {
	const was = confirmed;

	confirmed = false;

	return was;
}

/**
 * Holds a pattern's save until the person has said whether to go ahead, when it would take
 * a name away from places that fill it.
 *
 * @param {Object} edits   What is about to be saved.
 * @param {Object} options The save's options.
 * @return {Promise<Object>} The edits, unchanged.
 */
export async function guardOverrideChanges( edits, options ) {
	const postType = select( editorStore ).getCurrentPostType();

	if (
		options?.isAutosave ||
		options?.isPreview ||
		! PATTERN_POST_TYPES.includes( postType ) ||
		typeof edits?.content !== 'string'
	) {
		return edits;
	}

	const id = select( editorStore ).getCurrentPostId();
	const saved = select( coreStore ).getEntityRecord(
		'postType',
		postType,
		id
	)?.content?.raw;

	if ( typeof saved !== 'string' ) {
		return edits;
	}

	const { removed, added } = overrideChanges(
		parse( saved ),
		parse( edits.content )
	);

	if ( removed.length === 0 ) {
		return edits;
	}

	let places = [];

	try {
		places =
			(
				await apiFetch( {
					path: filledOverridesPath( postType, id, removed ),
				} )
			)?.places || [];
	} catch {
		// Not being able to ask is no reason to refuse the save.
		return edits;
	}

	if ( places.length === 0 ) {
		return edits;
	}

	if ( await ask( { removed, added, places } ) ) {
		confirmed = postType === THEME_PATTERN;
		// For the request this save sends, and no later one.
		setTimeout( () => {
			confirmed = false;
		}, 2000 );

		return edits;
	}

	withoutFailureNotice();

	throw new Error( 'pattern-builder: save cancelled' );
}

/**
 * Has the editor ask before a pattern's save changes what its instances fill.
 */
export function registerOverrideChangeGuard() {
	addFilter(
		'editor.preSavePost',
		'pattern-builder/override-changes',
		guardOverrideChanges
	);
}
