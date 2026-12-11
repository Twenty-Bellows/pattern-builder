/**
 * Asking where a pattern is used before deleting it.
 */

import { addQueryArgs } from '@wordpress/url';

/**
 * The error code a delete answers with when the pattern is in use and the request did not
 * say so.
 */
export const PATTERN_IN_USE = 'pattern_builder_pattern_in_use';

/**
 * The request that answers where a pattern is placed.
 *
 * @param {string}        postType 'pb_pattern' or 'wp_block'.
 * @param {string|number} id       The pattern's namespaced name, or its post ID.
 * @return {string} A REST path.
 */
export function instancesPath( postType, id ) {
	return addQueryArgs( '/pattern-builder/v1/instances', {
		type: postType === 'pb_pattern' ? 'theme' : 'user',
		id: String( id ),
	} );
}

/**
 * Whether an answer names anywhere the pattern is placed.
 *
 * @param {Object} instances `{ files, plugins, posts, postTotal }`.
 * @return {boolean} Whether there is anything to ask about.
 */
export function hasInstances( instances ) {
	return (
		( instances?.files?.length ?? 0 ) +
			( instances?.plugins?.length ?? 0 ) +
			( instances?.postTotal ?? 0 ) >
		0
	);
}

/**
 * The instances a refused delete carries, for a pattern that came into use between the
 * question and the delete.
 *
 * @param {Object} error What the delete rejected with.
 * @return {Object|null} The instances, or null for any other failure.
 */
export function instancesFromError( error ) {
	return error?.code === PATTERN_IN_USE
		? error.data?.instances ?? null
		: null;
}

/**
 * A list key for a theme file that places the pattern. The path alone will not do: it is
 * relative to its theme, and a child theme and its parent can each hold a file at the same
 * one. A parent theme's file says which theme it is in.
 *
 * @param {Object} place `{ kind, file }`, with `theme` for a parent theme's file.
 * @return {string} A key no other file in the answer has.
 */
export function fileKey( place ) {
	return `${ place.theme ?? '' }:${ place.file }`;
}

/**
 * What to call a theme file that places the pattern: its path, under its theme's name when
 * it is the parent theme's.
 *
 * @param {Object} place `{ kind, file }`, with `theme` for a parent theme's file.
 * @return {string} What to show.
 */
export function describeFile( place ) {
	return place.theme ? `${ place.theme }/${ place.file }` : place.file;
}
