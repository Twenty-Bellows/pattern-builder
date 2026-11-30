/**
 * Tells the other editor tabs on this site about a conversion, and listens for theirs.
 *
 * A tab holds its own copies of the posts it has open. Once another tab converts a pattern,
 * those copies name an address that is gone, and saving one writes a reference that renders
 * as nothing. The channel reaches tabs in this browser only; it is named after the site
 * because sites in a subdirectory multisite share an origin.
 */

import { __, _n, sprintf } from '@wordpress/i18n';
import { dispatch, select } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { store as blockEditorStore } from '@wordpress/block-editor';
import { store as editorStore } from '@wordpress/editor';
import { store as noticesStore } from '@wordpress/notices';
import { useEffect } from '@wordpress/element';

import {
	isPatternRecord,
	postTypeOf,
	syncEditorAfterConversion,
} from './patternConversion';
import { navigateToPattern } from './patternNavigation';

const MESSAGE = 'pattern-builder/converted';
const NOTICE_ID = 'pattern-builder-converted-elsewhere';

let channel;

/**
 * This site's channel, opened the first time it is asked for.
 *
 * @return {BroadcastChannel|null} The channel, or null where there can be none.
 */
function getChannel() {
	if ( channel === undefined ) {
		const site = window.patternBuilderSettings?.siteUrl;

		channel =
			site && typeof window.BroadcastChannel === 'function'
				? new window.BroadcastChannel( `pattern-builder:${ site }` )
				: null;
	}

	return channel;
}

/**
 * Tells the other tabs about a conversion this one made.
 *
 * A channel never hears its own messages, so this tab does not apply it twice.
 *
 * @param {import('./patternConversion').Conversion} conversion The conversion.
 */
export function announceConversion( conversion ) {
	getChannel()?.postMessage( { type: MESSAGE, conversion } );
}

/**
 * Whether this editor is showing a pattern.
 *
 * @param {Object} pattern A pattern record: `{ id, source }`.
 * @return {boolean} Whether it is the current post.
 */
function isEditing( pattern ) {
	const { getCurrentPostType, getCurrentPostId } = select( editorStore );

	return isPatternRecord(
		{
			kind: 'postType',
			name: getCurrentPostType(),
			key: getCurrentPostId(),
		},
		pattern
	);
}

/**
 * Opens the converted pattern, taking the old one off the editor's history if it is showing.
 *
 * @param {import('./patternConversion').Conversion} conversion The conversion.
 */
function openConverted( { previous, pattern } ) {
	dispatch( noticesStore ).removeNotice( NOTICE_ID );

	if ( isEditing( previous ) ) {
		select( editorStore )
			.getEditorSettings()
			.onNavigateToPreviousEntityRecord?.();
	}

	navigateToPattern(
		pattern,
		select( blockEditorStore ).getSettings().onNavigateToEntityRecord
	);
}

/**
 * Applies a conversion another tab made, and says what it changed here.
 *
 * Unsaved edits to the converted pattern itself are kept: they are this tab's work, and the
 * notice says they can no longer be saved rather than throwing them away.
 *
 * @param {import('./patternConversion').Conversion} conversion The conversion.
 */
export function applyConversionFromElsewhere( conversion ) {
	const { previous } = conversion;
	const isStranded =
		isEditing( previous ) ||
		select( coreStore ).hasEditsForEntityRecord(
			'postType',
			postTypeOf( previous ),
			previous.id
		);
	const moved = syncEditorAfterConversion( conversion );

	if ( isStranded ) {
		dispatch( noticesStore ).createWarningNotice(
			__(
				'A pattern open in this editor was converted in another tab, so changes to it here can’t be saved.',
				'pattern-builder'
			),
			{
				id: NOTICE_ID,
				actions: [
					{
						label: __(
							'Open the converted pattern',
							'pattern-builder'
						),
						onClick: () => openConverted( conversion ),
					},
				],
			}
		);
	} else if ( moved.length ) {
		dispatch( noticesStore ).createInfoNotice(
			sprintf(
				/* translators: %d: how many open posts were updated. */
				_n(
					'A pattern was converted in another tab. %d unsaved post that used it now points at the converted pattern.',
					'A pattern was converted in another tab. %d unsaved posts that used it now point at the converted pattern.',
					moved.length,
					'pattern-builder'
				),
				moved.length
			),
			{ type: 'snackbar' }
		);
	}
}

/**
 * Listens for conversions made in other tabs for as long as the editor is open.
 *
 * @return {null} Renders nothing.
 */
export function ConversionListener() {
	useEffect( () => {
		const current = getChannel();
		if ( ! current ) {
			return;
		}

		const onMessage = ( event ) => {
			if ( event.data?.type === MESSAGE && event.data.conversion ) {
				applyConversionFromElsewhere( event.data.conversion );
			}
		};

		current.addEventListener( 'message', onMessage );
		return () => current.removeEventListener( 'message', onMessage );
	}, [] );

	return null;
}
