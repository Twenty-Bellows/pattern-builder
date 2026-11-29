/**
 * Why Pattern Builder cannot change the active theme's files on this site, as the server
 * worked it out when the page was printed: the host does not allow file changes, or the web
 * server cannot write to the theme.
 *
 * @return {string} The reason, in words to show; empty when the theme can be written.
 */
export function themeWriteProblem() {
	const status = window.patternBuilderSettings?.themeWrite;

	return status && status.allowed === false ? status.message || '' : '';
}

/**
 * What else in the theme cannot be written on a site where patterns can be saved: a theme
 * whose own folder is read-only, say, with a patterns folder that is not.
 *
 * @return {string} The note, in words to show; empty when there is none.
 */
export function themeWriteNote() {
	const status = window.patternBuilderSettings?.themeWrite;

	return status && status.allowed !== false ? status.note || '' : '';
}
