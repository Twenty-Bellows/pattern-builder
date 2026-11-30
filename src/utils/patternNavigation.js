/**
 * Opens a pattern for editing from wherever the user is.
 */

import { resolveSelect } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';

import { getAdminEditorUrl } from './patternEditorUrl';

export { getAdminEditorUrl, getBrowseUrl } from './patternEditorUrl';

/**
 * Whether this screen is the Site Editor.
 *
 * @return {boolean} Whether the Site Editor is running.
 */
function isSiteEditorScreen() {
	return window.location.pathname.endsWith( 'site-editor.php' );
}

/**
 * Navigates to a pattern's editing surface.
 *
 * @param {Object}    pattern                  The pattern (an AbstractPattern or REST record).
 * @param {Function?} onNavigateToEntityRecord The block editor's navigation callback, if
 *                                             any.
 */
export function navigateToPattern( pattern, onNavigateToEntityRecord ) {
	const postType = pattern.source === 'theme' ? 'pb_pattern' : 'wp_block';
	if ( onNavigateToEntityRecord && ! isSiteEditorScreen() ) {
		resolveSelect( coreStore )
			.getEntityRecord( 'postType', postType, pattern.id )
			.finally( () => {
				onNavigateToEntityRecord( {
					postId: pattern.id,
					postType,
				} );
			} );
		return;
	}

	window.location.href = getAdminEditorUrl( pattern );
}
