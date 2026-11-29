/**
 * Where a pattern is edited: Appearance → Pattern Builder, in its edit mode.
 *
 * Kept apart from the navigation that uses it so that a script module can
 * build the address without pulling in the data stores.
 */

/**
 * The Appearance → Pattern Builder browse screen.
 *
 * @return {string} Admin URL.
 */
export function getBrowseUrl() {
	return (
		window.patternBuilderSettings?.adminEditorUrl ||
		window.patternBuilderAdmin?.adminUrl ||
		'themes.php?page=pattern-builder'
	);
}

/**
 * The Appearance → Pattern Builder edit-mode URL for a theme pattern — the page hosts the
 * WordPress editor (edit-post) bound to the pattern's entity.
 *
 * @param {Object} pattern     The pattern.
 * @param {string} [browseUrl] The browse screen's URL, where the caller was told it.
 * @return {string} Admin URL.
 */
export function getAdminEditorUrl( pattern, browseUrl ) {
	return (
		( browseUrl || getBrowseUrl() ) +
		'&pattern=' +
		encodeURIComponent( pattern.id ?? pattern.name ?? '' ) +
		( pattern.source === 'theme' ? '' : '&type=user' ) +
		'&back=' +
		encodeURIComponent( window.location.href )
	);
}
