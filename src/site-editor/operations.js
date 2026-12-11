/**
 * What the actions of the Site Editor's Patterns list ask of the server, and
 * what they tell the person afterwards. Every request is one the plugin's own
 * screen already makes.
 */

import apiFetch from '@wordpress/api-fetch';
import { dispatch, select } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { store as noticesStore } from '@wordpress/notices';
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

import { warnOfWhatWasRemoved } from '../utils/createThemePattern';
import { announceThemeStylesChanged } from '../utils/saveToTheme';
import { instancesPath } from '../utils/patternDeletion';
import {
	conversionOf,
	countMovedPlaces,
	discardUnsavedEdits,
	findUnsavedReferences,
	syncEditorAfterConversion,
	withUnsavedPlaces,
} from '../utils/patternConversion';
import { announceConversion } from '../utils/conversionBroadcast';

const PATTERNS = '/pattern-builder/v1/patterns';
const snackbar = { type: 'snackbar' };

/**
 * Has the list read its patterns again: the registered ones, and the lists of
 * site and theme patterns it has asked for. Nothing else the editor holds is
 * re-read.
 *
 * @return {void}
 */
export function refreshPatterns() {
	const { invalidateResolution, invalidateResolutionForStoreSelector } =
		dispatch( coreStore );
	const lists = [];

	// An EquivalentKeyMap: it can be walked with forEach and nothing else.
	select( coreStore )
		.getCachedResolvers?.()
		?.getEntityRecords?.forEach( ( state, args ) => {
			if (
				args?.[ 0 ] === 'postType' &&
				[ 'wp_block', 'pb_pattern' ].includes( args[ 1 ] )
			) {
				lists.push( args );
			}
		} );

	invalidateResolutionForStoreSelector( 'getBlockPatterns' );
	lists.forEach( ( args ) =>
		invalidateResolution( 'getEntityRecords', args )
	);
}

/**
 * Says an action worked.
 *
 * @param {string} message What happened.
 * @return {void}
 */
export function notifySuccess( message ) {
	dispatch( noticesStore ).createSuccessNotice( message, snackbar );
}

/**
 * Says what a write into the theme could not take with it: what the server
 * took out of the blocks because it belonged to this site, and the categories
 * that stayed behind.
 *
 * @param {Object} result What the server answered.
 * @return {void}
 */
export function warnOfWhatStayedBehind( result ) {
	warnOfWhatWasRemoved( result, snackbar );

	if ( ( result?.categoriesLeft ?? [] ).length ) {
		dispatch( noticesStore ).createWarningNotice(
			sprintf(
				/* translators: %s: comma-separated pattern category names. */
				__(
					'A theme pattern can’t be filed under these categories, which are still the plugin’s: %s',
					'pattern-builder'
				),
				result.categoriesLeft.join( ', ' )
			),
			{ ...snackbar, id: 'pattern-builder-categories-left' }
		);
	}
}

/**
 * Says an action failed, in the server's words where it gave any.
 *
 * @param {Object} error    What the request rejected with.
 * @param {string} fallback What to say otherwise.
 * @return {void}
 */
export function notifyError( error, fallback ) {
	dispatch( noticesStore ).createErrorNotice(
		error?.message && error.code !== 'unknown_error'
			? error.message
			: fallback,
		snackbar
	);
}

/**
 * Changes a theme pattern's title, and nothing else about it.
 *
 * @param {Object} pattern A theme pattern, from `getThemePattern()`.
 * @param {string} title   The new title.
 * @return {Promise<Object>} The pattern as saved.
 */
export async function renamePattern( pattern, title ) {
	const saved = await apiFetch( {
		path: `${ PATTERNS }/${ pattern.id }`,
		method: 'PUT',
		data: { title },
	} );

	refreshPatterns();
	notifySuccess( __( 'Name updated', 'pattern-builder' ) );

	return saved;
}

/**
 * The title WordPress gives a duplicate before anyone changes it.
 *
 * @param {string} title The original's title.
 * @return {string} The duplicate's.
 */
export function duplicateTitle( title ) {
	/* translators: %s: Existing pattern title */
	return sprintf( _x( '%s (Copy)', 'pattern', 'pattern-builder' ), title );
}

/**
 * Duplicates a theme pattern into another theme pattern.
 *
 * @param {Object} pattern A theme pattern.
 * @param {string} title   The duplicate's title.
 * @return {Promise<Object>} The duplicate.
 */
export async function duplicatePattern( pattern, title ) {
	const created = await apiFetch( {
		path: PATTERNS,
		method: 'POST',
		data: { duplicateOf: pattern.id, title },
	} );

	refreshPatterns();
	notifySuccess(
		sprintf(
			/* translators: %s: The new pattern's title e.g. 'Call to action (copy)'. */
			_x( '"%s" duplicated.', 'pattern', 'pattern-builder' ),
			title
		)
	);

	return created;
}

/**
 * Where a theme pattern is placed, or why it cannot be deleted at all.
 *
 * @param {Object} pattern A theme pattern.
 * @return {Promise<Object>} `{ files, plugins, posts, postTotal }`.
 */
export function getInstances( pattern ) {
	return apiFetch( { path: instancesPath( 'pb_pattern', pattern.id ) } );
}

/**
 * Deletes a theme pattern's file.
 *
 * @param {Object}  pattern   A theme pattern.
 * @param {boolean} confirmed Whether the person was shown where it is used.
 * @return {Promise<void>}
 */
export async function deletePattern( pattern, confirmed ) {
	await apiFetch( {
		path: addQueryArgs( `${ PATTERNS }/${ pattern.id }`, {
			force: true,
			...( confirmed ? { confirmed: true } : {} ),
		} ),
		method: 'DELETE',
	} );

	refreshPatterns();
	notifySuccess(
		sprintf(
			/* translators: %s: The pattern's title. */
			__( '"%s" deleted.', 'pattern-builder' ),
			pattern.title
		)
	);
}

/**
 * What moving a pattern between the theme and the site would touch: what the
 * server finds stored, and what the editor holds unsaved.
 *
 * @param {string}        type `theme` or `user`: what the pattern is now.
 * @param {string|number} id   Its slug, or its post ID.
 * @return {Promise<Object>} `{ blockers, files, posts, postTotal, unsaved }`.
 */
export async function getConversionPreview( type, id ) {
	const found = await apiFetch( {
		path: addQueryArgs( '/pattern-builder/v1/conversion', {
			type,
			id: String( id ),
		} ),
	} );

	return withUnsavedPlaces(
		found,
		findUnsavedReferences( { id, name: String( id ), source: type } ),
		type === 'user'
	);
}

/**
 * Whether a preview holds anything to show before going ahead.
 *
 * @param {Object} preview What `getConversionPreview()` answered.
 * @return {boolean} Whether the pattern is in use or cannot be moved.
 */
export function previewNeedsAsking( preview ) {
	return (
		preview.blockers.length +
			preview.files.length +
			preview.postTotal +
			( preview.unsaved?.length ?? 0 ) >
		0
	);
}

/**
 * The presets a pattern uses that the theme does not define.
 *
 * @param {string}        type `user` or `plugin`.
 * @param {string|number} id   A post ID, or a registered name.
 * @return {Promise<Object>} `{ addable, unknown }`.
 */
export function getThemeTokens( type, id ) {
	return apiFetch( {
		path: addQueryArgs( '/pattern-builder/v1/theme-tokens', {
			type,
			id: String( id ),
		} ),
	} );
}

/**
 * Writes into the theme the presets a pattern uses that it can be given.
 *
 * @param {string}        type `user` or `plugin`.
 * @param {string|number} id   A post ID, or a registered name.
 * @return {Promise<Object>} `{ added }`.
 */
export function addThemeTokens( type, id ) {
	return apiFetch( {
		path: '/pattern-builder/v1/theme-tokens',
		method: 'POST',
		data: { type, id: String( id ) },
	} ).then( ( result ) => {
		// theme.json has changed under the editor's copy of the theme's styles.
		announceThemeStylesChanged();

		return result;
	} );
}

const TOKEN_NAMES = {
	color: ( count ) =>
		/* translators: %d: how many colors. */
		_n( '%d color', '%d colors', count, 'pattern-builder' ),
	gradient: ( count ) =>
		/* translators: %d: how many gradients. */
		_n( '%d gradient', '%d gradients', count, 'pattern-builder' ),
	spacing: ( count ) =>
		/* translators: %d: how many spacing sizes. */
		_n( '%d spacing size', '%d spacing sizes', count, 'pattern-builder' ),
	fontSize: ( count ) =>
		/* translators: %d: how many font sizes. */
		_n( '%d font size', '%d font sizes', count, 'pattern-builder' ),
	fontFamily: ( count ) =>
		/* translators: %d: how many font families. */
		_n( '%d font family', '%d font families', count, 'pattern-builder' ),
};

/**
 * Counts a list of presets by what they are: "2 colors and 1 font size".
 *
 * @param {Object[]} tokens Presets, each with a `type`.
 * @return {string} The count, in words.
 */
export function countTokens( tokens ) {
	const parts = Object.keys( TOKEN_NAMES )
		.map( ( type ) => [
			type,
			tokens.filter( ( token ) => token.type === type ).length,
		] )
		.filter( ( [ , count ] ) => count > 0 )
		.map( ( [ type, count ] ) =>
			sprintf( TOKEN_NAMES[ type ]( count ), count )
		);

	if ( parts.length < 2 ) {
		return parts.join( '' );
	}

	return sprintf(
		/* translators: 1: a list such as "2 colors, 1 gradient", 2: its last item, such as "1 font size". */
		__( '%1$s and %2$s', 'pattern-builder' ),
		parts.slice( 0, -1 ).join( ', ' ),
		parts[ parts.length - 1 ]
	);
}

/**
 * Brings this editor's own copies and the other tabs' up to date, and reports a
 * move.
 *
 * @param {Object} from      The pattern before: `{ id, name, source }`.
 * @param {Object} converted What the conversion answered.
 * @param {string} message   What to say when nothing else had to change.
 * @return {void}
 */
function finishMove( from, converted, message ) {
	const conversion = conversionOf( from, converted );
	const unsaved = syncEditorAfterConversion( conversion );
	discardUnsavedEdits( conversion.previous );
	announceConversion( conversion );

	const moved = countMovedPlaces( converted, unsaved );

	notifySuccess(
		moved > 0
			? sprintf(
					/* translators: 1: what happened, e.g. “Hero” moved to the theme. 2: how many places were updated. */
					_n(
						'%1$s %2$d place that used it now points at it there.',
						'%1$s %2$d places that used it now point at it there.',
						moved,
						'pattern-builder'
					),
					message,
					moved
			  )
			: message
	);
	warnOfWhatStayedBehind( converted );
}

/**
 * Moves a theme pattern into the site's database.
 *
 * @param {Object} pattern A theme pattern.
 * @return {Promise<Object>} The site pattern it became.
 */
export async function movePatternToSite( pattern ) {
	const converted = await apiFetch( {
		path: `${ PATTERNS }/${ pattern.id }`,
		method: 'PUT',
		data: { source: 'user' },
	} );

	finishMove(
		pattern,
		converted,
		sprintf(
			/* translators: %s: The pattern's title. */
			__( '"%s" moved to the site.', 'pattern-builder' ),
			pattern.title
		)
	);

	return converted;
}

/**
 * Moves a site pattern into the theme, first adding to the theme the presets
 * it uses and the theme lacks when asked to.
 *
 * @param {Object}  pattern           A site pattern: `{ id, title }`.
 * @param {Object}  options
 * @param {boolean} options.addTokens Whether to add those presets.
 * @return {Promise<Object>} The theme pattern it became.
 */
export async function movePatternToTheme(
	pattern,
	{ addTokens = false } = {}
) {
	if ( addTokens ) {
		await addThemeTokens( 'user', pattern.id );
	}

	const converted = await apiFetch( {
		path: PATTERNS,
		method: 'POST',
		data: { fromWpBlock: pattern.id },
	} );

	finishMove(
		{ id: pattern.id, source: 'user' },
		converted,
		sprintf(
			/* translators: %s: The pattern's title. */
			__( '"%s" moved to the theme.', 'pattern-builder' ),
			pattern.title
		)
	);

	return converted;
}

/**
 * Copies a plugin's pattern into the theme, with the patterns it places.
 *
 * @param {Object}  pattern           A plugin's pattern: `{ name, title }`.
 * @param {Object}  options
 * @param {boolean} options.addTokens Whether to add the presets the theme lacks.
 * @return {Promise<Object>} The copy.
 */
export async function copyPatternToTheme(
	pattern,
	{ addTokens = false } = {}
) {
	if ( addTokens ) {
		await addThemeTokens( 'plugin', pattern.name );
	}

	const created = await apiFetch( {
		path: PATTERNS,
		method: 'POST',
		data: { fromPlugin: pattern.name },
	} );
	const brought = ( created.copied || [] ).length;

	refreshPatterns();

	if ( ! created.created ) {
		notifySuccess( __( 'Already in your theme.', 'pattern-builder' ) );
	} else {
		notifySuccess(
			brought > 1
				? sprintf(
						/* translators: %d: how many patterns were written besides the copy. */
						__(
							'Copied into your theme, with the %d patterns it uses.',
							'pattern-builder'
						),
						brought - 1
				  )
				: __( 'Copied into your theme.', 'pattern-builder' )
		);
	}

	warnOfWhatStayedBehind( created );

	if ( ( created.unresolved || [] ).length ) {
		notifyError( {
			message: sprintf(
				/* translators: %s: comma-separated pattern names. */
				__(
					'The copy places patterns nothing on this site registers, so they render as nothing: %s',
					'pattern-builder'
				),
				created.unresolved.join( ', ' )
			),
		} );
	}

	return created;
}
