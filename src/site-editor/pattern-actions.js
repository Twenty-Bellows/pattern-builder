/**
 * The JavaScript half of the actions Pattern Builder adds to the Site Editor's
 * Patterns list. `Pattern_Builder_Site_Editor` registers the serializable half
 * and points it here; the default export is keyed by action id.
 */

import { doAction } from '@wordpress/hooks';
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

/**
 * The action the pattern's editor listens for: a theme pattern's own actions are entries
 * here and work there, where the pattern being edited and the questions an action may have
 * to ask already are.
 */
export const PATTERN_ACTION_HOOK = 'patternBuilder.patternAction';

/**
 * An entry of a theme pattern's own menu, which hands the action to the pattern's editor.
 *
 * @param {string} action What to do: `duplicate`, `export-json`, `export-markup`,
 *                        `convert` or `delete`.
 * @return {Object} The JavaScript half of the action.
 */
const inEditor = ( action ) => ( {
	callback: () => doAction( PATTERN_ACTION_HOOK, action ),
} );

const actions = {
	'pattern-builder-duplicate': inEditor( 'duplicate' ),
	'pattern-builder-export-json': inEditor( 'export-json' ),
	'pattern-builder-export-markup': inEditor( 'export-markup' ),
	'pattern-builder-convert': inEditor( 'convert' ),
	'pattern-builder-delete': inEditor( 'delete' ),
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
