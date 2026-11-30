/**
 * The JavaScript half of the action Pattern Builder adds to the rows of templates and
 * template parts in the Site Editor. `Pattern_Builder_Site_Editor` registers the
 * serializable half and points it here; the default export is keyed by action id.
 */

import { dispatch } from '@wordpress/data';
import { decodeEntities } from '@wordpress/html-entities';
import { __ } from '@wordpress/i18n';
import { upload } from '@wordpress/icons';

import {
	announceOwnSaveEnded,
	canSaveToTheme,
	isCustomizedTemplate,
	refusalMessage,
	savedToThemeMessage,
	themeSaveOf,
} from '../utils/saveToTheme';
import { getSettings } from './settings';

/**
 * Whether a row can be saved to the theme: it has something saved on the site, and saving
 * goes to the theme here.
 *
 * @param {Object} item A row of the Templates list, or a template part's.
 * @return {boolean} Whether Save to theme is offered.
 */
export function isSavableToTheme( item ) {
	return isCustomizedTemplate( item ) && canSaveToTheme( getSettings() );
}

/**
 * Saves each row to its theme file as it is saved on the site, and says which files.
 *
 * @param {Object[]} items                     The rows chosen.
 * @param {Object}   context                   What the list passes an action.
 * @param {Function} context.onActionPerformed Called with the rows once they are saved.
 * @return {Promise<void>}
 */
export async function saveToTheme( items, { onActionPerformed } = {} ) {
	const { saveEntityRecord } = dispatch( 'core' );
	const { createErrorNotice, createSuccessNotice } =
		dispatch( 'core/notices' );
	const sent = [];
	const paths = [];

	try {
		for ( const item of items ) {
			// Counted before it is answered: a refusal of it is the one said below, and
			// the rows after it are never sent.
			sent.push( { name: item.type, key: item.id } );
			const saved = await saveEntityRecord(
				'postType',
				item.type,
				{ id: item.id },
				{ throwOnError: true }
			);
			const save = themeSaveOf( saved );
			if ( save ) {
				paths.push( save.path );
			}
		}
	} catch ( error ) {
		// Said as text, as WordPress says the words of a failure.
		createErrorNotice(
			decodeEntities( refusalMessage( error ) ) ||
				__(
					'The template could not be saved to the theme.',
					'pattern-builder'
				),
			// An id of the plugin's, so it is not taken for WordPress's word of the failure.
			{ type: 'snackbar', id: 'pattern-builder/save-to-theme-failed' }
		);
	}

	// Named by the editor's monitor, beside what other own saves of the same Save wrote.
	const named = announceOwnSaveEnded( sent, paths );
	const message = savedToThemeMessage( paths );
	if ( message ) {
		if ( ! named ) {
			createSuccessNotice( message, {
				type: 'snackbar',
				id: 'pattern-builder/saved-to-theme',
			} );
		}
		onActionPerformed?.( items );
	}
}

const actions = {
	'pattern-builder-save-to-theme': {
		icon: upload,
		isEligible: isSavableToTheme,
		supportsBulk: true,
		callback: saveToTheme,
	},
};

export default actions;
