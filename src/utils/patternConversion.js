/**
 * What the editor has to catch up on after a pattern is converted between theme and user.
 */

import { dispatch, select } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { createBlock } from '@wordpress/blocks';

import {
	markupReferences,
	repointBlocks,
	repointMarkup,
} from './repointBlocks';

/**
 * @typedef {Object} Conversion A conversion, as the converting editor tells the others.
 * @property {Object}   previous The pattern as it was: `{ id, name, source }`.
 * @property {Object}   pattern  The pattern now: `{ id, name, source, synced }`.
 * @property {Object[]} posts    The rows the server rewrote: `{ id, postType }`.
 */

/**
 * A conversion the server answered, in the shape the editors pass around.
 *
 * @param {Object} previous  The pattern as it was: `{ id, name, source }`.
 * @param {Object} converted What the conversion answered.
 * @return {Conversion} The conversion.
 */
export function conversionOf( previous, converted ) {
	return {
		previous: {
			id: previous.id,
			name: previous.name ?? previous.id,
			source: previous.source,
		},
		pattern: {
			id: converted.id,
			name: converted.name,
			source: converted.source,
			synced: !! converted.synced,
		},
		posts: ( converted.repointed?.posts ?? [] ).map( ( post ) => ( {
			id: post.id,
			postType: post.postType,
		} ) ),
	};
}

/**
 * How many places a conversion moved: the files and rows the server rewrote, and the
 * records whose unsaved changes this editor repointed.
 *
 * @param {Object}   converted What the conversion answered.
 * @param {Object[]} unsaved   What syncEditorAfterConversion() repointed.
 * @return {number} How many.
 */
export function countMovedPlaces( converted, unsaved = [] ) {
	// A row the server rewrote can also have unsaved edits here; it is one place.
	const places = new Set(
		( converted.repointed?.posts ?? [] ).map(
			( post ) => `${ post.postType }:${ post.id }`
		)
	);
	unsaved.forEach( ( { name, key } ) => places.add( `${ name }:${ key }` ) );

	return places.size + ( converted.repointed?.files?.length ?? 0 );
}

/**
 * How a pattern record is referenced from other markup.
 *
 * @param {Object} pattern A pattern record: `{ id, name, source }`.
 * @return {import('./repointBlocks').PatternAddress} Its address.
 */
export function addressOf( pattern ) {
	return pattern.source === 'theme'
		? { type: 'slug', value: pattern.name }
		: { type: 'ref', value: Number( pattern.id ) };
}

/**
 * The post type a pattern record is edited as.
 *
 * @param {Object} pattern A pattern record: `{ source }`.
 * @return {string} `pb_pattern` or `wp_block`.
 */
export function postTypeOf( pattern ) {
	return pattern.source === 'theme' ? 'pb_pattern' : 'wp_block';
}

/**
 * Whether a record is the one a pattern is edited as.
 *
 * @param {Object} record  `{ kind, name, key }`.
 * @param {Object} pattern A pattern record: `{ id, source }`.
 * @return {boolean} Whether it is.
 */
export function isPatternRecord( record, pattern ) {
	return (
		record.kind === 'postType' &&
		record.name === postTypeOf( pattern ) &&
		String( record.key ) === String( pattern.id )
	);
}

/**
 * What a record with unsaved edits would save as its content.
 *
 * @param {Object} record `{ kind, name, key }`.
 * @return {string|undefined} The markup, or undefined when its content is not edited.
 */
function unsavedContent( record ) {
	const { getEntityRecordEdits, getEditedEntityRecord } = select( coreStore );
	const content = getEntityRecordEdits(
		record.kind,
		record.name,
		record.key
	)?.content;

	// The block editor keeps content as a function of the blocks, evaluated on save.
	if ( typeof content === 'function' ) {
		return content(
			getEditedEntityRecord( record.kind, record.name, record.key )
		);
	}

	return typeof content === 'string' ? content : undefined;
}

/**
 * The records open in this editor whose unsaved changes place a pattern.
 *
 * The server can only find what is stored, so a reference that exists only here — a pattern
 * placed in a page and not yet saved — is on none of its lists.
 *
 * @param {Object} pattern A pattern record: `{ id, name, source }`.
 * @return {Object[]} `{ kind, name, key, title }` for each.
 */
export function findUnsavedReferences( pattern ) {
	const address = addressOf( pattern );

	return select( coreStore )
		.__experimentalGetDirtyEntityRecords()
		.filter(
			( record ) =>
				! isPatternRecord( record, pattern ) &&
				markupReferences( unsavedContent( record ), address )
		);
}

/**
 * Adds the places only this editor knows about to what the server said a conversion touches.
 *
 * An unsaved theme pattern that places a theme pattern converting to a user pattern stops
 * the conversion as a saved one would: saved after the move, it would write a database ID
 * into a theme file.
 *
 * @param {Object}   found   What `pattern-builder/v1/conversion` answered.
 * @param {Object[]} unsaved What findUnsavedReferences() found.
 * @param {boolean}  toTheme Whether the pattern is becoming a theme pattern.
 * @return {Object} The preview, with `unsaved` and any more blockers.
 */
export function withUnsavedPlaces( found, unsaved, toTheme ) {
	const listed = new Set(
		found.posts.map( ( post ) => `${ post.postType }:${ post.id }` )
	);
	const keyOf = ( record ) => `${ record.name }:${ record.key }`;
	const isThemeFile = ( record ) => ! toTheme && record.name === 'pb_pattern';

	return {
		...found,
		blockers: [
			...found.blockers,
			...unsaved.filter( isThemeFile ).map( ( record ) => ( {
				kind: 'unsaved',
				key: keyOf( record ),
				title: record.title,
			} ) ),
		],
		unsaved: unsaved.filter(
			( record ) =>
				! isThemeFile( record ) && ! listed.has( keyOf( record ) )
		),
	};
}

/**
 * Keeps the list of synced theme patterns the page was loaded with true to a conversion.
 *
 * The runtime reads that list every time a `core/pattern` renders and keeps a reference to
 * a slug on it; any other slug it replaces with the pattern's blocks. So a page holding a
 * reference to a pattern that became a synced theme pattern a moment ago would have the
 * reference flattened, and saved that way.
 *
 * @param {Object}  from     The pattern's address before.
 * @param {Object}  to       Its address now.
 * @param {boolean} isSynced Whether the pattern is synced.
 */
function updateSyncedSlugs( from, to, isSynced ) {
	const settings =
		window.syncedPatternsForThemes ?? ( window.patternBuilder ??= {} );
	const without = ( settings.syncedPatterns ?? [] ).filter(
		( slug ) => slug !== from.value && slug !== to.value
	);

	settings.syncedPatterns =
		to.type === 'slug' && isSynced ? [ ...without, to.value ] : without;
}

/**
 * Brings the editor's own copies up to date with a conversion the server made.
 *
 * Three things in this editor still describe the site as it was: the records it holds,
 * which would save the old reference back; its lists of patterns, where the converted
 * pattern is still offered under the kind it no longer is; and the list of which theme
 * patterns are synced. The synced list goes first, so no reference is drawn against the old
 * one. Every record with unsaved changes is looked at, not just the ones the server
 * rewrote, because a reference not yet saved is on none of the server's lists.
 *
 * @param {Conversion} conversion The conversion.
 * @return {Object[]} The records whose unsaved changes were repointed: `{ kind, name, key, title }`.
 */
export function syncEditorAfterConversion( { previous, pattern, posts = [] } ) {
	const from = addressOf( previous );
	const to = addressOf( pattern );

	updateSyncedSlugs( from, to, !! pattern.synced );

	const { getEntityRecordEdits } = select( coreStore );
	const {
		editEntityRecord,
		invalidateResolution,
		invalidateResolutionForStoreSelector,
	} = dispatch( coreStore );

	// The inserter reads user patterns through a query this code cannot name exactly, so
	// every list is re-read; a conversion is rare enough for that to be the simple answer.
	invalidateResolutionForStoreSelector( 'getEntityRecords' );
	invalidateResolutionForStoreSelector( 'getBlockPatterns' );

	const moved = findUnsavedReferences( previous );

	moved.forEach( ( { kind, name, key } ) => {
		const edits = getEntityRecordEdits( kind, name, key );
		const change = {};

		// Unsaved edits win over whatever is fetched, so they are moved where they are.
		if ( Array.isArray( edits.blocks ) ) {
			change.blocks = repointBlocks(
				edits.blocks,
				from,
				to,
				createBlock
			);
		}
		// The code editor holds markup instead, with no blocks beside it.
		if ( typeof edits.content === 'string' ) {
			change.content = repointMarkup( edits.content, from, to );
		}

		editEntityRecord( kind, name, key, change, { undoIgnore: true } );
	} );

	// A record without unsaved edits is re-read from the server the next time it is asked for.
	posts.forEach( ( { id, postType } ) => {
		invalidateResolution( 'getEntityRecord', [ 'postType', postType, id ] );
	} );

	return moved;
}

/**
 * Drops the unsaved edits to a pattern that no longer exists.
 *
 * The last saved version is the one converted. Left in place, the edits would put the old
 * pattern in the editor's save panel, where saving it fails.
 *
 * @param {Object} pattern The pattern as it was: `{ id, source }`.
 */
export function discardUnsavedEdits( pattern ) {
	const postType = postTypeOf( pattern );
	const edits = select( coreStore ).getEntityRecordEdits(
		'postType',
		postType,
		pattern.id
	);

	if ( ! edits || ! Object.keys( edits ).length ) {
		return;
	}

	dispatch( coreStore ).editEntityRecord(
		'postType',
		postType,
		pattern.id,
		Object.fromEntries(
			Object.keys( edits ).map( ( key ) => [ key, undefined ] )
		),
		{ undoIgnore: true }
	);
}
