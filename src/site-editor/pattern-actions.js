/**
 * The JavaScript half of the actions Pattern Builder adds to the Site Editor's
 * Patterns list. `Pattern_Builder_Site_Editor` registers the serializable half
 * and points it here; the default export is keyed by action id.
 */

import { pencil } from '@wordpress/icons';

import { getAdminEditorUrl } from '../utils/patternEditorUrl';
import { getThemePattern, isThemePatternItem } from './pattern-item';
import { getSettings } from './settings';

/**
 * Where Edit takes a row.
 *
 * @param {Object} item A row of the Patterns list.
 * @return {string} The editor's URL for a theme pattern, or an empty string.
 */
export function getEditUrl( item ) {
	const pattern = getThemePattern( item );

	return pattern
		? getAdminEditorUrl( pattern, getSettings().adminEditorUrl )
		: '';
}

const actions = {
	'pattern-builder-edit': {
		icon: pencil,
		isEligible: isThemePatternItem,
		callback: ( items ) => {
			const url = getEditUrl( items[ 0 ] );

			if ( url ) {
				window.location.href = url;
			}
		},
	},
};

export default actions;
