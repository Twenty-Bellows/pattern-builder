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
import {
	confirmOverridesOnce,
	hasOverrideConfirmation,
} from './overrideConfirmation';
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
 * How long an answer stands for the server's refusal of the same save, in milliseconds.
 */
const ANSWER_STANDS_FOR = 5000;

/**
 * The last answer given, and what it was an answer about.
 *
 * @type {?{key: string, goAhead: boolean, at: number}}
 */
let lastAnswer = null;

/**
 * What a question is about: the names that would go.
 *
 * @param {Object} what `{ removed }`.
 * @return {string} A key two questions about the same change share.
 */
const keyOf = ( what ) => ( what.removed || [] ).join( '\u0000' );

/**
 * Answers the question a save is waiting on.
 *
 * @param {boolean} goAhead Whether to save.
 */
export function answerOverrideQuestion( goAhead ) {
	const { pending } = question;

	if ( ! pending ) {
		return;
	}

	lastAnswer = { key: pending.key, goAhead, at: Date.now() };
	question.pending = null;
	announce();
	pending.resolve( goAhead );
}

/**
 * Asks whether to save, and waits for the answer.
 *
 * One save can be asked about from both sides: before it is sent, and again when the
 * server refuses it, by a way of saving that did not wait for the first. So a question
 * about the same change that is still open is joined rather than asked again, and the
 * refusal of a save takes the answer the person has just given for it.
 *
 * @param {Object}  what            `{ removed, added, places }`.
 * @param {Object}  options
 * @param {boolean} options.refused Whether this is the server's refusal of a save.
 * @return {Promise<boolean>} Whether to save.
 */
export function askAboutOverrides( what, { refused = false } = {} ) {
	const key = keyOf( what );

	if ( question.pending?.key === key ) {
		return question.pending.promise;
	}

	if (
		refused &&
		lastAnswer?.key === key &&
		Date.now() - lastAnswer.at < ANSWER_STANDS_FOR
	) {
		return Promise.resolve( lastAnswer.goAhead );
	}

	// A question about another change stands for a save that has been overtaken.
	question.pending?.resolve( false );

	let resolve;
	const promise = new Promise( ( settle ) => {
		resolve = settle;
	} );

	question.pending = { ...what, key, promise, resolve };
	announce();

	return promise;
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
export function withoutFailureNotice() {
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
		typeof edits?.content !== 'string' ||
		// Asked already, when the server refused the save this one repeats.
		hasOverrideConfirmation()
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

	if ( await askAboutOverrides( { removed, added, places } ) ) {
		// The server asks the same of a theme pattern's save, and is told it was answered.
		if ( postType === THEME_PATTERN ) {
			confirmOverridesOnce();
		}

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

/**
 * The code the server refuses a theme pattern's save with when the change would take a
 * name away from places that fill it and the request did not say it was confirmed.
 */
export const OVERRIDES_IN_USE = 'pattern_builder_overrides_in_use';
