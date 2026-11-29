/**
 * Where a row of the Patterns list is edited.
 */

import { getAdminEditorUrl } from '../utils/patternEditorUrl';
import { getThemePattern } from './pattern-item';
import { getSettings } from './settings';

/**
 * The editor's address for a theme pattern row: Appearance → Pattern Builder in
 * its edit mode, with the way back to this screen.
 *
 * @param {Object} item A row of the Patterns list.
 * @return {string} The URL, or an empty string for any other row.
 */
export function getEditUrl( item ) {
	const pattern = getThemePattern( item );

	return pattern
		? getAdminEditorUrl( pattern, getSettings().adminEditorUrl )
		: '';
}
